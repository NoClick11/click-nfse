<?php

namespace ClickNfse\Services;

use ClickNfse\Contracts\Emitente;
use ClickNfse\Contracts\Faturavel;
use ClickNfse\Exceptions\NfseAliquotaDesatualizadaException;
use ClickNfse\Exceptions\NfseException;
use ClickNfse\Exceptions\NfseRejeicaoException;
use ClickNfse\Models\NotaFiscal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Orquestra a emissão da NFS-e a partir de um faturável confirmado.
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
        private Emitentes $emitentes,
        private NfseElegibilidadeService $elegibilidade,
        private SequenciaDpsService $sequencia,
        private DpsXmlBuilder $builder,
    ) {}

    /**
     * Cria (ou recupera) a linha da nota para um faturável.
     *
     * É idempotente: chamadas repetidas para o mesmo faturável devolvem sempre
     * a mesma nota, o que protege contra o webhook do gateway ser reentregue.
     */
    public function prepararNota(Model&Faturavel $faturavel): NotaFiscal
    {
        $existente = NotaFiscal::query()
            ->where('faturavel_type', $faturavel->getMorphClass())
            ->where('faturavel_id', $faturavel->getKey())
            ->first();

        if ($existente !== null) {
            return $existente;
        }

        $motivo = $this->elegibilidade->motivoInelegibilidade($faturavel);

        // Registrar o caso inapto (em vez de simplesmente não fazer nada) é o
        // que permite enxergar depois por que um faturável ficou sem documento
        // fiscal.
        if ($motivo !== null && ! $this->motivoIndicaNotaExistente($motivo)) {
            return $this->registrarInapta($faturavel, $motivo);
        }

        $emitente = $this->emitentes->doFaturavel($faturavel);

        return DB::transaction(function () use ($faturavel, $emitente): NotaFiscal {
            return NotaFiscal::create([
                'faturavel_type' => $faturavel->getMorphClass(),
                'faturavel_id' => $faturavel->getKey(),
                ...$this->atributosDeEmissao($faturavel, $emitente),
            ]);
        });
    }

    /**
     * Emite manualmente uma nota INAPTA cujo impedimento já foi regularizado.
     *
     * Uma nota inapta é apenas um placeholder: não reservou número nem gerou
     * DPS. Quando o que travou a emissão é corrigido — tipicamente o CPF do
     * tomador ausente ou inválido — reavaliamos a elegibilidade e, se agora o
     * faturável gera nota, convertemos o próprio registro em uma nota PENDENTE
     * (reservando número e dados do tomador) e enviamos. Reusar a linha em vez
     * de criar outra preserva o histórico e o id já visível ao operador.
     */
    public function emitirInapta(NotaFiscal $nota): NotaFiscal
    {
        if ($nota->status !== NotaFiscal::STATUS_INAPTA) {
            throw new NfseException(
                "Nota {$nota->id} está com status {$nota->status} e não é uma nota inapta."
            );
        }

        $faturavel = $this->faturavelDa($nota);

        if ($faturavel === null) {
            throw new NfseException("Nota {$nota->id} não tem faturável associado.");
        }

        $motivo = $this->elegibilidade->motivoInelegibilidade($faturavel, $nota);

        if ($motivo !== null) {
            // Ainda inapta: atualiza o motivo visível no painel e interrompe.
            $nota->forceFill(['erro_mensagem' => $motivo])->save();

            throw new NfseException($motivo);
        }

        $emitente = $this->emitentes->doFaturavel($faturavel);

        $nota = DB::transaction(function () use ($nota, $faturavel, $emitente): NotaFiscal {
            $nota->forceFill([
                ...$this->atributosDeEmissao($faturavel, $emitente),
                'erro_mensagem' => null,
                'erros' => null,
            ])->save();

            return $nota;
        });

        return $this->emitir($nota);
    }

    /**
     * Campos fiscais da nota cancelada guardados em `versoes_anteriores` quando
     * ela é substituída.
     */
    private const CAMPOS_DA_VERSAO = [
        'n_dps', 'dps_id', 'chave_acesso', 'numero_nfse', 'valor_servico', 'competencia',
        'emitido_at', 'cancelado_at', 'cancelamento_status', 'cancelamento_motivo_codigo',
        'cancelamento_motivo', 'dps_xml', 'nfse_xml', 'cancelamento_xml', 'cancelamento_retorno_xml',
    ];

    /**
     * Substitui uma nota cancelada por uma nova emissão do mesmo faturável
     * (ex.: percentual de tributos errado).
     *
     * O faturável continua com uma única nota: os dados da cancelada (número,
     * chave, XMLs) são arquivados em `versoes_anteriores` e a linha volta a
     * PENDENTE com número de DPS novo. Mantém a competência original e usa o
     * percentual de tributos vigente, por isso ele deve ser corrigido antes.
     *
     * @throws NfseException quando a nota não puder ser substituída
     */
    public function emitirNovamente(NotaFiscal $nota): NotaFiscal
    {
        if (! $nota->estaCancelada()) {
            throw new NfseException("Nota {$nota->id} está com status {$nota->status}: só notas canceladas podem ser emitidas novamente.");
        }

        $faturavel = $this->faturavelDa($nota);

        if ($faturavel === null) {
            throw new NfseException("Nota {$nota->id} não tem faturável associado.");
        }

        $emitente = $this->emitentes->daNota($nota);

        if ((int) $nota->ambiente !== $emitente->nfseAmbiente()) {
            throw new NfseException('A nota cancelada é de outro ambiente (produção/homologação) e não pode ser emitida novamente neste.');
        }

        // A própria nota cancelada não impede: é justamente o caso.
        $motivo = $this->elegibilidade->motivoInelegibilidade($faturavel);

        if ($motivo !== null && ! $this->motivoIndicaNotaExistente($motivo)) {
            throw new NfseException($motivo);
        }

        DB::transaction(function () use ($nota, $faturavel, $emitente): void {
            $versao = ['substituida_em' => now()->toIso8601String()]
                + collect(self::CAMPOS_DA_VERSAO)->mapWithKeys(fn (string $campo) => [$campo => $nota->getAttribute($campo)])->all();

            $competencia = $nota->competencia->toDateString();

            $nota->forceFill([
                ...$this->atributosDeEmissao($faturavel, $emitente),
                'competencia' => $competencia,
                'versoes_anteriores' => [...($nota->versoes_anteriores ?? []), $versao],
                'chave_acesso' => null,
                'numero_nfse' => null,
                'dps_xml' => null,
                'nfse_xml' => null,
                'resposta_api' => null,
                'erros' => null,
                'erro_mensagem' => null,
                'tentativas' => 0,
                'cancelamento_status' => null,
                'cancelamento_tipo_evento' => null,
                'cancelamento_n_ped' => null,
                'cancelamento_evento_id' => null,
                'cancelamento_motivo_codigo' => null,
                'cancelamento_motivo' => null,
                'cancelamento_xml' => null,
                'cancelamento_retorno_xml' => null,
                'cancelamento_erros' => null,
                'cancelado_at' => null,
                'emitido_at' => null,
            ])->save();
        });

        Log::info('NFS-e: nota cancelada substituída por nova emissão', [
            'nota_id' => $nota->id,
            'faturavel_type' => $nota->faturavel_type,
            'faturavel_id' => $nota->faturavel_id,
            'n_dps' => $nota->n_dps,
        ]);

        return $this->emitir($nota);
    }

    /**
     * Atributos fiscais de uma nota pronta para envio: número reservado, DPS id,
     * código de tributação, competência e tomador congelados do faturável.
     *
     * @return array<string, mixed>
     */
    private function atributosDeEmissao(Model&Faturavel $faturavel, Emitente $emitente): array
    {
        $ambiente = $emitente->nfseAmbiente();
        $serie = $emitente->nfseSerie();
        $numero = $this->sequencia->proximoNumero($ambiente, $serie, $emitente->nfseChaveEmitente());
        $dados = $emitente->nfseDadosEmitente();

        $tomador = $this->resolverTomador($faturavel);

        return [
            'emitente' => $emitente->nfseChaveEmitente(),
            'ambiente' => $ambiente,
            'serie' => $serie,
            'n_dps' => $numero,
            'dps_id' => DpsIdGenerator::paraDps(
                (string) $dados['cod_municipio'],
                DpsIdGenerator::TIPO_INSCRICAO_CNPJ,
                (string) $dados['cnpj'],
                $serie,
                $numero,
            ),
            'status' => NotaFiscal::STATUS_PENDENTE,
            'c_trib_nac' => $this->elegibilidade->codigoServico($faturavel),
            // A descrição é congelada aqui porque a DPS é remontada a cada
            // tentativa de envio: buscá-la no faturável na hora faria uma
            // reemissão sair com texto diferente do documento original.
            'descricao_servico' => $faturavel->nfseDescricaoServico(),
            'referencia_externa' => $faturavel->nfseReferenciaExterna(),
            'valor_servico' => $faturavel->nfseValorEmCentavos(),
            'competencia' => $this->dataCompetencia($faturavel),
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

    /** Chave gravada na nota INAPTA de um faturável que ainda não tem emitente. */
    public const SEM_EMITENTE = 'sem-emitente';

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

        $contexto = $this->emitentes->contextoDaNota($nota);

        $this->garantirAliquotaDoMes($nota, $contexto->emitente);

        for ($avancos = 0; $avancos <= self::MAX_AVANCOS_DE_NUMERO; $avancos++) {
            $resultado = $this->tentarEmitir($nota, $contexto);

            if ($resultado !== null) {
                return $resultado;
            }

            // null significa número já usado na Sefin: renumera e tenta de novo.
            $nota = $this->reservarNovoNumero($nota, $contexto->emitente);
        }

        return $this->registrarFalhaTecnica(
            $nota,
            'A sequência local está muito atrás da Sefin: '.self::MAX_AVANCOS_DE_NUMERO
            .' números consecutivos da série '.$nota->serie.' já estavam em uso. '
            .'Ajuste o último número da série em nfse_sequencias.'
        );
    }

    /**
     * Segura a nota enquanto a alíquota do mês não foi confirmada.
     *
     * O percentual é manual e reajustado todo mês: virada de mês sem
     * atualização emitiria com a alíquota do mês anterior. A nota fica
     * AGUARDANDO_ALIQUOTA (número já reservado) e é emitida retroativamente
     * quando o percentual for confirmado. Só vale para optante do Simples
     * Nacional, único regime em que o pTotTribSN é obrigatório e mensal.
     */
    private function garantirAliquotaDoMes(NotaFiscal $nota, Emitente $emitente): void
    {
        if ((int) $emitente->nfseRegime()['op_simp_nac'] !== 3 || $emitente->nfseAliquotaDoMesConfirmada()) {
            return;
        }

        $nota->forceFill([
            'status' => NotaFiscal::STATUS_AGUARDANDO_ALIQUOTA,
            'erro_mensagem' => 'Aguardando atualização da alíquota do mês.',
        ])->save();

        throw NfseAliquotaDesatualizadaException::paraMesAtual();
    }

    /**
     * Envia a DPS uma vez.
     *
     * Devolve a nota quando há desfecho definitivo, ou null quando a Sefin
     * recusou por número já utilizado — caso em que cabe renumerar e repetir.
     */
    private function tentarEmitir(NotaFiscal $nota, ContextoEmitente $contexto): ?NotaFiscal
    {
        // Se a Sefin já processou esta DPS numa tentativa anterior cuja resposta
        // se perdeu, reenviar geraria rejeição por duplicidade — recuperar o
        // documento já autorizado é o desfecho correto.
        if (filled($nota->dps_xml) && $contexto->gateway->existeNfseParaDps($nota->dps_id)) {
            return $this->reconciliar($nota);
        }

        $assinado = $contexto->assinador->assinar(
            $this->builder->construir($nota, $contexto->emitente),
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
            $resposta = $contexto->gateway->emitirDps(GzipBase64Codec::codificar($assinado));
        } catch (Throwable $e) {
            return $this->registrarFalhaTecnica($nota, $e->getMessage());
        }

        if ($resposta->successful()) {
            return $this->registrarAutorizacao($nota, $resposta);
        }

        if ($resposta->serverError()) {
            return $this->registrarFalhaTecnica(
                $nota,
                'A Sefin Nacional respondeu '.$resposta->status().' ao receber a DPS.'.$this->trechoDaResposta($resposta)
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
    private function reservarNovoNumero(NotaFiscal $nota, Emitente $emitente): NotaFiscal
    {
        $serie = $nota->serie;
        $anterior = $nota->n_dps;
        $numero = $this->sequencia->proximoNumero($nota->ambiente, $serie, $emitente->nfseChaveEmitente());
        $dados = $emitente->nfseDadosEmitente();

        $nota->forceFill([
            'n_dps' => $numero,
            'dps_id' => DpsIdGenerator::paraDps(
                (string) $dados['cod_municipio'],
                DpsIdGenerator::TIPO_INSCRICAO_CNPJ,
                (string) $dados['cnpj'],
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

    /**
     * Trecho do corpo de uma resposta 5xx, para diagnosticar sem ir aos logs.
     */
    private function trechoDaResposta(Response $resposta): string
    {
        $corpo = Str::limit(trim(strip_tags($resposta->body())), 500);

        return $corpo === '' ? '' : ' Resposta: '.$corpo;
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
        // Ressincronizar a competência com a lógica atual (fuso configurado) e
        // reabrir a nota para envio é o que faz uma correção de bug — como a do
        // E0015 — surtir efeito ao reemitir, sem exigir edição manual no banco.
        if ($nota->status === NotaFiscal::STATUS_REJEITADA) {
            $faturavel = $this->faturavelDa($nota);

            $nota->forceFill([
                'competencia' => $faturavel !== null
                    ? $this->dataCompetencia($faturavel)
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
        $gateway = $this->emitentes->contextoDaNota($nota)->gateway;

        $resposta = $gateway->consultarDps($nota->dps_id);

        if (! $resposta->successful()) {
            return $nota;
        }

        $chave = $resposta->json('chaveAcesso');

        if (blank($chave)) {
            return $nota;
        }

        $nfse = $gateway->consultarNfse($chave);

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
            'faturavel_type' => $nota->faturavel_type,
            'faturavel_id' => $nota->faturavel_id,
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
            'faturavel_type' => $nota->faturavel_type,
            'faturavel_id' => $nota->faturavel_id,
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
            'faturavel_type' => $nota->faturavel_type,
            'faturavel_id' => $nota->faturavel_id,
            'erro' => $mensagem,
        ]);

        throw new NfseException($mensagem);
    }

    private function registrarInapta(Model&Faturavel $faturavel, string $motivo): NotaFiscal
    {
        Log::info('NFS-e: faturável inelegível para emissão', [
            'faturavel_type' => $faturavel->getMorphClass(),
            'faturavel_id' => $faturavel->getKey(),
            'motivo' => $motivo,
        ]);

        // O próprio impedimento pode ser a falta de emitente cadastrado; a nota
        // inapta é registrada mesmo assim, para o caso não sumir.
        try {
            $emitente = $this->emitentes->doFaturavel($faturavel);
        } catch (NfseException) {
            $emitente = null;
        }

        return NotaFiscal::create([
            'emitente' => $emitente?->nfseChaveEmitente() ?? self::SEM_EMITENTE,
            'faturavel_type' => $faturavel->getMorphClass(),
            'faturavel_id' => $faturavel->getKey(),
            'ambiente' => $emitente?->nfseAmbiente() ?? (int) config('nfse.ambiente'),
            'serie' => $emitente?->nfseSerie() ?? (string) config('nfse.emissao.serie'),
            // Sem número nem identificador de DPS: um documento inapto não
            // consome sequência e não chega a existir como declaração. As duas
            // colunas são únicas mas aceitam nulo, e é o unique
            // (faturavel_type, faturavel_id) que impede duplicidade aqui.
            'n_dps' => null,
            'dps_id' => null,
            'status' => NotaFiscal::STATUS_INAPTA,
            'c_trib_nac' => $this->elegibilidade->codigoServico($faturavel) ?? '',
            'descricao_servico' => $faturavel->nfseDescricaoServico(),
            'referencia_externa' => $faturavel->nfseReferenciaExterna(),
            'valor_servico' => max(0, $faturavel->nfseValorEmCentavos()),
            'competencia' => $this->dataCompetencia($faturavel),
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
    private function resolverTomador(Model&Faturavel $faturavel): array
    {
        $tomador = $faturavel->nfseTomador();

        if ($tomador === null) {
            return ['numero' => null, 'tipo' => null, 'nome' => null, 'email' => null];
        }

        $documento = ValidadorDocumento::identificar($tomador->nfseDocumento());

        if ($documento === null && filled($tomador->nfseDocumento())) {
            Log::warning('NFS-e: documento do tomador inválido, emitindo sem identificação', [
                'faturavel_type' => $faturavel->getMorphClass(),
                'faturavel_id' => $faturavel->getKey(),
            ]);
        }

        return [
            'numero' => $documento['numero'] ?? null,
            'tipo' => $documento['tipo'] ?? null,
            'nome' => $documento !== null ? $tomador->nfseNome() : null,
            'email' => $documento !== null ? $tomador->nfseEmail() : null,
        ];
    }

    /**
     * Data de competência no mesmo fuso em que o dhEmi é escrito na DPS.
     *
     * O dhEmi é renderizado no fuso de XmlNfseBuilder::timezone(); calcular a
     * competência a partir da data em UTC faria um fato gerador ocorrido de
     * madrugada cair um dia à frente da emissão local, resultando na rejeição
     * E0015 (competência posterior ao dhEmi).
     */
    private function dataCompetencia(Model&Faturavel $faturavel): string
    {
        return $faturavel->nfseCompetencia()
            ->setTimezone(XmlNfseBuilder::timezone())
            ->toDateString();
    }

    /**
     * O faturável por trás da nota, quando ele ainda existe e continua
     * implementando o contrato.
     *
     * Devolve null em vez de estourar: um model removido do host, ou que deixou
     * de implementar Faturavel, não pode impedir a nota já emitida de ser
     * consultada, baixada ou cancelada.
     */
    private function faturavelDa(NotaFiscal $nota): (Model&Faturavel)|null
    {
        $faturavel = $nota->faturavel;

        return $faturavel instanceof Faturavel && $faturavel instanceof Model
            ? $faturavel
            : null;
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
        return str_contains($motivo, NfseElegibilidadeService::MOTIVO_NOTA_EXISTENTE);
    }
}
