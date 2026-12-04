<?php

namespace ClickNfse\Contracts;

use ClickNfse\Exceptions\NfseException;

/**
 * Encontra o emitente de cada nota.
 *
 * O padrão (ResolvedorDeEmitenteDoConfig) devolve sempre o emitente do config.
 * Para vários emissores, registre a sua implementação no container:
 *
 *     $this->app->bind(ResolvedorDeEmitente::class, MeuResolvedor::class);
 */
interface ResolvedorDeEmitente
{
    /**
     * Emitente de um faturável que ainda não tem nota.
     *
     * @throws NfseException quando o faturável não tem emitente cadastrado
     */
    public function paraFaturavel(Faturavel $faturavel): Emitente;

    /**
     * Emitente pela chave gravada na nota.
     *
     * @throws NfseException quando a chave não corresponde a nenhum emitente
     */
    public function porChave(string $chave): Emitente;
}
