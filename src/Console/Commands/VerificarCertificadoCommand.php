<?php

namespace NfseNacional\Console\Commands;

use NfseNacional\Exceptions\NfseException;
use NfseNacional\Services\CertificadoService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('nfse:verificar-certificado {--json : Devolve o resultado em JSON}')]
#[Description('Verifica se o certificado A1 da NFS-e está legível, válido e compatível com o emitente configurado')]
class VerificarCertificadoCommand extends Command
{
    public function handle(CertificadoService $certificado): int
    {
        try {
            $documento = $certificado->documentoTitular();
            $cnpjConfigurado = preg_replace('/\D/', '', (string) config('nfse.emitente.cnpj')) ?? '';
            $dias = $certificado->diasParaExpirar();
            $alerta = (int) config('nfse.certificado.alerta_expiracao_dias');

            $dados = [
                'valido' => $certificado->estaValido(),
                'valido_ate' => $certificado->validoAte()->toDateString(),
                'dias_para_expirar' => $dias,
                'documento_titular' => $documento,
                'cnpj_configurado' => $cnpjConfigurado !== '' ? $cnpjConfigurado : null,
                'documentos_conferem' => $cnpjConfigurado !== '' && $documento !== null
                    ? $documento === $cnpjConfigurado
                    : null,
                'autenticacao_cliente' => $this->permiteAutenticacaoCliente($certificado),
            ];

            if ($this->option('json')) {
                $this->line((string) json_encode($dados, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return $dados['valido'] ? self::SUCCESS : self::FAILURE;
            }

            $this->components->info('Certificado digital da NFS-e');
            $this->components->twoColumnDetail('Titular (documento)', $documento ?? '<comment>não identificado</comment>');
            $this->components->twoColumnDetail('Válido até', $dados['valido_ate']);
            $this->components->twoColumnDetail('Dias para expirar', (string) $dias);

            $this->components->twoColumnDetail(
                'Autenticação Cliente',
                match ($dados['autenticacao_cliente']) {
                    true => '<info>presente</info>',
                    false => '<error>AUSENTE — a Sefin recusará a conexão</error>',
                    default => '<comment>não declarada (pode funcionar)</comment>',
                }
            );

            if ($dados['documentos_conferem'] === false) {
                $this->components->error(
                    "O documento do certificado ({$documento}) difere do CNPJ configurado ({$cnpjConfigurado})."
                );
            } elseif ($dados['documentos_conferem'] === true) {
                $this->components->twoColumnDetail('CNPJ do emitente', '<info>confere</info>');
            } else {
                $this->components->warn('CNPJ do emitente não configurado — não foi possível conferir.');
            }

            if (! $dados['valido']) {
                $this->components->error('Certificado expirado. A emissão está inoperante.');

                return self::FAILURE;
            }

            if ($dias <= $alerta) {
                $this->components->warn("Faltam {$dias} dias para o vencimento. Providencie a renovação.");
            }

            $this->components->info('Certificado legível e válido.');

            return self::SUCCESS;
        } catch (NfseException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->components->error('Falha inesperada ao ler o certificado: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * A Sefin exige que o KeyUsage/EKU declare "Autenticação Cliente"; sem isso
     * a conexão TLS é recusada antes de qualquer validação de negócio.
     *
     * Devolve null quando o certificado não declara a extensão — nesse caso o
     * uso não está restrito e a conexão tende a funcionar.
     */
    private function permiteAutenticacaoCliente(CertificadoService $certificado): ?bool
    {
        $dados = openssl_x509_parse($certificado->certificadoPem());

        if ($dados === false) {
            return null;
        }

        $eku = (string) ($dados['extensions']['extendedKeyUsage'] ?? '');

        if ($eku === '') {
            return null;
        }

        return str_contains($eku, 'TLS Web Client Authentication')
            || str_contains($eku, 'clientAuth')
            || str_contains($eku, '1.3.6.1.5.5.7.3.2');
    }
}
