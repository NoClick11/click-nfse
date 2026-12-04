<?php

namespace ClickNfse\Services;

use Carbon\CarbonImmutable;
use ClickNfse\Exceptions\NfseException;
use OpenSSLAsymmetricKey;

/**
 * Carrega o certificado A1 (PKCS#12) usado tanto na autenticação mútua TLS
 * quanto na assinatura XMLDSIG dos documentos fiscais.
 *
 * Aceita o certificado de duas formas: pelo caminho do arquivo (o emitente do
 * config) ou pelo conteúdo binário (emitentes cujo certificado mora no banco ou
 * num storage cifrado do host). No segundo caso nada é gravado ao lado de um
 * .pfx: os PEMs do mTLS vão para um diretório temporário privado desta
 * instância, apagado quando ela é destruída.
 */
class CertificadoService
{
    /** @var array{cert: string, pkey: string, extracerts?: array<int, string>}|null */
    private ?array $conteudo = null;

    /** Diretório temporário dos PEMs no modo por conteúdo; null até ser criado. */
    private ?string $diretorioTemporario = null;

    public function __construct(
        private ?string $caminhoPfx = null,
        private ?string $senha = null,
        private ?string $conteudoPkcs12 = null,
    ) {
        if ($this->conteudoPkcs12 !== null) {
            $this->caminhoPfx = null;
            $this->senha ??= '';

            return;
        }

        $this->caminhoPfx = $this->resolverCaminho(
            $this->caminhoPfx ?? config('nfse.certificado.path')
        );
        $this->senha ??= config('nfse.certificado.senha');
    }

    /**
     * Certificado a partir do conteúdo binário do .pfx/.p12.
     */
    public static function doConteudo(string $conteudoPkcs12, ?string $senha): self
    {
        return new self(null, $senha ?? '', $conteudoPkcs12);
    }

    /**
     * Os PEMs derivados contêm a chave privada em texto: somem com a instância.
     */
    public function __destruct()
    {
        if ($this->diretorioTemporario === null || ! is_dir($this->diretorioTemporario)) {
            return;
        }

        foreach (glob($this->diretorioTemporario.DIRECTORY_SEPARATOR.'*') ?: [] as $arquivo) {
            @unlink($arquivo);
        }

        @rmdir($this->diretorioTemporario);
    }

    /**
     * Aceita caminho absoluto ou relativo à raiz do projeto.
     *
     * Um caminho relativo no .env seria interpretado a partir do diretório de
     * trabalho, que difere entre o artisan, uma requisição web e um worker de
     * fila — ancorar em base_path() elimina essa variação.
     */
    private function resolverCaminho(?string $caminho): ?string
    {
        if (blank($caminho)) {
            return null;
        }

        $ehAbsoluto = str_starts_with($caminho, DIRECTORY_SEPARATOR)
            || str_starts_with($caminho, '/')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $caminho) === 1;

