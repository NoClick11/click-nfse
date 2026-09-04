<?php

namespace NfseNacional\Services;

use NfseNacional\Exceptions\NfseException;
use NfseNacional\Exceptions\NfseRejeicaoException;
use NfseNacional\Gateways\NfseNacionalGateway;
use NfseNacional\Models\NotaFiscal;
use App\Models\Pagamento;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Orquestra a emissão da NFS-e a partir de um pagamento confirmado.
 *
 * O fluxo é deliberadamente dividido em duas etapas: prepararNota() reserva o
 * número e persiste a intenção de emitir dentro de uma transação; emitir()
 * monta, assina e envia. Assim, se o processo morrer no meio do envio, a nota
 * já existe no banco com o número reservado e a retentativa reaproveita ambos
 * em vez de gerar um documento novo.
 */
class NfseEmissaoService
{
    public function __construct(
        private NfseNacionalGateway $gateway,
        private NfseElegibilidadeService $elegibilidade,
        private SequenciaDpsService $sequencia,
        private DpsXmlBuilder $builder,
        private XmlDSigSigner $signer,
    ) {}

    /**
     * Cria (ou recupera) a linha da nota para um pagamento.
     *
     * É idempotente: chamadas repetidas para o mesmo pagamento devolvem sempre
     * a mesma nota, o que protege contra o webhook do gateway ser reentregue.
     */
    public function prepararNota(Pagamento $pagamento): NotaFiscal
    {
        $existente = NotaFiscal::query()->where('pagamento_id', $pagamento->id)->first();

        if ($existente !== null) {
            return $existente;
        }

        $motivo = $this->elegibilidade->motivoInelegibilidade($pagamento);

        // Registrar o caso inapto (em vez de simplesmente não fazer nada) é o
        // que permite ao admin enxergar no painel por que um pagamento ficou
        // sem documento fiscal.
        if ($motivo !== null && ! $this->motivoIndicaNotaExistente($motivo)) {
            return $this->registrarInapta($pagamento, $motivo);
        }

        return DB::transaction(function () use ($pagamento): NotaFiscal {
            return NotaFiscal::create([
                'pagamento_id' => $pagamento->id,
                'payable_type' => $pagamento->payable_type,
                'payable_id' => $pagamento->payable_id,
                'user_id' => $pagamento->assinante?->usuario_id,
                ...$this->atributosDeEmissao($pagamento),
            ]);
        });
    }

    /**
     * Emite manualmente uma nota INAPTA cujo impedimento já foi regularizado.
     *
     * Uma nota inapta é apenas um placeholder: não reservou número nem gerou
     * DPS. Quando o admin corrige o que travou a emissão — tipicamente o CPF do
     * tomador ausente ou inválido — reavaliamos a elegibilidade e, se agora o
     * pagamento gera nota, convertemos o próprio registro em uma nota PENDENTE
     * (reservando número e dados do tomador) e enviamos. Reusar a linha em vez
     * de criar outra preserva o histórico e o id que o admin está vendo.
     */
    public function emitirInapta(NotaFiscal $nota): NotaFiscal
    {
        if ($nota->status !== NotaFiscal::STATUS_INAPTA) {
            throw new NfseException(
                "Nota {$nota->id} está com status {$nota->status} e não é uma nota inapta."
            );
        }

        $pagamento = $nota->pagamento;

        if ($pagamento === null) {
            throw new NfseException("Nota {$nota->id} não tem pagamento associado.");
        }

        $motivo = $this->elegibilidade->motivoInelegibilidade($pagamento, $nota);

        if ($motivo !== null) {
            // Ainda inapta: atualiza o motivo visível no painel e interrompe.
            $nota->forceFill(['erro_mensagem' => $motivo])->save();

            throw new NfseException($motivo);
        }

        $nota = DB::transaction(function () use ($nota, $pagamento): NotaFiscal {
            $nota->forceFill([
                ...$this->atributosDeEmissao($pagamento),
                'erro_mensagem' => null,
                'erros' => null,
            ])->save();

            return $nota;
        });

        return $this->emitir($nota);
    }

