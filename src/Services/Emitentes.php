<?php

namespace ClickNfse\Services;

use ClickNfse\Contracts\Emitente;
use ClickNfse\Contracts\Faturavel;
use ClickNfse\Contracts\ResolvedorDeEmitente;
use ClickNfse\Emitentes\EmitenteDoConfig;
use ClickNfse\Exceptions\NfseException;
use ClickNfse\Gateways\NfseNacionalGateway;
use ClickNfse\Models\NotaFiscal;
use Illuminate\Contracts\Container\Container;

/**
 * Ponto único para descobrir o emitente de uma nota e obter o contexto
 * (certificado, gateway e assinador) com que ela deve ser tratada.
 *
 * Os contextos ficam em memória durante o processo, indexados também pelo hash
 * do certificado: um emitente que troca o .pfx ganha contexto novo na chamada
 * seguinte, sem reiniciar o worker.
 */
class Emitentes
{
    /** @var array<string, ContextoEmitente> */
    private array $contextos = [];

    public function __construct(private Container $container) {}

    public function doFaturavel(Faturavel $faturavel): Emitente
    {
        return $this->resolvedor()->paraFaturavel($faturavel);
    }

    /**
     * Notas anteriores à coluna `emitente` pertencem ao emitente do config.
     */
    public function daNota(NotaFiscal $nota): Emitente
    {
        return $this->resolvedor()->porChave(
            filled($nota->emitente) ? (string) $nota->emitente : EmitenteDoConfig::CHAVE
        );
    }

    public function contextoDaNota(NotaFiscal $nota): ContextoEmitente
    {
        return $this->contexto($this->daNota($nota));
    }

    public function contexto(Emitente $emitente): ContextoEmitente
    {
        // O emitente do config continua nos singletons do container, o que
        // preserva o comportamento de quem já usava a lib com um só CNPJ.
        if ($emitente instanceof EmitenteDoConfig) {
            return new ContextoEmitente(
                $emitente,
                $this->container->make(CertificadoService::class),
                $this->container->make(NfseNacionalGateway::class),
                $this->container->make(XmlDSigSigner::class),
            );
        }

        $pkcs12 = $emitente->nfseCertificadoPkcs12();

        if (blank($pkcs12)) {
            throw new NfseException(
                "O emitente {$emitente->nfseChaveEmitente()} ainda não tem certificado digital cadastrado."
            );
        }

        $dados = $emitente->nfseDadosEmitente();
        $chave = implode('|', [
            $emitente->nfseChaveEmitente(),
            $emitente->nfseAmbiente(),
            (string) ($dados['cod_municipio'] ?? ''),
            sha1($pkcs12.'|'.$emitente->nfseCertificadoSenha()),
        ]);

        if (isset($this->contextos[$chave])) {
            return $this->contextos[$chave];
        }

        $certificado = CertificadoService::doConteudo($pkcs12, $emitente->nfseCertificadoSenha());

        return $this->contextos[$chave] = new ContextoEmitente(
            $emitente,
            $certificado,
            new NfseNacionalGateway(
                $certificado,
                $emitente->nfseAmbiente(),
                filled($dados['cod_municipio'] ?? null) ? (string) $dados['cod_municipio'] : null,
            ),
            new XmlDSigSigner($certificado),
        );
    }

    /**
     * Descarta os contextos em memória (e, com eles, os PEMs temporários).
     */
    public function esquecer(): void
    {
        $this->contextos = [];
    }

    private function resolvedor(): ResolvedorDeEmitente
    {
        return $this->container->make(ResolvedorDeEmitente::class);
    }
}
