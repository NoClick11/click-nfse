<?php

namespace App\Http\Controllers\Api\V1\Admin;

use ClickNfse\Exceptions\NfseException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\NotaFiscal\CancelarNotaFiscalRequest;
use App\Http\Resources\Api\V1\Admin\NotaFiscalDetalheResource;
use App\Http\Resources\Api\V1\Admin\NotaFiscalResource;
use ClickNfse\Jobs\CancelarNfseJob;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\CertificadoService;
use ClickNfse\Services\ConvenioMunicipalService;
use ClickNfse\Services\DanfseService;
use ClickNfse\Services\NfseEmissaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Throwable;

class NotaFiscalController extends Controller
{
    public function __construct(private ConvenioMunicipalService $convenio) {}

    /**
     * Lista as notas do ambiente ativo.
     *
     * O recorte por ambiente é deliberado: notas de homologação não têm valor
     * fiscal e não podem se misturar às de produção na conferência contábil.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $notas = NotaFiscal::query()
            ->with('faturavel')
            ->where('ambiente', (int) config('nfse.ambiente'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('faturavel_type'), fn ($q) => $q->where('faturavel_type', $request->string('faturavel_type')))
            ->when($request->filled('competencia'), fn ($q) => $q->whereBetween('competencia', [
                $request->date('competencia')->startOfMonth(),
                $request->date('competencia')->endOfMonth(),
            ]))
            ->when($request->filled('busca'), function ($q) use ($request) {
                $busca = trim((string) $request->string('busca'));

                $q->where(function ($sub) use ($busca) {
                    $sub->where('chave_acesso', 'like', "%{$busca}%")
                        ->orWhere('numero_nfse', 'like', "%{$busca}%")
                        ->orWhere('tomador_nome', 'like', "%{$busca}%")
                        ->orWhere('tomador_documento', 'like', "%{$busca}%");
                });
            })
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return NotaFiscalResource::collection($notas);
    }

    public function show(NotaFiscal $notaFiscal): NotaFiscalDetalheResource
    {
        return new NotaFiscalDetalheResource($notaFiscal->load('faturavel'));
    }

    /**
     * Números do painel: volume, valor e pendências que exigem ação.
     */
    public function metricas(): JsonResponse
    {
        $ambiente = (int) config('nfse.ambiente');
        $base = NotaFiscal::query()->where('ambiente', $ambiente);

        $doMes = (clone $base)
            ->where('status', NotaFiscal::STATUS_AUTORIZADA)
            ->whereBetween('competencia', [now()->startOfMonth(), now()->endOfMonth()]);

        return response()->json([
            'ambiente' => $ambiente,
            'emitidas_mes' => (clone $doMes)->count(),
            'valor_mes' => (int) (clone $doMes)->sum('valor_servico'),
            'pendentes' => (clone $base)->whereIn('status', [
                NotaFiscal::STATUS_PENDENTE,
                NotaFiscal::STATUS_PROCESSANDO,
            ])->count(),
            'com_erro' => (clone $base)->whereIn('status', [
                NotaFiscal::STATUS_ERRO,
                NotaFiscal::STATUS_REJEITADA,
            ])->count(),
            'inaptas' => (clone $base)->where('status', NotaFiscal::STATUS_INAPTA)->count(),
            'canceladas' => (clone $base)->where('status', NotaFiscal::STATUS_CANCELADA)->count(),
            'certificado' => $this->resumoCertificado(),
            // Situação do ambiente atual e da produção: enquanto o município não
            // habilitar o Emissor Nacional em produção, a virada de ambiente
            // não é possível.
            'convenio' => [
                'atual' => $this->convenio->situacao($ambiente),
                'producao' => $this->convenio->situacao(1),
            ],
        ]);
    }

    /**
     * Reconsulta o convênio ignorando o cache.
     */
    public function atualizarConvenio(): JsonResponse
    {
        $this->convenio->esquecer(1);
        $this->convenio->esquecer((int) config('nfse.ambiente'));

        return response()->json([
            'message' => 'Situação do convênio atualizada.',
            'data' => [
                'atual' => $this->convenio->situacao((int) config('nfse.ambiente')),
                'producao' => $this->convenio->situacao(1),
            ],
        ]);
    }