    /**
     * Atributos fiscais de uma nota pronta para envio: número reservado, DPS id,
     * código de tributação, competência e tomador congelados do pagamento.
     *
     * @return array<string, mixed>
     */
    private function atributosDeEmissao(Pagamento $pagamento): array
    {
        $ambiente = $this->gateway->ambiente();
        $serie = (string) config('nfse.emissao.serie');
        $numero = $this->sequencia->proximoNumero($ambiente, $serie);

        $tomador = $this->resolverTomador($pagamento);

        return [
            'ambiente' => $ambiente,
            'serie' => $serie,
            'n_dps' => $numero,
            'dps_id' => DpsIdGenerator::paraDps(
                (string) config('nfse.emitente.cod_municipio'),
                DpsIdGenerator::TIPO_INSCRICAO_CNPJ,
                (string) config('nfse.emitente.cnpj'),
                $serie,
                $numero,
            ),
            'status' => NotaFiscal::STATUS_PENDENTE,
            'c_trib_nac' => $this->elegibilidade->codigoServico($pagamento),
            'valor_servico' => (int) $pagamento->valor,
            'competencia' => $this->dataCompetencia($pagamento),
            'tomador_documento' => $tomador['numero'],
            'tomador_tipo_doc' => $tomador['tipo'],
            'tomador_nome' => $tomador['nome'],
            'tomador_email' => $tomador['email'],
        ];
    }

    /**
     * Monta, assina e envia a DPS, persistindo o resultado na nota.
     */
    /**
     * Quantos números a mais tentar quando a sequência local está atrasada em
     * relação à Sefin. O avanço é feito na mesma execução porque cada tentativa
     * é apenas uma chamada curta; deixar isso a cargo do retry da fila faria a
     * nota esperar minutos por número e esgotar as tentativas antes de achar um
     * livre. É o cenário de banco restaurado de backup ou de série já usada em
     * homologação.
     */
    private const MAX_AVANCOS_DE_NUMERO = 25;

    public function emitir(NotaFiscal $nota): NotaFiscal
    {
        if ($nota->status === NotaFiscal::STATUS_AUTORIZADA) {
            return $nota;
        }

        if (! $nota->podeReemitir()) {
            throw new NfseException(
                "Nota {$nota->id} está com status {$nota->status} e não pode ser enviada."
            );
        }

        for ($avancos = 0; $avancos <= self::MAX_AVANCOS_DE_NUMERO; $avancos++) {
            $resultado = $this->tentarEmitir($nota);

            if ($resultado !== null) {
                return $resultado;
            }

            // null significa número já usado na Sefin: renumera e tenta de novo.
            $nota = $this->reservarNovoNumero($nota);
        }

        return $this->registrarFalhaTecnica(
            $nota,
            'A sequência local está muito atrás da Sefin: '.self::MAX_AVANCOS_DE_NUMERO
            .' números consecutivos da série '.$nota->serie.' já estavam em uso. '
            .'Ajuste o último número da série em nfse_sequencias.'
        );
    }

