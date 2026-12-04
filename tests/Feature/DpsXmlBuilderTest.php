<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\Exceptions\NfseException;
use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\DpsXmlBuilder;
use ClickNfse\Tests\TestCase;
use ClickNfse\Tests\ValidaContraSchema;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;

class DpsXmlBuilderTest extends TestCase
{
    use ValidaContraSchema;

    private function nota(array $atributos = []): NotaFiscal
    {
        $nota = new NotaFiscal(array_merge([
            'ambiente' => 2,
            'serie' => '00001',
            'n_dps' => 7,
            'dps_id' => 'DPS'.'2927408'.'2'.'11222333000181'.'00001'.'000000000000007',
            'status' => NotaFiscal::STATUS_PENDENTE,
            'c_trib_nac' => '010301',
            'descricao_servico' => 'Consultoria em tecnologia da informacao',
            'valor_servico' => 25000,
            'competencia' => '2026-09-01',
            'tomador_documento' => '52998224725',
            'tomador_tipo_doc' => 'CPF',
            'tomador_nome' => 'Cliente de Teste',
            'tomador_email' => 'cliente@exemplo.test',
            'referencia_externa' => 'CHAR_ABC123',
        ], $atributos));

        $nota->created_at = Carbon::parse('2026-09-01 10:00:00', 'America/Bahia');

        return $nota;
    }

