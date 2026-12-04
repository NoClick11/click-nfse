<?php

namespace ClickNfse\Services;

use ClickNfse\Exceptions\NfseException;

/**
 * Confere um certificado A1 antes de ele ser aceito para um emitente.
 *
 * Mesmas verificações da instalação de certificado do sistema em produção de
 * onde a lib saiu: senha, validade, uso "Autenticação Cliente" (sem ele a Sefin
 * recusa o handshake TLS) e se o titular é o próprio emitente. O host chama
 * antes de gravar, para que um arquivo errado nunca substitua o certificado
 * em uso.
 */
class ValidadorDeCertificado
{
    /**
     * @param  string  $conteudoPkcs12  bytes do arquivo .pfx/.p12
     * @param  string|null  $cnpjEsperado  CNPJ do emitente; null dispensa a conferência
     * @return array{valido_ate: string, dias_para_expirar: int, titular: ?string}
     *
     * @throws NfseException quando o certificado não pode ser usado
     */
    public function validar(string $conteudoPkcs12, string $senha, ?string $cnpjEsperado = null): array
    {
        $candidato = CertificadoService::doConteudo($conteudoPkcs12, $senha);

        // Lança NfseException quando a senha está errada ou o arquivo não é PKCS#12.
        $pem = $candidato->certificadoPem();

        if (! $candidato->estaValido()) {
            throw new NfseException('Este certificado já está vencido ('.$candidato->validoAte()->format('d/m/Y').').');
        }

        $dados = openssl_x509_parse($pem);
        $eku = (string) ($dados['extensions']['extendedKeyUsage'] ?? '');

        if ($eku !== '' && ! preg_match('/TLS Web Client Authentication|clientAuth|1\.3\.6\.1\.5\.5\.7\.3\.2/', $eku)) {
            throw new NfseException('Este certificado não tem o uso "Autenticação Cliente", exigido pela Sefin para emitir notas.');
        }

        $titular = $candidato->documentoTitular();
        $cnpj = preg_replace('/\D/', '', (string) $cnpjEsperado) ?? '';

        if ($cnpj !== '' && $titular !== null && $titular !== $cnpj) {
            throw new NfseException("O certificado pertence ao documento {$titular}, diferente do CNPJ do emitente ({$cnpj}).");
        }

        return [
            'valido_ate' => $candidato->validoAte()->toDateString(),
            'dias_para_expirar' => $candidato->diasParaExpirar(),
            'titular' => $titular,
        ];
    }
}
