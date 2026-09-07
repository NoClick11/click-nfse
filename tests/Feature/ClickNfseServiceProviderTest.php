<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\ClickNfseServiceProvider;
use ClickNfse\Gateways\NfseNacionalGateway;
use ClickNfse\Services\CertificadoService;
use ClickNfse\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\Test;

class ClickNfseServiceProviderTest extends TestCase
{
    #[Test]
    public function publica_a_configuracao_e_as_migrations(): void
    {
        // Sem as duas tags o pacote é ininstalável: o README instrui a rodar
        // exatamente estes dois vendor:publish.
        $grupos = ServiceProvider::$publishGroups;

        $this->assertArrayHasKey('nfse-config', $grupos);
        $this->assertArrayHasKey('nfse-migrations', $grupos);
        $this->assertContains(config_path('nfse.php'), $grupos['nfse-config']);
    }

    #[Test]
    public function o_certificado_e_o_gateway_sao_singletons(): void
    {
        // A leitura do PKCS#12 envolve OpenSSL e I/O; repeti-la a cada
        // resolução seria desperdício num worker que emite em lote.
        $this->assertSame($this->app->make(CertificadoService::class), $this->app->make(CertificadoService::class));
        $this->assertSame($this->app->make(NfseNacionalGateway::class), $this->app->make(NfseNacionalGateway::class));
    }

    #[Test]
    public function registra_os_tres_comandos(): void
    {
        $comandos = array_keys(Artisan::all());

        $this->assertContains('nfse:verificar-certificado', $comandos);
        $this->assertContains('nfse:reconciliar', $comandos);
        $this->assertContains('nfse:acompanhar-analises', $comandos);
    }

    #[Test]
    public function funde_a_configuracao_do_pacote(): void
    {
        // O host publica o config, mas nunca é obrigado a: as chaves precisam
        // existir mesmo sem publicação.
        $this->assertIsArray(config('nfse.urls'));
        $this->assertIsArray(config('nfse.regime'));
        $this->assertNotNull(config('nfse.emissao.margem_dh_emi_segundos'));
    }

    #[Test]
    public function expoe_o_caminho_dos_esquemas_oficiais(): void
    {
        foreach (['1.00', '1.01'] as $versao) {
            $this->assertDirectoryExists(ClickNfseServiceProvider::caminhoSchemas($versao));
        }

        $this->assertFileExists(ClickNfseServiceProvider::caminhoSchemas().'/DPS_v1.01.xsd');
        $this->assertFileExists(ClickNfseServiceProvider::caminhoSchemas().'/pedRegEvento_v1.01.xsd');
    }
}
