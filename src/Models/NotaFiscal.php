<?php

namespace NfseNacional\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;

#[Fillable([
    'pagamento_id', 'payable_type', 'payable_id', 'user_id',
    'ambiente', 'serie', 'n_dps', 'dps_id', 'chave_acesso', 'numero_nfse',
    'status', 'c_trib_nac', 'valor_servico', 'competencia',
    'tomador_documento', 'tomador_tipo_doc', 'tomador_nome', 'tomador_email',
    'dps_xml', 'nfse_xml', 'resposta_api', 'erros', 'erro_mensagem', 'tentativas',
    'cancelamento_status', 'cancelamento_tipo_evento', 'cancelamento_n_ped',
    'cancelamento_evento_id', 'cancelamento_motivo_codigo', 'cancelamento_motivo',
    'cancelamento_xml', 'cancelamento_retorno_xml', 'cancelamento_erros', 'cancelado_at',
    'emitido_at',
])]
class NotaFiscal extends Model
{
    use LogsActivity;

    protected $table = 'notas_fiscais';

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
        ];
    }

    public function pagamento(): BelongsTo
    {
        return $this->belongsTo(Pagamento::class);
    }

    /**
     * Produto que originou a nota (Assinatura, CompraPlanilha ou CompraCurso).
     */
    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * A nota existe na Sefin e ainda produz efeitos fiscais.
     */
    public function estaAutorizada(): bool
    {
        return $this->status === self::STATUS_AUTORIZADA;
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
        return in_array($this->status, [self::STATUS_PENDENTE, self::STATUS_ERRO], true);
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
