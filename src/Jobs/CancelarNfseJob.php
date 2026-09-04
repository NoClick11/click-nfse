<?php

namespace NfseNacional\Jobs;

use NfseNacional\Exceptions\NfseRejeicaoException;
use NfseNacional\Models\NotaFiscal;
use NfseNacional\Services\NfseCancelamentoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cancela a NFS-e de um pagamento estornado.
 */
class CancelarNfseJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 5;

    /** @var array<int, int> */
    public $backoff = [120, 600, 1800, 3600, 10800];

    public function __construct(
        public NotaFiscal $nota,
        public string $codigoMotivo = NotaFiscal::MOTIVO_SERVICO_NAO_PRESTADO,
        public string $descricaoMotivo = 'Estorno do pagamento',
    ) {
        $this->onQueue('nfse');
    }

    public function uniqueId(): string
    {
        return 'nfse-cancelamento-'.$this->nota->id;
    }

    public function uniqueFor(): int
    {
        return 3600;
    }

    public function handle(NfseCancelamentoService $cancelamento): void
    {
        $nota = $this->nota->fresh() ?? $this->nota;

        if ($nota->status === NotaFiscal::STATUS_CANCELADA) {
            return;
        }

        // Sem chave de acesso não há documento na Sefin: o estorno ocorreu
        // antes de a nota ser autorizada, então basta encerrar localmente.
        if (! $nota->estaAutorizada()) {
            $cancelamento->cancelarLocalmente($nota, $this->descricaoMotivo);

            return;
        }

        try {
            $cancelamento->cancelar($nota, $this->codigoMotivo, $this->descricaoMotivo);
        } catch (NfseRejeicaoException $e) {
            // Recusa por regra de negócio não se resolve repetindo o envio.
            Log::error('NFS-e: cancelamento recusado, sem nova tentativa automática', [
                'nota_id' => $nota->id,
                'erros' => $e->erros,
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('NFS-e: cancelamento falhou após todas as tentativas', [
            'nota_id' => $this->nota->id,
            'erro' => $e->getMessage(),
        ]);
    }
}
