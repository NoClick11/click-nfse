<?php

namespace NfseNacional\Console\Commands;

use NfseNacional\Models\NotaFiscal;
use NfseNacional\Services\NfseEmissaoService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('nfse:reconciliar {--minutos=15 : Idade mínima, em minutos, para considerar a nota travada}')]
#[Description('Consulta na Sefin o desfecho de notas que ficaram travadas em processamento')]
class ReconciliarNotasCommand extends Command
{
    /**
     * Rede de segurança para notas cujo envio foi feito mas o resultado não
     * chegou a ser gravado — por queda do worker entre o POST e o save, por
     * exemplo. Sem isso a nota poderia existir na Sefin e não no sistema.
     */
    public function handle(NfseEmissaoService $emissao): int
    {
        $minutos = (int) $this->option('minutos');

        $notas = NotaFiscal::query()
            ->whereIn('status', [
                NotaFiscal::STATUS_PENDENTE,
                NotaFiscal::STATUS_PROCESSANDO,
                NotaFiscal::STATUS_ERRO,
            ])
            ->whereNotNull('dps_xml')
            ->where('updated_at', '<', now()->subMinutes($minutos))
            ->get();

        if ($notas->isEmpty()) {
            $this->components->info('Nenhuma nota pendente de reconciliação.');

            return self::SUCCESS;
        }

        $reconciliadas = 0;

        foreach ($notas as $nota) {
            try {
                $antes = $nota->status;
                $nota = $emissao->reconciliar($nota);

                if ($nota->status !== $antes) {
                    $reconciliadas++;
                    $this->components->twoColumnDetail(
                        "Nota #{$nota->id}",
                        "<info>{$antes} → {$nota->status}</info>"
                    );
                }
            } catch (Throwable $e) {
                Log::error('NFS-e: falha ao reconciliar nota', [
                    'nota_id' => $nota->id,
                    'erro' => $e->getMessage(),
                ]);

                $this->components->warn("Nota #{$nota->id}: {$e->getMessage()}");
            }
        }

        $this->components->info(
            "{$notas->count()} nota(s) verificada(s), {$reconciliadas} atualizada(s)."
        );

        return self::SUCCESS;
    }
}
