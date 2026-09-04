<?php

namespace NfseNacional\Exceptions;

/**
 * Rejeição por regra de negócio da Sefin Nacional (respostas 400/403 com a
 * lista de erros). Diferente da NfseException, reenviar o mesmo documento só
 * repetiria a rejeição — exige correção antes de nova tentativa.
 */
class NfseRejeicaoException extends NfseException
{
    /**
     * @param  array<int, array{codigo?: string, descricao?: string, complemento?: string}>  $erros
     */
    public function __construct(
        string $message,
        public readonly array $erros = [],
        public readonly ?int $statusHttp = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Extrai a lista de erros de uma resposta da Sefin.
     *
     * O formato varia conforme o serviço: a emissão devolve "erros" e o
     * registro de eventos devolve "erro" — em ambos os casos uma lista, apesar
     * do singular. Um mesmo objeto solto também é aceito por segurança.
     *
     * @param  array<string, mixed>  $corpo
     * @return array<int, array<string, mixed>>
     */
    public static function extrairErros(array $corpo): array
    {
        $erros = $corpo['erros'] ?? $corpo['erro'] ?? [];

        if ($erros === [] || $erros === null) {
            return [];
        }

        // Um objeto único vira lista de um elemento.
        return array_is_list($erros) ? $erros : [$erros];
    }

    /**
     * Monta uma mensagem legível a partir da lista de erros devolvida pela API.
     *
     * A Sefin devolve as chaves capitalizadas ("Codigo", "Descricao",
     * "Complemento"), mas a documentação as descreve em minúsculas — a leitura
     * é feita sem distinguir maiúsculas para tolerar as duas formas.
     *
     * @param  array<int, array<string, mixed>>  $erros
     */
    public static function apartirDosErros(array $erros, ?int $statusHttp = null): self
    {
        $mensagem = collect($erros)
            ->map(function (array $erro): string {
                $campos = array_change_key_case($erro);

                $texto = trim(($campos['codigo'] ?? '').' - '.($campos['descricao'] ?? ''), ' -');
                $complemento = $campos['complemento'] ?? null;

                return filled($complemento) ? $texto.' ('.$complemento.')' : $texto;
            })
            ->filter()
            ->implode('; ');

        return new self(
            $mensagem !== '' ? $mensagem : 'A Sefin Nacional rejeitou o documento sem detalhar o motivo.',
            $erros,
            $statusHttp,
        );
    }
}
