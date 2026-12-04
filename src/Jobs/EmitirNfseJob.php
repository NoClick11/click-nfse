<?php

namespace ClickNfse\Jobs;

use ClickNfse\Contracts\Faturavel;
use ClickNfse\Exceptions\NfseAliquotaDesatualizadaException;
use ClickNfse\Exceptions\NfseRejeicaoException;
use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\NfseEmissaoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Emite a NFS-e de um faturável confirmado.
 *
 * Roda na fila dedicada "nfse" para que uma indisponibilidade da Sefin não
 * atrase o restante do sistema.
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

    public function __construct(public Model&Faturavel $faturavel)
    {
        $this->onQueue('nfse');
    }

    /**
     * Impede que webhooks reentregues enfileirem o mesmo faturável em paralelo.
     */
    public function uniqueId(): string
    {
        return 'nfse-emissao-'.$this->faturavel->getMorphClass().'-'.$this->faturavel->getKey();
    }

    public function uniqueFor(): int
    {
        return 3600;
    }

    public function handle(NfseEmissaoService $emissao): void
    {
        $nota = $emissao->prepararNota($this->faturavel);

        if ($nota->status === NotaFiscal::STATUS_INAPTA) {
            return;
        }

        if ($nota->status === NotaFiscal::STATUS_AUTORIZADA) {
            return;
        }

        try {
            $emissao->emitir($nota);
        } catch (NfseAliquotaDesatualizadaException) {
            // Travada pela virada de mês: repetir com backoff não adianta. A
            // nota fica AGUARDANDO_ALIQUOTA e deve ser reenfileirada quando o
            // percentual do mês for confirmado.
            Log::warning('NFS-e: emissão em espera até a atualização da alíquota do mês', [
                'faturavel_type' => $this->faturavel->getMorphClass(),
                'faturavel_id' => $this->faturavel->getKey(),
                'nota_id' => $nota->id,
            ]);
        } catch (NfseRejeicaoException $e) {
            // Rejeição é erro de negócio: repetir o envio produziria a mesma
            // resposta. A nota fica REJEITADA no painel para correção manual.
            Log::error('NFS-e: emissão rejeitada, sem nova tentativa automática', [
                'faturavel_type' => $this->faturavel->getMorphClass(),
                'faturavel_id' => $this->faturavel->getKey(),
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
            'faturavel_type' => $this->faturavel->getMorphClass(),
            'faturavel_id' => $this->faturavel->getKey(),
            'erro' => $e->getMessage(),
        ]);
    }
}
