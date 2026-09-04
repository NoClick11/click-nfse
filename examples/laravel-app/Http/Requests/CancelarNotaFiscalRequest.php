<?php

namespace App\Http\Requests\Api\V1\Admin\NotaFiscal;

use NfseNacional\Models\NotaFiscal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CancelarNotaFiscalRequest extends FormRequest
{
    /**
     * A autorização é feita na rota, via permissão do Spatie.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'codigo_motivo' => ['required', Rule::in([
                NotaFiscal::MOTIVO_ERRO_EMISSAO,
                NotaFiscal::MOTIVO_SERVICO_NAO_PRESTADO,
                NotaFiscal::MOTIVO_OUTROS,
            ])],
            // O schema da NFS-e exige justificativa entre 15 e 255 caracteres.
            'motivo' => ['required', 'string', 'min:15', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'codigo_motivo.required' => 'Informe o motivo do cancelamento.',
            'codigo_motivo.in' => 'Motivo de cancelamento inválido.',
            'motivo.required' => 'Descreva a justificativa do cancelamento.',
            'motivo.min' => 'A justificativa deve ter ao menos 15 caracteres, conforme exigido pela Sefin.',
            'motivo.max' => 'A justificativa não pode passar de 255 caracteres.',
        ];
    }
}
