<?php

namespace NfseNacional\Jobs;

use NfseNacional\Models\NotaFiscal;
use NfseNacional\Services\NfseCancelamentoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Acompanha o desfecho de um pedido de análise fiscal de cancelamento.
 *
 * A fiscalização municipal responde no seu próprio tempo, então o job se
 * reagenda enquanto não houver decisão, até um teto — passado o prazo, o caso
 * fica para tratamento humano em vez de ocupar a fila indefinidamente.
 */
class AcompanharAnaliseFiscalNfseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = 3600;

    /** Intervalo entre consultas à Sefin. */
    private const INTERVALO_HORAS = 12;

    /** Após este prazo o acompanhamento automático é encerrado. */
    private const LIMITE_DIAS = 30;

    public function __construct(public NotaFiscal $nota)
    {
        $this->onQueue('nfse');
    }

    public function handle(NfseCancelamentoService $cancelamento): void
    {
        $nota = $this->nota->fresh();

        if ($nota === null || $nota->cancelamento_status !== NotaFiscal::CANC_ANALISE_SOLICITADA) {
            return;
        }

        $nota = $cancelamento->consultarResultadoAnalise($nota);

        if ($nota->cancelamento_status !== NotaFiscal::CANC_ANALISE_SOLICITADA) {
            return;
        }

        if ($nota->updated_at?->diffInDays(now()) >= self::LIMITE_DIAS) {
            Log::warning('NFS-e: análise fiscal sem resposta dentro do prazo de acompanhamento', [
                'nota_id' => $nota->id,
                'chave_acesso' => $nota->chave_acesso,
                'dias' => self::LIMITE_DIAS,
            ]);

            return;
        }

        self::dispatch($nota)->delay(now()->addHours(self::INTERVALO_HORAS));
    }
}
