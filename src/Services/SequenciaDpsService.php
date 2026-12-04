<?php

namespace ClickNfse\Services;

use Illuminate\Support\Facades\DB;

/**
 * Aloca o número sequencial da DPS (nDPS) por emitente, ambiente e série.
 *
 * A regra E0014 rejeita uma DPS cuja combinação de série, número, município e
 * inscrição federal já exista — ou seja, um número nunca pode ser reutilizado.
 * Por outro lado, a legislação da NFS-e Nacional admite lacunas na sequência.
 *
 * Essa assimetria é o que permite alocar o número e persistir a nota antes de
 * qualquer chamada HTTP: se o envio falhar, a retentativa reaproveita o mesmo
 * número em vez de queimar outro. Gerar número novo a cada tentativa correria
 * o risco de emitir duas notas para o mesmo pagamento, caso a Sefin já tivesse
 * processado a primeira e apenas a resposta tivesse se perdido.
 */
class SequenciaDpsService
{
    /**
     * Reserva e devolve o próximo número disponível.
     *
     * Deve ser chamado dentro da mesma transação que cria a NotaFiscal, para
     * que workers concorrentes nunca observem o mesmo número.
     */
    public function proximoNumero(int $ambiente, string $serie, string $emitente = 'padrao'): int
    {
        return DB::transaction(function () use ($ambiente, $serie, $emitente): int {
            $sequencia = DB::table('nfse_sequencias')
                ->where('emitente', $emitente)
                ->where('ambiente', $ambiente)
                ->where('serie', $serie)
                ->lockForUpdate()
                ->first();

            if ($sequencia === null) {
                // insertOrIgnore porque dois workers podem chegar aqui ao mesmo
                // tempo; o unique(emitente, ambiente, serie) faz o segundo virar no-op.
                DB::table('nfse_sequencias')->insertOrIgnore([
                    'emitente' => $emitente,
                    'ambiente' => $ambiente,
                    'serie' => $serie,
                    'ultimo_numero' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Reobtém já travado: entre o insert e a leitura outro worker
                // pode ter avançado o contador.
                $sequencia = DB::table('nfse_sequencias')
                    ->where('emitente', $emitente)
                    ->where('ambiente', $ambiente)
                    ->where('serie', $serie)
                    ->lockForUpdate()
                    ->first();
            }

            $proximo = (int) $sequencia->ultimo_numero + 1;

            DB::table('nfse_sequencias')
                ->where('id', $sequencia->id)
                ->update([
                    'ultimo_numero' => $proximo,
                    'updated_at' => now(),
                ]);

            return $proximo;
        });
    }

    /**
     * Último número emitido, sem reservar. Útil para exibição no painel.
     */
    public function ultimoNumero(int $ambiente, string $serie, string $emitente = 'padrao'): int
    {
        return (int) DB::table('nfse_sequencias')
            ->where('emitente', $emitente)
            ->where('ambiente', $ambiente)
            ->where('serie', $serie)
            ->value('ultimo_numero');
    }
}
