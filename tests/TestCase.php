<?php

namespace ClickNfse\Tests;

use ClickNfse\ClickNfseServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [ClickNfseServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // sqlite em memória, explicitado para que a configuração de banco da
        // máquina do desenvolvedor nunca vaze para o teste.
        $app['config']->set('database.default', 'testing');

        // Um emitente completo e coerente, para que os testes exercitem o
        // caminho feliz sem cada um ter de montar a configuração inteira.
        // Casos específicos sobrescrevem o que lhes interessa com config().
        $app['config']->set('nfse.ambiente', 2);
        $app['config']->set('nfse.timezone', 'America/Bahia');
        $app['config']->set('nfse.emissao.habilitada', true);
        $app['config']->set('nfse.emissao.ver_aplic', 'click-nfse-testes');
        $app['config']->set('nfse.emissao.serie', '00001');
        $app['config']->set('nfse.emissao.margem_dh_emi_segundos', 60);

        // O finNFSe (NT 009/2026) é enviado no ambiente 2, mas não existe nos
        // XSDs 1.01 empacotados. Desligado aqui, a suíte valida o leiaute 1.01;
        // o comportamento por ambiente tem testes próprios (FinNfseTest).
        $app['config']->set('nfse.dps.fin_nfse', false);

        // CNPJ e código IBGE fictícios: testes não devem depender de dado real
        // de nenhum contribuinte.
        $app['config']->set('nfse.emitente.cnpj', '11222333000181');
        $app['config']->set('nfse.emitente.cod_municipio', '2927408');
        $app['config']->set('nfse.emitente.razao_social', 'Empresa de Teste LTDA');
        $app['config']->set('nfse.emitente.inscricao_municipal', '123456');
        $app['config']->set('nfse.emitente.enviar_im_na_dps', false);
        $app['config']->set('nfse.emitente.email', 'fiscal@exemplo.test');
        $app['config']->set('nfse.emitente.fone', '7133334444');

        $app['config']->set('nfse.regime.op_simp_nac', 3);
        $app['config']->set('nfse.regime.reg_ap_trib_sn', 1);
        $app['config']->set('nfse.regime.reg_esp_trib', 0);
        $app['config']->set('nfse.regime.tp_ret_issqn', 1);
        $app['config']->set('nfse.regime.p_aliq', null);
        $app['config']->set('nfse.regime.p_tot_trib_sn', '6.00');
    }
}