    /**
     * Envia a DPS uma vez.
     *
     * Devolve a nota quando há desfecho definitivo, ou null quando a Sefin
     * recusou por número já utilizado — caso em que cabe renumerar e repetir.
     */
    private function tentarEmitir(NotaFiscal $nota): ?NotaFiscal
    {
        // Se a Sefin já processou esta DPS numa tentativa anterior cuja resposta
        // se perdeu, reenviar geraria rejeição por duplicidade — recuperar o
        // documento já autorizado é o desfecho correto.
        if (filled($nota->dps_xml) && $this->gateway->existeNfseParaDps($nota->dps_id)) {
            return $this->reconciliar($nota);
        }

        $assinado = $this->signer->assinar(
            $this->builder->construir($nota),
            'DPS',
            'infDPS'
        );

        // Persistir antes de enviar: o XML assinado é a prova do que saiu daqui.
        $nota->forceFill([
            'dps_xml' => $assinado,
            'status' => NotaFiscal::STATUS_PROCESSANDO,
            'tentativas' => $nota->tentativas + 1,
        ])->save();

        try {
            $resposta = $this->gateway->emitirDps(GzipBase64Codec::codificar($assinado));
        } catch (Throwable $e) {
            return $this->registrarFalhaTecnica($nota, $e->getMessage());
        }

        if ($resposta->successful()) {
            return $this->registrarAutorizacao($nota, $resposta);
        }

        if ($resposta->serverError()) {
            return $this->registrarFalhaTecnica(
                $nota,
                'A Sefin Nacional respondeu '.$resposta->status().' ao receber a DPS.'
            );
        }

        if ($this->indicaNumeroJaUtilizado($resposta)) {
            return null;
        }

        return $this->registrarRejeicao($nota, $resposta);
    }

    /**
     * A Sefin recusa a DPS (E0014) quando a combinação de série e número já foi
     * usada por outro documento — sinal de que a sequência local está atrasada
     * em relação à Sefin, o que acontece, por exemplo, se o banco for
     * restaurado de um backup anterior às últimas emissões.
     *
     * Como o método emitir() já consultou a Sefin pelo identificador desta DPS
     * antes de enviar, chegar aqui significa que o número pertence mesmo a
     * outro documento — então reservar um número novo é a recuperação correta.
     */
    private function reservarNovoNumero(NotaFiscal $nota): NotaFiscal
    {
        $serie = $nota->serie;
        $anterior = $nota->n_dps;
        $numero = $this->sequencia->proximoNumero($nota->ambiente, $serie);

        $nota->forceFill([
            'n_dps' => $numero,
            'dps_id' => DpsIdGenerator::paraDps(
                (string) config('nfse.emitente.cod_municipio'),
                DpsIdGenerator::TIPO_INSCRICAO_CNPJ,
                (string) config('nfse.emitente.cnpj'),
                $serie,
                $numero,
            ),
            'dps_xml' => null,
            'status' => NotaFiscal::STATUS_PENDENTE,
        ])->save();

        Log::warning('NFS-e: número de DPS já utilizado na Sefin, sequência avançada', [
            'nota_id' => $nota->id,
            'serie' => $serie,
            'numero_anterior' => $anterior,
            'numero_novo' => $numero,
        ]);

        return $nota;
    }

    private function indicaNumeroJaUtilizado(Response $resposta): bool
    {
        return collect(NfseRejeicaoException::extrairErros($resposta->json() ?? []))
            ->contains(fn (array $erro) => (array_change_key_case($erro)['codigo'] ?? '') === 'E0014');
    }

    /**
     * Reenvio manual, disparado pelo painel administrativo.
     */
    public function reemitir(NotaFiscal $nota): NotaFiscal
    {
        if (! $nota->podeReemitirManualmente()) {
            throw new NfseException(
                "Nota {$nota->id} está com status {$nota->status} e não admite reemissão."
            );
        }

        // Uma nota rejeitada tem os dados congelados no momento da rejeição.
        // Ressincronizar a competência com a lógica atual (fuso de Salvador) e
        // reabrir a nota para envio é o que faz uma correção de bug — como a do
        // E0015 — surtir efeito ao reemitir, sem exigir edição manual no banco.
        if ($nota->status === NotaFiscal::STATUS_REJEITADA) {
            $nota->forceFill([
                'competencia' => $nota->pagamento !== null
                    ? $this->dataCompetencia($nota->pagamento)
                    : $nota->competencia,
                'status' => NotaFiscal::STATUS_PENDENTE,
                'erro_mensagem' => null,
                'erros' => null,
            ])->save();
        }

        return $this->emitir($nota);
    }

