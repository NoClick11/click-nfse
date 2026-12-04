<?php

namespace ClickNfse\Emitentes;

use ClickNfse\Contracts\Emitente;
use ClickNfse\Contracts\Faturavel;
use ClickNfse\Contracts\ResolvedorDeEmitente;
use ClickNfse\Exceptions\NfseException;

/**
 * Resolvedor padrão: todo faturável e toda nota pertencem ao emitente do config.
 */
class ResolvedorDeEmitenteDoConfig implements ResolvedorDeEmitente
{
    public function __construct(private EmitenteDoConfig $emitente) {}

    public function paraFaturavel(Faturavel $faturavel): Emitente
    {
        return $this->emitente;
    }

    public function porChave(string $chave): Emitente
    {
        if ($chave !== $this->emitente->nfseChaveEmitente()) {
            throw new NfseException(
                "Nenhum emitente registrado com a chave \"{$chave}\". "
                .'Registre um ResolvedorDeEmitente que conheça os emitentes do sistema.'
            );
        }

        return $this->emitente;
    }
}
