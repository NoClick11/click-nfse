<?php

namespace ClickNfse\Contracts;

/**
 * Quem recebe o serviço.
 *
 * O grupo <toma> é opcional no leiaute nacional, e o endereço só é exigido
 * quando a incidência do ISSQN ocorre no município do tomador. Por isso o
 * contrato pede apenas o mínimo que identifica a pessoa.
 *
 * Um documento inválido não derruba a emissão: a nota sai sem tomador
 * identificado (ver NfseElegibilidadeService para o caso em que isso é
 * inaceitável e a emissão deve ser segurada).
 */
interface Tomador
{
    /**
     * CPF ou CNPJ, com ou sem máscara. O tipo é inferido e os dígitos
     * verificadores conferidos pela lib.
     */
    public function nfseDocumento(): ?string;

    public function nfseNome(): ?string;

    public function nfseEmail(): ?string;
}