    /**
     * Recupera na Sefin o desfecho de uma DPS já enviada.
     *
     * Serve tanto para o retry quanto para a rotina de reconciliação que varre
     * notas paradas em PROCESSANDO.
     */
    public function reconciliar(NotaFiscal $nota): NotaFiscal
    {
        $resposta = $this->gateway->consultarDps($nota->dps_id);

        if (! $resposta->successful()) {
            return $nota;
        }

        $chave = $resposta->json('chaveAcesso');

        if (blank($chave)) {
            return $nota;
        }

        $nfse = $this->gateway->consultarNfse($chave);

        $nota->forceFill([
            'status' => NotaFiscal::STATUS_AUTORIZADA,
            'chave_acesso' => $chave,
            'nfse_xml' => $nfse->successful()
                ? $this->extrairXmlNfse($nfse)
                : $nota->nfse_xml,
            'erro_mensagem' => null,
            'erros' => null,
            'emitido_at' => $nota->emitido_at ?? now(),
        ])->save();

        Log::info('NFS-e: nota reconciliada com a Sefin', [
            'nota_id' => $nota->id,
            'chave_acesso' => $chave,
        ]);

        return $nota;
    }

    private function registrarAutorizacao(NotaFiscal $nota, Response $resposta): NotaFiscal
    {
        $corpo = $resposta->json() ?? [];
        $xml = $this->extrairXmlNfse($resposta);

        $nota->forceFill([
            'status' => NotaFiscal::STATUS_AUTORIZADA,
            'chave_acesso' => $corpo['chaveAcesso'] ?? null,
            'nfse_xml' => $xml,
            'numero_nfse' => $this->extrairNumeroNfse($xml),
            // Guarda a resposta sem o blob comprimido, que já está em nfse_xml.
            'resposta_api' => collect($corpo)->except('nfseXmlGZipB64')->all(),
            'erros' => null,
            'erro_mensagem' => null,
            'emitido_at' => now(),
        ])->save();

        Log::info('NFS-e autorizada', [
            'nota_id' => $nota->id,
            'pagamento_id' => $nota->pagamento_id,
            'chave_acesso' => $nota->chave_acesso,
        ]);

        return $nota;
    }

    /**
     * Rejeição por regra de negócio: reenviar sem corrigir só repetiria o erro,
     * então a nota fica parada aguardando intervenção.
     */
    private function registrarRejeicao(NotaFiscal $nota, Response $resposta): never
    {
        $erros = NfseRejeicaoException::extrairErros($resposta->json() ?? []);
        $excecao = NfseRejeicaoException::apartirDosErros($erros, $resposta->status());

        $nota->forceFill([
            'status' => NotaFiscal::STATUS_REJEITADA,
            'erros' => $erros,
            'erro_mensagem' => $excecao->getMessage(),
        ])->save();

        Log::error('NFS-e rejeitada pela Sefin Nacional', [
            'nota_id' => $nota->id,
            'pagamento_id' => $nota->pagamento_id,
            'http' => $resposta->status(),
            'erros' => $erros,
        ]);

        throw $excecao;
    }

    private function registrarFalhaTecnica(NotaFiscal $nota, string $mensagem): never
    {
        $nota->forceFill([
            'status' => NotaFiscal::STATUS_ERRO,
            'erro_mensagem' => $mensagem,
        ])->save();

        Log::error('NFS-e: falha técnica no envio da DPS', [
            'nota_id' => $nota->id,
            'pagamento_id' => $nota->pagamento_id,
            'erro' => $mensagem,
        ]);

        throw new NfseException($mensagem);
    }