    /**
     * Reenvia uma nota que falhou por motivo técnico.
     */
    public function reemitir(NotaFiscal $notaFiscal, NfseEmissaoService $emissao): JsonResponse
    {
        try {
            $nota = $emissao->reemitir($notaFiscal);
        } catch (NfseException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'message' => 'Nota reenviada com sucesso.',
            'data' => new NotaFiscalDetalheResource($nota),
        ]);
    }

    /**
     * Emite uma nota INAPTA cujo impedimento já foi regularizado.
     *
     * Diferente da reemissão (que reenvia uma nota que já reservou número), aqui
     * o registro é só um placeholder de um pagamento que ficou sem documento —
     * normalmente por falta de CPF/CNPJ válido do tomador. Reavaliada a
     * elegibilidade, a nota é convertida e enviada.
     */
    public function emitir(NotaFiscal $notaFiscal, NfseEmissaoService $emissao): JsonResponse
    {
        try {
            $nota = $emissao->emitirInapta($notaFiscal);
        } catch (NfseException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'message' => 'Nota emitida com sucesso.',
            'data' => new NotaFiscalDetalheResource($nota),
        ]);
    }

    /**
     * Cancela uma nota autorizada.
     *
     * O envio à Sefin roda em fila: se a API estiver instável, a resposta ao
     * admin não fica presa esperando.
     */
    public function cancelar(CancelarNotaFiscalRequest $request, NotaFiscal $notaFiscal): JsonResponse
    {
        if (! $notaFiscal->estaAutorizada()) {
            return response()->json(
                ['message' => "Notas com status {$notaFiscal->status} não podem ser canceladas."],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        CancelarNfseJob::dispatch(
            $notaFiscal,
            $request->validated('codigo_motivo'),
            $request->validated('motivo'),
        );

        return response()->json([
            'message' => 'Cancelamento enviado para processamento.',
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * Baixa o DANFSe, a representação em PDF da NFS-e.
     *
     * O PDF é montado na hora a partir do XML autorizado, e não guardado em
     * disco: o documento com validade legal é o XML, e gerar sob demanda evita
     * ter de reprocessar arquivos antigos quando o leiaute mudar.
     */
    public function danfse(NotaFiscal $notaFiscal, DanfseService $danfse): Response|JsonResponse
    {
        try {
            $dados = $danfse->dadosParaView($notaFiscal);
        } catch (NfseException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // O QR Code é responsabilidade do host: a lib entrega apenas o
        // conteúdo a codificar ($dados['urlConsulta']). O data-URI PNG evita
        // requisição de rede — o dompdf roda com acesso remoto desabilitado.
        $dados['qrCode'] = filled($dados['urlConsulta'])
            ? (new QRCode(new QROptions([
                'outputInterface' => QRGdImagePNG::class,
                'outputBase64' => true,
                'scale' => 5,
                'quietzoneSize' => 2,
            ])))->render($dados['urlConsulta'])
            : null;

        $pdf = Pdf::loadView('pdfs.danfse', $dados)->setPaper('a4', 'portrait');

        return $pdf->stream($danfse->nomeArquivo($notaFiscal));
    }

    /**
     * Baixa o XML autorizado — este sim é o documento fiscal.
     */
    public function xml(NotaFiscal $notaFiscal): Response|JsonResponse
    {
        if (blank($notaFiscal->nfse_xml)) {
            return response()->json(
                ['message' => 'Esta nota ainda não possui XML autorizado.'],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $nome = 'NFSe-'.($notaFiscal->chave_acesso ?: $notaFiscal->id).'.xml';

        return response($notaFiscal->nfse_xml, Response::HTTP_OK, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$nome.'"',
        ]);
    }

    /**
     * Situação do certificado A1.
     *
     * O vencimento silencioso do certificado interrompe toda a emissão, então
     * o dado fica visível no painel e não apenas nos logs.
     *
     * @return array<string, mixed>
     */
    private function resumoCertificado(): array
    {
        try {
            $certificado = app(CertificadoService::class);

            return [
                'disponivel' => true,
                'valido' => $certificado->estaValido(),
                'valido_ate' => $certificado->validoAte()->toDateString(),
                'dias_para_expirar' => $certificado->diasParaExpirar(),
                'titular' => $certificado->documentoTitular(),
            ];
        } catch (Throwable $e) {
            return [
                'disponivel' => false,
                'erro' => $e->getMessage(),
            ];
        }
    }

}
