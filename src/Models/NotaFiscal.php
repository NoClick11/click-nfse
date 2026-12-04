<?php

namespace ClickNfse\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class NotaFiscal extends Model
{
    protected $table = 'notas_fiscais';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'emitente', 'faturavel_type', 'faturavel_id', 'referencia_externa',
        'ambiente', 'serie', 'n_dps', 'dps_id', 'chave_acesso', 'numero_nfse',
        'status', 'c_trib_nac', 'descricao_servico', 'valor_servico', 'competencia',
        'tomador_documento', 'tomador_tipo_doc', 'tomador_nome', 'tomador_email',
        'dps_xml', 'nfse_xml', 'resposta_api', 'erros', 'erro_mensagem', 'tentativas',
        'cancelamento_status', 'cancelamento_tipo_evento', 'cancelamento_n_ped',
        'cancelamento_evento_id', 'cancelamento_motivo_codigo', 'cancelamento_motivo',
        'cancelamento_xml', 'cancelamento_retorno_xml', 'cancelamento_erros', 'cancelado_at',
        'emitido_at', 'versoes_anteriores',
    ];

    /** Linha criada e número alocado, ainda não enviada à Sefin. */
    public const STATUS_PENDENTE = 'PENDENTE';

    /** Envio em andamento. Se ficar preso aqui, a reconciliação resolve. */
    public const STATUS_PROCESSANDO = 'PROCESSANDO';

    public const STATUS_AUTORIZADA = 'AUTORIZADA';

    /** Rejeitada por regra de negócio: reenviar sozinho só repetiria a rejeição. */
    public const STATUS_REJEITADA = 'REJEITADA';

    /** Falha técnica (rede, 5xx). Reprocessável automaticamente. */
    public const STATUS_ERRO = 'ERRO';

    public const STATUS_CANCELADA = 'CANCELADA';

    /** Pagamento não elegível para emissão (ex.: produto sem código de serviço). */
    public const STATUS_INAPTA = 'INAPTA';

    /**
     * Número já reservado, aguardando a confirmação do percentual de tributos
     * do mês (Simples Nacional). Emitida assim que o percentual é confirmado.
     */
    public const STATUS_AGUARDANDO_ALIQUOTA = 'AGUARDANDO_ALIQUOTA';

    /** Evento de cancelamento (101101) enviado, aguardando confirmação. */
    public const CANC_SOLICITADO = 'SOLICITADO';

    public const CANC_DEFERIDO = 'DEFERIDO';

    public const CANC_INDEFERIDO = 'INDEFERIDO';

    /** Prazo direto expirado: pedido de análise fiscal (101103) registrado. */
    public const CANC_ANALISE_SOLICITADA = 'ANALISE_SOLICITADA';

    public const CANC_ERRO = 'ERRO';

    /** Códigos de justificativa de cancelamento aceitos pelo schema (TSCodJustCanc). */
    public const MOTIVO_ERRO_EMISSAO = '1';

    public const MOTIVO_SERVICO_NAO_PRESTADO = '2';

    public const MOTIVO_OUTROS = '9';

    /** Tipos de evento do Sistema Nacional NFS-e. */
    public const EVENTO_CANCELAMENTO = '101101';

    public const EVENTO_CANCELAMENTO_SUBSTITUICAO = '105102';

    public const EVENTO_SOLICITACAO_ANALISE_FISCAL = '101103';

    public const EVENTO_CANCELAMENTO_DEFERIDO = '105104';

    public const EVENTO_CANCELAMENTO_INDEFERIDO = '105105';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'competencia' => 'date',
            'emitido_at' => 'datetime',
            'cancelado_at' => 'datetime',
            'resposta_api' => 'array',
            'erros' => 'array',
            'cancelamento_erros' => 'array',
            'versoes_anteriores' => 'array',
        ];
    }

    /**
     * O que originou a nota no domínio do host: o model que implementa
     * ClickNfse\Contracts\Faturavel.
     */
    public function faturavel(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * A nota existe na Sefin e ainda produz efeitos fiscais.
     */
    public function estaAutorizada(): bool
    {
        return $this->status === self::STATUS_AUTORIZADA;
    }

    public function estaCancelada(): bool
    {
        return $this->status === self::STATUS_CANCELADA;
    }

    /**
     * Uma nota cancelada pode ser substituída por uma nova (ex.: percentual de
     * tributos errado). Continua sendo a única nota do faturável: os dados da
     * cancelada vão para `versoes_anteriores`.
     */
    public function podeEmitirNovamente(): bool
    {
        return $this->estaCancelada() && $this->faturavel_id !== null;
    }

    /**
     * Placeholder de um pagamento que não pôde gerar nota (ex.: tomador sem
     * CPF/CNPJ válido). Pode ser emitida manualmente após o cadastro ser
     * regularizado.
     */
    public function estaInapta(): bool
    {
        return $this->status === self::STATUS_INAPTA;
    }

    /**
     * Reenvio automático: só quando a falha foi técnica ou o envio nunca ocorreu.
     *
     * Rejeição por regra de negócio fica de fora de propósito — reenviar sozinha
     * apenas repetiria o mesmo erro.
     */
    public function podeReemitir(): bool
    {
        return in_array($this->status, [
            self::STATUS_PENDENTE,
            self::STATUS_ERRO,
            self::STATUS_AGUARDANDO_ALIQUOTA,
        ], true);
    }

    /**
     * Reenvio manual (painel): inclui a rejeitada, porque a correção de dados ou
     * de código que justifica reenviar é justamente o que o admin fez antes de
     * acionar a reemissão.
     */
    public function podeReemitirManualmente(): bool
    {
        return in_array($this->status, [
            self::STATUS_PENDENTE,
            self::STATUS_ERRO,
            self::STATUS_REJEITADA,
            self::STATUS_AGUARDANDO_ALIQUOTA,
        ], true);
    }

    /**
     * Valor do serviço em reais, no formato exigido pela DPS (2 casas, ponto decimal).
     */
    public function valorServicoFormatado(): string
    {
        return number_format($this->valor_servico / 100, 2, '.', '');
    }
}
