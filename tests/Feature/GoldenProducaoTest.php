<?php

namespace ClickNfse\Tests\Feature;

use Carbon\Carbon;
use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\CertificadoService;
use ClickNfse\Services\DanfseService;
use ClickNfse\Services\DpsIdGenerator;
use ClickNfse\Services\DpsXmlBuilder;
use ClickNfse\Services\XmlDSigSigner;
use ClickNfse\Tests\Fixtures\CertificadoDeTeste;
use ClickNfse\Tests\Fixtures\CertificadoIndisponivel;
use ClickNfse\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Compara a lib com documentos autorizados em produção pelo sistema de onde ela
 * foi extraída (anonimizados; ver tests/Fixtures/golden/README.md).
 *
 * É a garantia de que o que a lib envia à Sefin é o mesmo que já foi aceito:
 * qualquer diferença de ordem, formato ou elemento aparece aqui, caractere por
 * caractere, sem gastar um número de DPS.
 */
class GoldenProducaoTest extends TestCase
{
    private const ID_DPS = 'DPS292740821122233300018100001000000000000231';

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio no dhProc da nota real: com a margem de 60 s, o dhEmi
        // calculado é o mesmo que saiu em produção.
        Carbon::setTestNow(Carbon::parse('2026-12-02T05:19:15-03:00'));

        // O emitente como estava configurado em produção: sem razão social,
        // telefone nem e-mail na DPS (a Sefin completa pelo cadastro), Simples
        // Nacional ME/EPP apurando pelo SN, sem retenção.
        config()->set('nfse.ambiente', 1);
        config()->set('nfse.dps.fin_nfse', null);
        config()->set('nfse.emissao.ver_aplic', 'JusCalculos-1.0');
        config()->set('nfse.emitente.cnpj', '11222333000181');
        config()->set('nfse.emitente.cod_municipio', '2927408');
        config()->set('nfse.emitente.razao_social', null);
        config()->set('nfse.emitente.fone', null);
        config()->set('nfse.emitente.email', null);
        config()->set('nfse.emitente.enviar_im_na_dps', false);
        config()->set('nfse.regime.op_simp_nac', 3);
        config()->set('nfse.regime.reg_ap_trib_sn', 1);
        config()->set('nfse.regime.reg_esp_trib', 0);
        config()->set('nfse.regime.tp_ret_issqn', 1);
        config()->set('nfse.regime.p_aliq', null);
        config()->set('nfse.regime.p_tot_trib_sn', '15.95');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function golden(string $arquivo): string
    {
        return (string) file_get_contents(__DIR__.'/../Fixtures/golden/'.$arquivo);
    }

    private function nota(): NotaFiscal
    {
        $nota = new NotaFiscal([
            'ambiente' => 1,
            'serie' => '00001',
            'n_dps' => 231,
            'dps_id' => self::ID_DPS,
            'status' => NotaFiscal::STATUS_PENDENTE,
            'c_trib_nac' => '010501',
            'descricao_servico' => 'Assinatura de plataforma web de calculos juridicos',
            'referencia_externa' => 'PAYM0000000000000001',
            'valor_servico' => 9999,
            'competencia' => '2026-12-02',
            'tomador_documento' => '52998224725',
            'tomador_tipo_doc' => 'CPF',
            'tomador_nome' => 'TOMADOR DE TESTE',
            'tomador_email' => 'tomador@exemplo.test',
        ]);

        // Em UTC, como o Eloquent grava e lê created_at no fuso da aplicação.
        $nota->created_at = Carbon::parse('2026-12-02T05:19:15-03:00')->utc();

        return $nota;
    }

    #[Test]
    public function o_id_da_dps_segue_o_formato_autorizado(): void
    {
        $this->assertSame(
            self::ID_DPS,
            DpsIdGenerator::paraDps('2927408', DpsIdGenerator::TIPO_INSCRICAO_CNPJ, '11222333000181', '00001', 231)
        );
    }

    #[Test]
    public function a_dps_e_identica_a_autorizada_em_producao(): void
    {
        $this->assertSame(
            $this->golden('dps-producao.xml'),
            (new DpsXmlBuilder)->construir($this->nota())
        );
    }

    #[Test]
    public function a_assinatura_tem_o_mesmo_formato_da_autorizada_em_producao(): void
    {
        $diretorio = sys_get_temp_dir().DIRECTORY_SEPARATOR.'click-nfse-'.bin2hex(random_bytes(6));
        mkdir($diretorio, 0700, true);

        try {
            $pfx = CertificadoDeTeste::gerar($diretorio);
        } catch (CertificadoIndisponivel $e) {
            $this->markTestSkipped($e->getMessage());
        }

        try {
            $assinado = (new XmlDSigSigner(new CertificadoService($pfx, CertificadoDeTeste::SENHA)))
                ->assinar((new DpsXmlBuilder)->construir($this->nota()), 'DPS', 'infDPS');
        } finally {
            foreach ((array) glob($diretorio.'/{,.runtime/}*', GLOB_BRACE) as $arquivo) {
                @unlink((string) $arquivo);
            }

            @rmdir($diretorio.'/.runtime');
            @rmdir($diretorio);
        }

        // Só os valores criptográficos mudam de um certificado para outro.
        $esqueleto = preg_replace(
            [
                '/<DigestValue>[^<]*<\/DigestValue>/',
                '/<SignatureValue>[^<]*<\/SignatureValue>/',
                '/<X509Certificate>[^<]*<\/X509Certificate>/',
            ],
            [
                '<DigestValue>{DIGEST}</DigestValue>',
                '<SignatureValue>{ASSINATURA}</SignatureValue>',
                '<X509Certificate>{CERTIFICADO}</X509Certificate>',
            ],
            $assinado
        );

        $this->assertSame($this->golden('dps-producao-assinada.xml'), $esqueleto);
    }

    #[Test]
    public function le_a_nfse_autorizada_em_producao(): void
    {
        $nota = $this->nota();
        $nota->forceFill([
            'status' => NotaFiscal::STATUS_AUTORIZADA,
            'chave_acesso' => '29274082211222333000181000000000006426126755728638',
            'nfse_xml' => $this->golden('nfse-producao.xml'),
        ]);
        $nota->id = 1;

        $dados = (new DanfseService)->dadosParaView($nota);

        $this->assertSame('64', $dados['numero']);
        $this->assertSame('02/12/2026', $dados['competencia']);
        $this->assertSame('02/12/2026 05:19:15', $dados['dataEmissao']);
        $this->assertSame('02/12/2026 05:18:15', $dados['dataEmissaoDps']);
        $this->assertSame('Salvador', $dados['municipioEmissor']);
        $this->assertSame('EMPRESA DE TESTE LTDA', $dados['prestador']['nome']);
        $this->assertSame('CNPJ 11.222.333/0001-81', $dados['prestador']['documento']);
        $this->assertSame('TOMADOR DE TESTE', $dados['tomador']['nome']);
        $this->assertSame('CPF 529.982.247-25', $dados['tomador']['documento']);
        $this->assertSame('010501', $dados['servico']['codigo']);
        $this->assertSame('Assinatura de plataforma web de calculos juridicos', $dados['servico']['descricao']);
        $this->assertSame('99,99', $dados['valores']['servico']);
        $this->assertSame('99,99', $dados['valores']['liquido']);
        $this->assertSame('15.95', $dados['totalTributos']);
        $this->assertFalse($dados['homologacao']);
    }
}
