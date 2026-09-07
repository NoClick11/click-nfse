<?php

namespace ClickNfse\Console\Commands;

use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\NfseCancelamentoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AcompanharAnalisesCommand extends Command
{
    protected $signature = 'nfse:acompanhar-analises';

    protected $description = 'Verifica se a fiscalização municipal deferiu ou indeferiu os pedidos de cancelamento pendentes';

    /**
     * Complementa o job de acompanhamento: se um job se perder na fila, a
     * varredura diária garante que nenhum pedido fique esquecido.
     */
    public function handle(NfseCancelamentoService $cancelamento): int
    {
        $notas = NotaFiscal::query()
            ->where('cancelamento_status', NotaFiscal::CANC_ANALISE_SOLICITADA)
            ->get();

        if ($notas->isEmpty()) {
            $this->components->info('Nenhuma análise fiscal pendente.');

            return self::SUCCESS;
        }

        $resolvidas = 0;

        foreach ($notas as $nota) {
            try {
                $nota = $cancelamento->consultarResultadoAnalise($nota);

                if ($nota->cancelamento_status !== NotaFiscal::CANC_ANALISE_SOLICITADA) {
                    $resolvidas++;
                    $this->components->twoColumnDetail(
                        "Nota #{$nota->id}",
                        "<info>{$nota->cancelamento_status}</info>"
                    );
                }
            } catch (Throwable $e) {
                Log::error('NFS-e: falha ao consultar análise fiscal', [
                    'nota_id' => $nota->id,
                    'erro' => $e->getMessage(),
                ]);

                $this->components->warn("Nota #{$nota->id}: {$e->getMessage()}");
            }
        }

        $this->components->info(
            "{$notas->count()} análise(s) consultada(s), {$resolvidas} com desfecho."
        );

        return self::SUCCESS;
    }
}