    private function xpath(string $xml): DOMXPath
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml);

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('n', DpsXmlBuilder::NAMESPACE_NFSE);

        return $xpath;
    }

    private function valor(string $xml, string $caminho): ?string
    {
        $no = $this->xpath($xml)->query($caminho)->item(0);

        return $no?->textContent;
    }

    #[Test]
    public function a_dps_gerada_valida_contra_o_schema_oficial(): void
    {
        $this->assertValidoContraSchema(
            (new DpsXmlBuilder)->construir($this->nota()),
            'DPS_v1.01.xsd'
        );
    }

    #[Test]
    public function a_dps_sem_tomador_tambem_valida(): void
    {
        // O grupo <toma> é opcional no leiaute: uma nota sem tomador
        // identificado ainda precisa ser um documento válido.
        $xml = (new DpsXmlBuilder)->construir($this->nota([
            'tomador_documento' => null,
            'tomador_nome' => null,
            'tomador_email' => null,
        ]));

        $this->assertValidoContraSchema($xml, 'DPS_v1.01.xsd');
        $this->assertNull($this->valor($xml, '//n:toma'));
    }

    #[Test]
    public function respeita_a_ordem_do_xs_sequence(): void
    {
        // Trocar dois campos de lugar invalida o documento inteiro: o schema
        // define xs:sequence, não xs:all.
        $xpath = $this->xpath((new DpsXmlBuilder)->construir($this->nota()));

        $nomes = [];

        foreach ($xpath->query('//n:infDPS/*') as $elemento) {
            $nomes[] = $elemento->nodeName;
        }

        $this->assertSame(
            ['tpAmb', 'dhEmi', 'verAplic', 'serie', 'nDPS', 'dCompet', 'tpEmit', 'cLocEmi', 'prest', 'toma', 'serv', 'valores'],
            $nomes
        );
    }

    #[Test]
    public function o_id_do_inf_dps_e_o_que_foi_gravado_na_nota(): void
    {
        // A assinatura referencia este Id; divergir do corpo é a rejeição E0004.
        $nota = $this->nota();

        $xml = (new DpsXmlBuilder)->construir($nota);

        $this->assertSame($nota->dps_id, $this->xpath($xml)->query('//n:infDPS')->item(0)->getAttribute('Id'));
    }

    #[Test]
    public function escapa_caracteres_especiais_da_descricao_e_do_nome(): void
    {
        // O motivo de montar com DOMDocument em vez de concatenar string: um
        // "&" na razão social do cliente quebraria o XML.
        $xml = (new DpsXmlBuilder)->construir($this->nota([
            'descricao_servico' => 'Consultoria & assessoria <estratégica>',
            'tomador_nome' => 'Açaí & Cia "Ltda"',
        ]));

        $this->assertStringContainsString('&amp;', $xml);
        $this->assertStringNotContainsString('& ', $xml);
        $this->assertSame('Consultoria & assessoria <estratégica>', $this->valor($xml, '//n:xDescServ'));
        $this->assertSame('Açaí & Cia "Ltda"', $this->valor($xml, '//n:toma/n:xNome'));
        $this->assertValidoContraSchema($xml, 'DPS_v1.01.xsd');
    }

    #[Test]
    public function o_valor_do_servico_sai_em_reais_com_duas_casas(): void
    {
        $xml = (new DpsXmlBuilder)->construir($this->nota(['valor_servico' => 123456]));

        $this->assertSame('1234.56', $this->valor($xml, '//n:vServ'));
    }

    #[Test]
    public function higieniza_a_referencia_externa_para_o_c_int_contrib(): void
    {
        // TSCodigoInternoContribuinte aceita apenas [a-zA-Z0-9], até 20 posições.
        $xml = (new DpsXmlBuilder)->construir($this->nota([
            'referencia_externa' => 'char_ABC-123/456 xxxxxxxxxxxxxxxxxxxx',
        ]));

        $referencia = $this->valor($xml, '//n:cIntContrib');

        $this->assertSame('charABC123456xxxxxxx', $referencia);
        $this->assertSame(20, strlen((string) $referencia));
        $this->assertValidoContraSchema($xml, 'DPS_v1.01.xsd');
    }

    #[Test]
    public function omite_o_c_int_contrib_quando_nao_ha_referencia(): void
    {
        // O elemento vazio seria recusado pelo pattern do tipo.
        $xml = (new DpsXmlBuilder)->construir($this->nota(['referencia_externa' => null]));

        $this->assertNull($this->valor($xml, '//n:cIntContrib'));
        $this->assertValidoContraSchema($xml, 'DPS_v1.01.xsd');
    }

    #[Test]
    public function usa_o_fallback_de_descricao_quando_a_nota_nao_tem_texto(): void
    {
        // xDescServ é obrigatório: sem fallback, uma nota antiga sem descrição
        // derrubaria a emissão no schema.
        $xml = (new DpsXmlBuilder)->construir($this->nota(['descricao_servico' => null]));

        $this->assertSame('Prestacao de servico', $this->valor($xml, '//n:xDescServ'));
    }

    #[Test]
    public function nao_envia_a_inscricao_municipal_por_padrao(): void
    {
        // Enviar a IM antes de o município registrar o contribuinte no CNC
        // rejeita toda emissão com E0120.
        $this->assertNull($this->valor((new DpsXmlBuilder)->construir($this->nota()), '//n:prest/n:IM'));
    }

    #[Test]
    public function envia_a_inscricao_municipal_quando_explicitamente_habilitado(): void
    {
        config()->set('nfse.emitente.enviar_im_na_dps', true);

        $xml = (new DpsXmlBuilder)->construir($this->nota());

        $this->assertSame('123456', $this->valor($xml, '//n:prest/n:IM'));
        $this->assertValidoContraSchema($xml, 'DPS_v1.01.xsd');
    }

    #[Test]
    public function optante_me_epp_declara_reg_ap_trib_sn(): void
    {
        // Obrigatório para opSimpNac = 3 (regra E0166).
        $xml = (new DpsXmlBuilder)->construir($this->nota());

        $this->assertSame('3', $this->valor($xml, '//n:regTrib/n:opSimpNac'));
        $this->assertSame('1', $this->valor($xml, '//n:regTrib/n:regApTribSN'));
    }

    #[Test]
    public function nao_optante_omite_reg_ap_trib_sn(): void
    {
        // O campo é proibido fora do ME/EPP.
        config()->set('nfse.regime.op_simp_nac', 1);
        config()->set('nfse.regime.p_tot_trib_sn', null);

        $xml = (new DpsXmlBuilder)->construir($this->nota());

        $this->assertNull($this->valor($xml, '//n:regTrib/n:regApTribSN'));
        $this->assertSame('0', $this->valor($xml, '//n:totTrib/n:indTotTrib'));
        $this->assertValidoContraSchema($xml, 'DPS_v1.01.xsd');
    }

    #[Test]
    public function nao_envia_aliquota_quando_nao_ha_retencao(): void
    {
        // Informar pAliq sem retenção é rejeitado com E0625.
        config()->set('nfse.regime.p_aliq', '2.50');

        $this->assertNull($this->valor((new DpsXmlBuilder)->construir($this->nota()), '//n:tribMun/n:pAliq'));
    }

    #[Test]
    public function envia_aliquota_quando_ha_retencao_pelo_tomador(): void
    {
        // Com retenção ela passa a ser obrigatória (E0621).
        config()->set('nfse.regime.tp_ret_issqn', 2);
        config()->set('nfse.regime.p_aliq', '2.50');

        $xml = (new DpsXmlBuilder)->construir($this->nota());

        $this->assertSame('2', $this->valor($xml, '//n:tribMun/n:tpRetISSQN'));
        $this->assertSame('2.50', $this->valor($xml, '//n:tribMun/n:pAliq'));
        $this->assertValidoContraSchema($xml, 'DPS_v1.01.xsd');
    }

    #[Test]
    public function a_aliquota_sai_sempre_com_duas_casas(): void
    {
        // Como no sistema de origem: number_format com duas casas, nunca o
        // valor cru do cadastro.
        config()->set('nfse.regime.tp_ret_issqn', 2);
        config()->set('nfse.regime.p_aliq', '2');

        $xml = (new DpsXmlBuilder)->construir($this->nota());

        $this->assertSame('2.00', $this->valor($xml, '//n:tribMun/n:pAliq'));
    }

    #[Test]
    public function envia_o_fin_nfse_logo_apos_o_tp_emit_na_producao_restrita(): void
    {
        // NT 009/2026: a produção restrita já exige o elemento.
        config()->set('nfse.dps.fin_nfse', null);

        $xpath = $this->xpath((new DpsXmlBuilder)->construir($this->nota(['ambiente' => 2])));

        $this->assertSame('0', $xpath->evaluate('string(//n:infDPS/n:finNFSe)'));
        $this->assertSame('finNFSe', $xpath->evaluate('local-name(//n:infDPS/n:tpEmit/following-sibling::*[1])'));
        $this->assertSame('cLocEmi', $xpath->evaluate('local-name(//n:infDPS/n:finNFSe/following-sibling::*[1])'));
    }

    #[Test]
    public function omite_o_fin_nfse_na_producao_ate_ser_forcado(): void
    {
        // A produção recusa o elemento (E1235) enquanto não migrar.
        config()->set('nfse.dps.fin_nfse', null);

        $producao = $this->xpath((new DpsXmlBuilder)->construir($this->nota(['ambiente' => 1])));
        $this->assertSame(0, (int) $producao->evaluate('count(//n:infDPS/n:finNFSe)'));

        config()->set('nfse.dps.fin_nfse', true);

        $forcado = $this->xpath((new DpsXmlBuilder)->construir($this->nota(['ambiente' => 1])));
        $this->assertSame('0', $forcado->evaluate('string(//n:infDPS/n:finNFSe)'));
    }

    #[Test]
    public function optante_do_simples_declara_p_tot_trib_sn_e_nao_ind_tot_trib(): void
    {
        // Para esse regime o indTotTrib é recusado com E0712.
        $xml = (new DpsXmlBuilder)->construir($this->nota());

        $this->assertSame('6.00', $this->valor($xml, '//n:totTrib/n:pTotTribSN'));
        $this->assertNull($this->valor($xml, '//n:totTrib/n:indTotTrib'));
    }

    #[Test]
    public function falha_cedo_quando_o_optante_do_simples_nao_configurou_a_aliquota(): void
    {
        config()->set('nfse.regime.p_tot_trib_sn', null);

        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('NFSE_P_TOT_TRIB_SN');

        (new DpsXmlBuilder)->construir($this->nota());
    }

    #[Test]
    public function recua_o_dh_emi_para_nunca_cair_no_mesmo_segundo_da_sefin(): void
    {
        // E0008 ocorre mesmo com relógios sincronizados quando a emissão e o
        // processamento caem no mesmo segundo.
        Carbon::setTestNow('2026-09-01 12:00:00');

        $nota = $this->nota();
        $nota->created_at = Carbon::now();

        $dhEmi = Carbon::parse($this->valor((new DpsXmlBuilder)->construir($nota), '//n:dhEmi'));

        $this->assertSame(60, (int) $dhEmi->diffInSeconds(Carbon::now()));

        Carbon::setTestNow();
    }

    #[Test]
    public function o_dh_emi_sai_no_fuso_configurado_com_offset_numerico(): void
    {
        // TSDateTimeUTC recusa o sufixo "Z": o offset precisa ser explícito.
        config()->set('nfse.timezone', 'America/Sao_Paulo');

        $dhEmi = (string) $this->valor((new DpsXmlBuilder)->construir($this->nota()), '//n:dhEmi');

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}-03:00$/', $dhEmi);
    }
}
