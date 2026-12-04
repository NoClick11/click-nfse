<?php

namespace ClickNfse;

use ClickNfse\Console\Commands\AcompanharAnalisesCommand;
use ClickNfse\Console\Commands\ReconciliarNotasCommand;
use ClickNfse\Console\Commands\VerificarCertificadoCommand;
use ClickNfse\Contracts\ResolvedorDeEmitente;
use ClickNfse\Emitentes\ResolvedorDeEmitenteDoConfig;
use ClickNfse\Gateways\NfseNacionalGateway;
use ClickNfse\Services\CertificadoService;
use ClickNfse\Services\Emitentes;
use Illuminate\Support\ServiceProvider;

class ClickNfseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nfse.php', 'nfse');

        // O certificado é lido do PKCS#12 uma única vez por processo: a leitura
        // envolve OpenSSL e I/O de disco, e o serviço já mantém o conteúdo em
        // memória depois da primeira chamada.
        $this->app->singleton(CertificadoService::class);

        $this->app->singleton(NfseNacionalGateway::class);

        // Um só emitente, o do config, até o host registrar o próprio
        // resolvedor (vários CNPJs emissores).
        $this->app->bind(ResolvedorDeEmitente::class, ResolvedorDeEmitenteDoConfig::class);

        $this->app->singleton(Emitentes::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/nfse.php' => config_path('nfse.php'),
            ], 'nfse-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'nfse-migrations');

            $this->commands([
                AcompanharAnalisesCommand::class,
                ReconciliarNotasCommand::class,
                VerificarCertificadoCommand::class,
            ]);
        }
    }

    /**
     * Caminho do pacote oficial de esquemas XSD, usado na validação local dos
     * documentos antes do envio.
     */
    public static function caminhoSchemas(string $versao = '1.01'): string
    {
        return __DIR__.'/../resources/schemas/nfse/'.$versao;
    }
}
