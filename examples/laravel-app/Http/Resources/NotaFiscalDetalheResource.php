<?php

namespace App\Http\Resources\Api\V1\Admin;

use ClickNfse\Models\NotaFiscal;
use Illuminate\Http\Request;

/**
 * EXEMPLO de integração — não faz parte do pacote.
 *
 * Detalhe da nota, com os dados que só interessam na inspeção individual.
 *
 * @mixin NotaFiscal
 */
class NotaFiscalDetalheResource extends NotaFiscalResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'dps_id' => $this->dps_id,
            // Lista bruta devolvida pela Sefin: código, descrição e complemento
            // são o que a contabilidade precisa ler para corrigir a rejeição.
            'erros' => $this->erros,
            'cancelamento' => [
                'status' => $this->cancelamento_status,
                'tipo_evento' => $this->cancelamento_tipo_evento,
                'motivo_codigo' => $this->cancelamento_motivo_codigo,
                'motivo' => $this->cancelamento_motivo,
                'erros' => $this->cancelamento_erros,
            ],
            'faturavel' => [
                'type' => $this->faturavel_type,
                'id' => $this->faturavel_id,
                'referencia_externa' => $this->referencia_externa,
            ],
            'tomador_email' => $this->tomador_email,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ]);
    }
}
