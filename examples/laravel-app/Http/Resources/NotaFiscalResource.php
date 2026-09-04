<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\Assinatura;
use App\Models\CompraCurso;
use App\Models\CompraPlanilha;
use NfseNacional\Models\NotaFiscal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin NotaFiscal
 */
class NotaFiscalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ambiente' => $this->ambiente,
            'status' => $this->status,
            'numero_nfse' => $this->numero_nfse,
            'chave_acesso' => $this->chave_acesso,
            'serie' => $this->serie,
            'n_dps' => $this->n_dps,
            'codigo_servico' => $this->c_trib_nac,
            'produto' => $this->rotuloProduto(),
            // Em centavos, como pagamentos.valor — a formatação fica no front.
            'valor_servico' => $this->valor_servico,
            'competencia' => $this->competencia?->toDateString(),
            'tomador' => [
                'nome' => $this->tomador_nome,
                'documento' => $this->tomador_documento,
                'tipo_documento' => $this->tomador_tipo_doc,
            ],
            'erro_mensagem' => $this->erro_mensagem,
            'tentativas' => $this->tentativas,
            'cancelamento_status' => $this->cancelamento_status,
            'pode_reemitir' => $this->podeReemitirManualmente(),
            'pode_emitir' => $this->estaInapta(),
            'pode_cancelar' => $this->estaAutorizada(),
            'tem_xml' => filled($this->nfse_xml),
            'emitido_at' => $this->emitido_at?->toIso8601String(),
            'cancelado_at' => $this->cancelado_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Nome legível do produto que originou a nota.
     */
    private function rotuloProduto(): string
    {
        return match ($this->payable_type) {
            Assinatura::class => 'Assinatura',
            CompraPlanilha::class => 'Planilha',
            CompraCurso::class => 'Curso',
            default => 'Outro',
        };
    }
}
