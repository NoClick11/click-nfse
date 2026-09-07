<?php

namespace ClickNfse\Tests\Fixtures;

use ClickNfse\Contracts\Tomador;

/**
 * Tomador mínimo: o contrato não exige model Eloquent, e o teste aproveita
 * isso para provar que um objeto simples basta.
 */
class TomadorDeTeste implements Tomador
{
    public function __construct(
        private ?string $documento = '52998224725',
        private ?string $nome = 'Cliente de Teste',
        private ?string $email = 'cliente@exemplo.test',
    ) {}

    public function nfseDocumento(): ?string
    {
        return $this->documento;
    }

    public function nfseNome(): ?string
    {
        return $this->nome;
    }

    public function nfseEmail(): ?string
    {
        return $this->email;
    }
}