    private function registrarInapta(Pagamento $pagamento, string $motivo): NotaFiscal
    {
        Log::info('NFS-e: pagamento inelegível para emissão', [
            'pagamento_id' => $pagamento->id,
            'motivo' => $motivo,
        ]);

        return NotaFiscal::create([
            'pagamento_id' => $pagamento->id,
            'payable_type' => $pagamento->payable_type,
            'payable_id' => $pagamento->payable_id,
            'user_id' => $pagamento->assinante?->usuario_id,
            'ambiente' => $this->gateway->ambiente(),
            'serie' => (string) config('nfse.emissao.serie'),
            // Sem número reservado: um documento inapto não consome sequência.
            // Negativo e único por pagamento para não colidir com o unique
            // (ambiente, serie, n_dps) — números de DPS reais são sempre > 0.
            'n_dps' => -$pagamento->id,
            'dps_id' => 'INAPTA-'.$pagamento->id,
            'status' => NotaFiscal::STATUS_INAPTA,
            'c_trib_nac' => $this->elegibilidade->codigoServico($pagamento) ?? '',
            'valor_servico' => max(0, (int) $pagamento->valor),
            'competencia' => $this->dataCompetencia($pagamento),
            'erro_mensagem' => $motivo,
        ]);
    }

    /**
     * Dados do tomador congelados no momento da emissão.
     *
     * O grupo é opcional no leiaute e o endereço não é exigido, porque a
     * incidência do ISSQN dos nossos serviços ocorre no estabelecimento do
     * prestador. Documento inválido resulta em nota sem tomador identificado,
     * o que é preferível a perder a nota.
     *
     * @return array{numero: ?string, tipo: ?string, nome: ?string, email: ?string}
     */
    private function resolverTomador(Pagamento $pagamento): array
    {
        $usuario = $pagamento->assinante?->user;

        if ($usuario === null) {
            return ['numero' => null, 'tipo' => null, 'nome' => null, 'email' => null];
        }

        $documento = ValidadorDocumento::identificar($usuario->detail?->cpf);

        if ($documento === null && filled($usuario->detail?->cpf)) {
            Log::warning('NFS-e: documento do tomador inválido, emitindo sem identificação', [
                'pagamento_id' => $pagamento->id,
                'user_id' => $usuario->id,
            ]);
        }

        return [
            'numero' => $documento['numero'] ?? null,
            'tipo' => $documento['tipo'] ?? null,
            'nome' => $documento !== null ? $usuario->name : null,
            'email' => $documento !== null ? $usuario->email : null,
        ];
    }

    /**
     * Data de competência no mesmo fuso em que o dhEmi é escrito na DPS.
     *
     * O dhEmi é renderizado em America/Bahia (XmlNfseBuilder::TIMEZONE); calcular
     * a competência a partir da data em UTC faria um pagamento feito entre 00:00
     * e 03:00 UTC cair um dia à frente da emissão em Salvador, resultando na
     * rejeição E0015 (competência posterior ao dhEmi).
     */
    private function dataCompetencia(Pagamento $pagamento): string
    {
        return ($pagamento->created_at ?? now())
            ->setTimezone(XmlNfseBuilder::TIMEZONE)
            ->toDateString();
    }

    private function extrairXmlNfse(Response $resposta): ?string
    {
        $blob = $resposta->json('nfseXmlGZipB64');

        if (blank($blob)) {
            return null;
        }

        try {
            return GzipBase64Codec::decodificar($blob);
        } catch (NfseException $e) {
            Log::warning('NFS-e: não foi possível descompactar o XML retornado', [
                'erro' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * O número da NFS-e é atribuído pela Sefin e só existe no XML autorizado.
     */
    private function extrairNumeroNfse(?string $xml): ?int
    {
        if (blank($xml)) {
            return null;
        }

        if (preg_match('/<nNFSe>(\d+)<\/nNFSe>/', $xml, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    private function motivoIndicaNotaExistente(string $motivo): bool
    {
        return str_contains($motivo, 'Já existe nota fiscal');
    }
}
