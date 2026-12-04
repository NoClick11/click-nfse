<?php

namespace ClickNfse\Tests\Fixtures;

use ClickNfse\Contracts\Emitente;
use ClickNfse\Contracts\Faturavel;
use ClickNfse\Contracts\ResolvedorDeEmitente;
use ClickNfse\Exceptions\NfseException;
use Illuminate\Database\Eloquent\Model;

/**
 * Resolvedor de um host com vários emitentes: cada faturável aponta para a
 * chave do seu emitente.
 */
class ResolvedorDeTeste implements ResolvedorDeEmitente
{
    /** @var array<string, Emitente> */
    private array $emitentes = [];

    /** @var array<int, string> id do faturável => chave do emitente */
    private array $donos = [];

    public function registrar(Emitente $emitente): void
    {
        $this->emitentes[$emitente->nfseChaveEmitente()] = $emitente;
    }

    public function atribuir(Model&Faturavel $faturavel, Emitente $emitente): void
    {
        $this->donos[(int) $faturavel->getKey()] = $emitente->nfseChaveEmitente();
    }

    public function paraFaturavel(Faturavel $faturavel): Emitente
    {
        $chave = $faturavel instanceof Model ? ($this->donos[(int) $faturavel->getKey()] ?? null) : null;

        return $chave !== null ? $this->porChave($chave) : throw new NfseException('Faturável sem emitente cadastrado.');
    }

    public function porChave(string $chave): Emitente
    {
        return $this->emitentes[$chave] ?? throw new NfseException("Emitente {$chave} desconhecido.");
    }
}