        return $ehAbsoluto ? $caminho : base_path($caminho);
    }

    /**
     * Certificado em PEM, incluindo os delimitadores BEGIN/END.
     */
    public function certificadoPem(): string
    {
        return $this->ler()['cert'];
    }

    /**
     * Corpo do certificado em base64, sem delimitadores nem quebras de linha —
     * é o formato exigido pelo elemento <X509Certificate> do XMLDSIG.
     */
    public function certificadoBase64(): string
    {
        $limpo = preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s/', '', $this->certificadoPem());

        return $limpo ?? '';
    }

    /**
     * Chave privada em PEM, como devolvida pelo PKCS#12 (sem cifra adicional).
     * É o formato aceito pelo XMLSecurityKey::loadKey() na assinatura.
     */
    public function chavePrivadaPem(): string
    {
        return $this->ler()['pkey'];
    }

    public function chavePrivada(): OpenSSLAsymmetricKey
    {
        $chave = openssl_pkey_get_private($this->ler()['pkey']);

        if ($chave === false) {
            throw new NfseException('Não foi possível carregar a chave privada do certificado.');
        }

        return $chave;
    }

    /**
     * CNPJ ou CPF do titular, extraído da extensão OtherName da ICP-Brasil
     * (OID 2.16.76.1.3.3). Serve para conferir se o certificado instalado
     * corresponde ao emitente configurado.
     */
    public function documentoTitular(): ?string
    {
        $dados = openssl_x509_parse($this->certificadoPem());

        if ($dados === false) {
            return null;
        }

        // O OtherName carrega o CNPJ dentro de uma sequência binária; buscar a
        // primeira ocorrência de 14 dígitos consecutivos é suficiente e evita
        // depender de parsing ASN.1 completo.
        $extensoes = (string) ($dados['extensions']['subjectAltName'] ?? '');

        if (preg_match('/\d{14}/', $extensoes, $m) === 1) {
            return $m[0];
        }

        // Certificados e-CNPJ também repetem o documento no Common Name,
        // no formato "RAZAO SOCIAL LTDA:12345678000195".
        $commonName = (string) ($dados['subject']['CN'] ?? '');

        if (preg_match('/\d{14}/', $commonName, $m) === 1) {
            return $m[0];
        }

        return null;
    }

    public function validoAte(): CarbonImmutable
    {
        $dados = openssl_x509_parse($this->certificadoPem());

        if ($dados === false || ! isset($dados['validTo_time_t'])) {
            throw new NfseException('Não foi possível ler a validade do certificado.');
        }

        return CarbonImmutable::createFromTimestamp($dados['validTo_time_t']);
    }

    public function estaValido(): bool
    {
        return $this->validoAte()->isFuture();
    }

    /**
     * Dias restantes até o vencimento. Negativo quando já expirou.
     */
    public function diasParaExpirar(): int
    {
        return (int) CarbonImmutable::now()->startOfDay()->diffInDays($this->validoAte()->startOfDay(), false);
    }

    /**
     * Caminhos dos arquivos PEM usados pelo Guzzle na autenticação mútua.
     *
     * O Guzzle não lê PKCS#12 diretamente, então o par é materializado em
     * disco na primeira chamada, com permissão 0600 dentro de um diretório
     * 0700 — mesma postura usada para chaves TLS de servidor.
     *
     * A chave é gravada como o PKCS#12 a devolveu, sem recifrar: o
     * openssl_pkey_export() depende de um openssl.cnf presente, o que não é
     * garantido em toda instalação PHP, e o .pfx original (com a senha no
     * ambiente) já fica no mesmo diretório — recifrar não reduziria a
     * superfície de exposição.
     *
     * @return array{0: string, 1: string} [caminhoCertPem, caminhoChavePem]
     */
    public function caminhosMtls(): array
    {
        $hash = $this->hashDoCertificado();
        $diretorio = $this->diretorioRuntime();

        $certPem = $diretorio.DIRECTORY_SEPARATOR.$hash.'.crt.pem';
        $chavePem = $diretorio.DIRECTORY_SEPARATOR.$hash.'.key.pem';

        if (! is_file($certPem)) {
            $this->gravarAtomicamente($certPem, $this->certificadoPem());
        }

        if (! is_file($chavePem)) {
            $this->gravarAtomicamente($chavePem, $this->ler()['pkey']);
        }

        return [$certPem, $chavePem];
    }

    /**
     * @return array{cert: string, pkey: string, extracerts?: array<int, string>}
     */
    private function ler(): array
    {
        if ($this->conteudo !== null) {
            return $this->conteudo;
        }

        $binario = $this->binario();

        $certificados = [];

        if (! openssl_pkcs12_read($binario, $certificados, (string) $this->senha)) {
            throw new NfseException(
                'Não foi possível abrir o certificado (senha incorreta ou formato PKCS#12 '
                .'não suportado pelo OpenSSL desta instalação): '.openssl_error_string()
            );
        }

        /** @var array{cert: string, pkey: string, extracerts?: array<int, string>} $certificados */
        return $this->conteudo = $certificados;
    }

    /**
     * Bytes do PKCS#12, do conteúdo informado ou do arquivo configurado.
     */
    private function binario(): string
    {
        if ($this->conteudoPkcs12 !== null) {
            if ($this->conteudoPkcs12 === '') {
                throw new NfseException('Certificado digital vazio.');
            }

            return $this->conteudoPkcs12;
        }

        if (blank($this->caminhoPfx) || ! is_file($this->caminhoPfx)) {
            throw new NfseException(
                'Certificado digital não encontrado. Verifique NFSE_CERT_PATH.'
            );
        }

        $binario = file_get_contents($this->caminhoPfx);

        if ($binario === false) {
            throw new NfseException('Não foi possível ler o arquivo do certificado digital.');
        }

        return $binario;
    }

    /**
     * O hash do arquivo compõe o nome dos PEMs derivados, de modo que a troca
     * do certificado gere automaticamente novos arquivos, sem limpeza manual.
     */
    private function hashDoCertificado(): string
    {
        if ($this->conteudoPkcs12 !== null) {
            return sha1($this->conteudoPkcs12);
        }

        $hash = @sha1_file((string) $this->caminhoPfx);

        if ($hash === false) {
            throw new NfseException('Não foi possível calcular o hash do certificado digital.');
        }

        return $hash;
    }

    private function diretorioRuntime(): string
    {
        if ($this->conteudoPkcs12 !== null) {
            return $this->diretorioTemporario ??= $this->criarDiretorioTemporario();
        }

        $diretorio = dirname((string) $this->caminhoPfx).DIRECTORY_SEPARATOR.'.runtime';

        if (! is_dir($diretorio) && ! @mkdir($diretorio, 0700, true) && ! is_dir($diretorio)) {
            throw new NfseException("Não foi possível criar o diretório {$diretorio}.");
        }

        return $diretorio;
    }

    /**
     * Diretório 0700 exclusivo desta instância, para que o par PEM de um
     * emitente nunca fique ao alcance do processamento de outro.
     */
    private function criarDiretorioTemporario(): string
    {
        $diretorio = sys_get_temp_dir().DIRECTORY_SEPARATOR.'click-nfse-'.bin2hex(random_bytes(8));

        if (! @mkdir($diretorio, 0700, true) && ! is_dir($diretorio)) {
            throw new NfseException("Não foi possível criar o diretório {$diretorio}.");
        }

        return $diretorio;
    }

    /**
     * Grava em arquivo temporário e renomeia, para que workers concorrentes
     * nunca leiam um PEM parcialmente escrito.
     */
    private function gravarAtomicamente(string $destino, string $conteudo): void
    {
        $temporario = $destino.'.'.bin2hex(random_bytes(6)).'.tmp';

        if (file_put_contents($temporario, $conteudo) === false) {
            throw new NfseException("Não foi possível gravar {$destino}.");
        }

        @chmod($temporario, 0600);

        if (! @rename($temporario, $destino)) {
            @unlink($temporario);

            // Outro worker pode ter vencido a corrida; se o arquivo já existe, tudo certo.
            if (! is_file($destino)) {
                throw new NfseException("Não foi possível finalizar a gravação de {$destino}.");
            }
        }
    }
}
