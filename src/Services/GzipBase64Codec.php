<?php

namespace NfseNacional\Services;

use NfseNacional\Exceptions\NfseException;

/**
 * A API do Sistema Nacional NFS-e trafega os documentos XML compactados em
 * GZip e representados em base64binary dentro do corpo JSON.
 */
final class GzipBase64Codec
{
    /**
     * Prepara um XML para envio: GZip seguido de base64.
     */
    public static function codificar(string $xml): string
    {
        $comprimido = gzencode($xml, 9);

        if ($comprimido === false) {
            throw new NfseException('Falha ao comprimir o XML em GZip.');
        }

        return base64_encode($comprimido);
    }

    /**
     * Recupera o XML de um campo devolvido pela API.
     *
     * A Sefin ocasionalmente devolve o blob truncado; falhar aqui com mensagem
     * clara é melhor do que propagar uma string vazia para o parser de XML.
     */
    public static function decodificar(string $base64): string
    {
        $comprimido = base64_decode($base64, true);

        if ($comprimido === false) {
            throw new NfseException('Conteúdo devolvido pela Sefin não é base64 válido.');
        }

        $xml = @gzdecode($comprimido);

        if ($xml === false) {
            throw new NfseException('Conteúdo devolvido pela Sefin não é um GZip válido.');
        }

        return $xml;
    }
}
