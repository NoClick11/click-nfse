<?php

namespace NfseNacional\Services;

/**
 * Confere os dígitos verificadores de CPF e CNPJ.
 *
 * A coluna user_details.cpf é preenchida sem validação, então um documento
 * malformado chegaria até a Sefin e derrubaria a emissão inteira. Como o grupo
 * do tomador é opcional no leiaute, é preferível detectar o problema aqui e
 * emitir a nota sem identificação do tomador a perder a nota por completo.
 */
final class ValidadorDocumento
{
    public const TIPO_CPF = 'CPF';

    public const TIPO_CNPJ = 'CNPJ';

    /**
     * Identifica e valida o documento, devolvendo o tipo e os dígitos limpos.
     *
     * @return array{tipo: string, numero: string}|null
     */
    public static function identificar(?string $documento): ?array
    {
        $digitos = preg_replace('/\D/', '', (string) $documento) ?? '';

        if (strlen($digitos) === 11 && self::cpfValido($digitos)) {
            return ['tipo' => self::TIPO_CPF, 'numero' => $digitos];
        }

        if (strlen($digitos) === 14 && self::cnpjValido($digitos)) {
            return ['tipo' => self::TIPO_CNPJ, 'numero' => $digitos];
        }

        return null;
    }

    public static function cpfValido(string $cpf): bool
    {
        $cpf = preg_replace('/\D/', '', $cpf) ?? '';

        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf) === 1) {
            return false;
        }

        foreach ([9, 10] as $posicao) {
            $soma = 0;

            for ($i = 0; $i < $posicao; $i++) {
                $soma += (int) $cpf[$i] * (($posicao + 1) - $i);
            }

            $resto = $soma % 11;
            $digito = $resto < 2 ? 0 : 11 - $resto;

            if ((int) $cpf[$posicao] !== $digito) {
                return false;
            }
        }

        return true;
    }

    public static function cnpjValido(string $cnpj): bool
    {
        $cnpj = preg_replace('/\D/', '', $cnpj) ?? '';

        if (strlen($cnpj) !== 14 || preg_match('/^(\d)\1{13}$/', $cnpj) === 1) {
            return false;
        }

        foreach ([12, 13] as $posicao) {
            $soma = 0;
            $peso = $posicao - 7;

            for ($i = 0; $i < $posicao; $i++) {
                $soma += (int) $cnpj[$i] * $peso;
                $peso = $peso === 2 ? 9 : $peso - 1;
            }

            $resto = $soma % 11;
            $digito = $resto < 2 ? 0 : 11 - $resto;

            if ((int) $cnpj[$posicao] !== $digito) {
                return false;
            }
        }

        return true;
    }
}
