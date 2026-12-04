<?php

namespace ClickNfse\Services;

use ClickNfse\Contracts\Emitente;
use ClickNfse\Gateways\NfseNacionalGateway;

/**
 * Tudo o que fala com a Sefin em nome de um emitente: o certificado dele, o
 * cliente HTTP autenticado com esse certificado e o assinador XMLDSIG.
 *
 * Manter os três juntos é o que impede uma DPS de sair assinada por um CNPJ e
 * transmitida com o certificado de outro.
 */
final class ContextoEmitente
{
    public function __construct(
        public readonly Emitente $emitente,
        public readonly CertificadoService $certificado,
        public readonly NfseNacionalGateway $gateway,
        public readonly XmlDSigSigner $assinador,
    ) {}
}
