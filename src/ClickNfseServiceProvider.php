<?php

namespace NfseNacional;

use Illuminate\Support\ServiceProvider;
use NfseNacional\Console\Commands\AcompanharAnalisesCommand;
use NfseNacional\Console\Commands\ReconciliarNotasCommand;
use NfseNacional\Console\Commands\VerificarCertificadoCommand;
use NfseNacional\Gateways\NfseNacionalGateway;
use NfseNacional\Services\CertificadoService;

class NfseNacionalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nfse.php', 'nfse');

        // O certificado é lido do PKCS#12 uma única vez por processo: a leitura
        // envolve OpenSSL e I/O de disco, e o serviço já mantém o conteúdo em
        // memória depois da primeira chamada.
        $this->app->singleton(CertificadoService::class);

        $this->app->singleton(NfseNacionalGateway::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'nfse');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/nfse.php' => config_path('nfse.php'),
            ], 'nfse-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'nfse-migrations');

            // Publicar a view permite ao host ajustar o leiaute do DANFSe sem
            // manter um fork da lib.
            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/nfse'),
            ], 'nfse-views');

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
