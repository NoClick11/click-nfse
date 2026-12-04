<?php

namespace ClickNfse\Exceptions;

/**
 * A alíquota (percentual de tributos) não foi confirmada no mês corrente.
 *
 * Não é falha técnica nem rejeição: a nota fica aguardando e é emitida
 * retroativamente assim que o percentual do mês for confirmado.
 */
class NfseAliquotaDesatualizadaException extends NfseException
{
    public static function paraMesAtual(): self
    {
        return new self(
            'Emissão travada: o percentual de tributos ainda não foi atualizado neste mês. '
            .'Confirme o percentual do mês para liberar a emissão das notas em espera.'
        );
    }
}
