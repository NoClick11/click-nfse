<?php

namespace ClickNfse\Tests\Fixtures;

/**
 * Gera um par autoassinado em PKCS#12 na hora do teste.
 *
 * Nenhum material de certificado é versionado: um A1 real não pode entrar no
 * repositório, e um certificado de teste com validade fixa expiraria e
 * quebraria a suíte meses depois. O que se exercita aqui é a mecânica da
 * assinatura XMLDSIG, que não depende da cadeia ICP-Brasil.
 */
final class CertificadoDeTeste
{
    public const SENHA = 'senha-de-teste';

    /**
     * @return string caminho do .pfx gerado
     */
    public static function gerar(string $diretorio, int $diasDeValidade = 365): string
    {
        $chave = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($chave === false) {
            self::indisponivel();
        }

        // O CN imita o formato do e-CNPJ ("RAZÃO SOCIAL:CNPJ"), que é de onde
        // CertificadoService extrai o documento do titular.
        $csr = @openssl_csr_new([
            'countryName' => 'BR',
            'organizationName' => 'Empresa de Teste LTDA',
            'commonName' => 'EMPRESA DE TESTE LTDA:11222333000181',
        ], $chave, ['digest_alg' => 'sha256']);

        if ($csr === false) {
            self::indisponivel();
        }

        $certificado = @openssl_csr_sign($csr, null, $chave, $diasDeValidade, ['digest_alg' => 'sha256']);

        if ($certificado === false) {
            self::indisponivel();
        }

        $pkcs12 = '';

        if (! @openssl_pkcs12_export($certificado, $pkcs12, $chave, self::SENHA)) {
            self::indisponivel();
        }

        $caminho = $diretorio.DIRECTORY_SEPARATOR.'teste-'.bin2hex(random_bytes(4)).'.pfx';

        file_put_contents($caminho, $pkcs12);

        return $caminho;
    }

    /**
     * Instalações sem openssl.cnf não conseguem assinar um CSR. Sinalizar isso
     * como indisponibilidade evita um vermelho enganoso na suíte.
     */
    private static function indisponivel(): never
    {
        throw new CertificadoIndisponivel(
            'Não foi possível gerar certificado de teste nesta instalação do OpenSSL: '
            .(openssl_error_string() ?: 'sem detalhes')
        );
    }
}
