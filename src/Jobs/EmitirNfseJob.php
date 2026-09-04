<?php

namespace NfseNacional\Jobs;

use NfseNacional\Exceptions\NfseRejeicaoException;
use NfseNacional\Models\NotaFiscal;
use App\Models\Pagamento;
use NfseNacional\Services\NfseEmissaoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Emite a NFS-e de um pagamento confirmado.
 *
 * Roda na fila dedicada "nfse" para que uma indisponibilidade da Sefin não
 * atrase a entrega de planilhas e cursos, que ocupam a fila "high".
 */
class EmitirNfseJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 5;

    /**
     * A Sefin costuma se recuperar de instabilidades em poucos minutos, mas
     * janelas de manutenção passam de uma hora — daí o backoff longo no fim.
     *
     * @var array<int, int>
     */
    public $backoff = [60, 300, 900, 3600, 10800];

    public function __construct(public Pagamento $pagamento)
    {
        $this->onQueue('nfse');
    }

    /**
     * Impede que webhooks reentregues enfileirem o mesmo pagamento em paralelo.
     */
    public function uniqueId(): string
    {
        return 'nfse-emissao-'.$this->pagamento->id;
    }

    public function uniqueFor(): int
    {
        return 3600;
    }

    public function handle(NfseEmissaoService $emissao): void
    {
        $nota = $emissao->prepararNota($this->pagamento);

        if ($nota->status === NotaFiscal::STATUS_INAPTA) {
            return;
        }

        if ($nota->status === NotaFiscal::STATUS_AUTORIZADA) {
            return;
        }

        try {
            $emissao->emitir($nota);
        } catch (NfseRejeicaoException $e) {
            // Rejeição é erro de negócio: repetir o envio produziria a mesma
            // resposta. A nota fica REJEITADA no painel para correção manual.
            Log::error('NFS-e: emissão rejeitada, sem nova tentativa automática', [
                'pagamento_id' => $this->pagamento->id,
                'nota_id' => $nota->id,
                'erros' => $e->erros,
            ]);
        }
    }

    /**
     * Chamado após esgotar as tentativas de falhas técnicas.
     */
    public function failed(Throwable $e): void
    {
        Log::error('NFS-e: emissão falhou após todas as tentativas', [
            'pagamento_id' => $this->pagamento->id,
            'erro' => $e->getMessage(),
        ]);
    }
}
