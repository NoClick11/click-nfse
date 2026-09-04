<?php

/*
|--------------------------------------------------------------------------
| Trecho extraído de routes/api/admin.php do projeto original
|--------------------------------------------------------------------------
|
| Não é um arquivo funcional isolado — mostra apenas o import do controller
| e o bloco de rotas de notas fiscais dentro do grupo:
|
|   Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(...)
|
| Todas as rotas usam a permissão (Spatie Permission) "gerenciar notas fiscais".
*/

use App\Http\Controllers\Api\V1\Admin\NotaFiscalController as AdminNotaFiscalController;
use Illuminate\Support\Facades\Route;

// Notas fiscais (NFS-e)
Route::post('notas-fiscais/convenio/atualizar', [AdminNotaFiscalController::class, 'atualizarConvenio'])->can('gerenciar notas fiscais');
Route::get('notas-fiscais/metricas', [AdminNotaFiscalController::class, 'metricas'])->can('gerenciar notas fiscais');
Route::get('notas-fiscais', [AdminNotaFiscalController::class, 'index'])->can('gerenciar notas fiscais');
Route::get('notas-fiscais/{notaFiscal}', [AdminNotaFiscalController::class, 'show'])->can('gerenciar notas fiscais');
Route::get('notas-fiscais/{notaFiscal}/danfse', [AdminNotaFiscalController::class, 'danfse'])->can('gerenciar notas fiscais');
Route::get('notas-fiscais/{notaFiscal}/xml', [AdminNotaFiscalController::class, 'xml'])->can('gerenciar notas fiscais');
Route::post('notas-fiscais/{notaFiscal}/emitir', [AdminNotaFiscalController::class, 'emitir'])->can('gerenciar notas fiscais');
Route::post('notas-fiscais/{notaFiscal}/reemitir', [AdminNotaFiscalController::class, 'reemitir'])->can('gerenciar notas fiscais');
Route::post('notas-fiscais/{notaFiscal}/cancelar', [AdminNotaFiscalController::class, 'cancelar'])->can('gerenciar notas fiscais');
