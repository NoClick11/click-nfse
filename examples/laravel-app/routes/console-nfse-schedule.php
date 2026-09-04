<?php

/*
|--------------------------------------------------------------------------
| Trecho extraído de routes/console.php do projeto original
|--------------------------------------------------------------------------
|
| Agendamento (Illuminate\Support\Facades\Schedule) dos 3 comandos Artisan
| do módulo. Sem eles, notas presas em PROCESSANDO nunca são reconciliadas,
| pedidos de análise fiscal nunca são acompanhados, e o vencimento do
| certificado A1 nunca é alertado.
*/

use Illuminate\Support\Facades\Schedule;

// NFS-e: rede de segurança para notas que ficaram travadas entre o envio e a
// gravação do retorno; acompanhamento dos pedidos de análise fiscal; e alerta
// de vencimento do certificado A1, cuja expiração silenciosa pararia a emissão.
Schedule::command('nfse:reconciliar')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('nfse:acompanhar-analises')->dailyAt('06:00');
Schedule::command('nfse:verificar-certificado')->dailyAt('06:30');
