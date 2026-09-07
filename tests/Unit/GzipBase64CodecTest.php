<?php

namespace ClickNfse\Tests\Unit;

use ClickNfse\Exceptions\NfseException;
use ClickNfse\Services\GzipBase64Codec;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class GzipBase64CodecTest extends TestCase
{
    #[Test]
    public function codifica_e_decodifica_preservando_o_xml(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><DPS><xNome>Açaí &amp; Cia</xNome></DPS>';

        $this->assertSame($xml, GzipBase64Codec::decodificar(GzipBase64Codec::codificar($xml)));
    }

    #[Test]
    public function produz_base64_de_um_gzip(): void
    {
        $codificado = GzipBase64Codec::codificar('<DPS/>');

        $bruto = base64_decode($codificado, true);

        $this->assertNotFalse($bruto);
        // Assinatura do formato GZip (RFC 1952): 0x1f 0x8b.
        $this->assertSame("\x1f\x8b", substr((string) $bruto, 0, 2));
    }

    #[Test]
    public function recusa_conteudo_que_nao_e_base64(): void
    {
        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('base64');

        GzipBase64Codec::decodificar('não é base64 ###');
    }

    #[Test]
    public function recusa_base64_que_nao_e_gzip(): void
    {
        // O caso real: a Sefin devolve o blob truncado. Falhar aqui, com
        // mensagem clara, é melhor que propagar string vazia ao parser.
        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('GZip');

        GzipBase64Codec::decodificar(base64_encode('conteudo simples'));
    }
}
