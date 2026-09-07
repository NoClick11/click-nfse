<?php

namespace ClickNfse\Tests;

/**
 * Aplica as migrations do pacote — e a do faturável fictício — ao sqlite em
 * memória.
 *
 * Fica separado do TestCase de propósito: a maior parte da suíte é sobre
 * montagem de XML e não toca o banco, e migrar a cada teste dessa parte só
 * tornaria a execução mais lenta e mais frágil.
 */
trait UsaBancoDeTeste
{
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/migrations');
    }
}
