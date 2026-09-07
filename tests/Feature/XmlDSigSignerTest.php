<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\Exceptions\NfseException;
use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\CertificadoService;
use ClickNfse\Services\DpsXmlBuilder;
use ClickNfse\Services\XmlDSigSigner;
use ClickNfse\Services\XmlNfseBuilder;
use ClickNfse\Tests\Fixtures\CertificadoDeTeste;
use ClickNfse\Tests\Fixtures\CertificadoIndisponivel;
use ClickNfse\Tests\TestCase;
use ClickNfse\Tests\ValidaContraSchema;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;

/**
 * Os parâmetros da assinatura vêm do Manual Integrado e não são negociáveis.
 * Errar qualquer um deles produz E0714 — que só aparece depois do envio, com o
 * número da DPS já consumido.
 */
class XmlDSigSignerTest extends TestCase
{
    use ValidaContraSchema;

    private string $diretorio;

    private XmlDSigSigner $assinador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->diretorio = sys_get_temp_dir().DIRECTORY_SEPARATOR.'click-nfse-'.bin2hex(random_bytes(6));
        mkdir($this->diretorio, 0700, true);

        try {
            $pfx = CertificadoDeTeste::gerar($this->diretorio);
        } catch (CertificadoIndisponivel $e) {
            $this->markTestSkipped($e->getMessage());
        }

        $this->assinador = new XmlDSigSigner(new CertificadoService($pfx, CertificadoDeTeste::SENHA));
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->diretorio.'/{,.}*', GLOB_BRACE) as $caminho) {
            if (is_file($caminho)) {
                unlink($caminho);
            }
        }

        foreach ((array) glob($this->diretorio.'/.runtime/*') as $caminho) {
            unlink($caminho);
        }

        @rmdir($this->diretorio.'/.runtime');
        @rmdir($this->diretorio);

        parent::tearDown();
    }

    private function dpsAssinada(): string
    {
        $nota = new NotaFiscal([
            'ambiente' => 2,
            'serie' => '00001',
            'n_dps' => 7,
            'dps_id' => 'DPS'.'2927408'.'2'.'11222333000181'.'00001'.'000000000000007',
            'c_trib_nac' => '010301',
            'descricao_servico' => 'Consultoria em tecnologia da informacao',
            'valor_servico' => 25000,
            'competencia' => '2026-09-01',
            'tomador_documento' => '52998224725',
            'tomador_tipo_doc' => 'CPF',
            'tomador_nome' => 'Cliente de Teste',
        ]);

        $nota->created_at = Carbon::parse('2026-09-01 10:00:00', 'America/Bahia');

        return $this->assinador->assinar((new DpsXmlBuilder)->construir($nota), 'DPS', 'infDPS');
    }

    private function xpath(string $xml): DOMXPath
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        $doc->loadXML($xml);

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('n', XmlNfseBuilder::NAMESPACE_NFSE);
        $xpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');

        return $xpath;
    }

    #[Test]
    public function a_dps_assinada_continua_valida_contra_o_schema(): void
    {
        $this->assertValidoContraSchema($this->dpsAssinada(), 'DPS_v1.01.xsd');
    }

    #[Test]
    public function a_assinatura_confere_no_proprio_documento(): void
    {
        $this->assertTrue($this->assinador->verificar($this->dpsAssinada()));
    }

    #[Test]
    public function a_assinatura_entra_como_irma_do_inf_dps_dentro_da_raiz(): void
    {
        // Assinatura envelopada: <Signature> é filha de <DPS>, depois de
        // <infDPS>, conforme o xs:sequence de TCDPS.
        $xpath = $this->xpath($this->dpsAssinada());

        $filhos = [];

        foreach ($xpath->query('/n:DPS/*') as $elemento) {
            $filhos[] = $elemento->localName;
        }

        $this->assertSame(['infDPS', 'Signature'], $filhos);
    }

    #[Test]
    public function usa_o_prefixo_vazio_e_nao_ds(): void
    {
        // O schema espera <Signature> no namespace default do XMLDSIG; o
        // <ds:Signature> padrão da xmlseclibs é recusado.
        $xml = $this->dpsAssinada();

        $this->assertStringContainsString('<Signature xmlns="http://www.w3.org/2000/09/xmldsig#">', $xml);
        $this->assertStringNotContainsString('<ds:Signature', $xml);
    }

    #[Test]
    public function a_referencia_aponta_para_o_id_que_nos_geramos(): void
    {
        // Sem force_uri + id_name a biblioteca inventa um identificador e a
        // chave de acesso deixa de bater com o corpo do documento (E0004).
        $xpath = $this->xpath($this->dpsAssinada());

        $id = $xpath->query('//n:infDPS')->item(0)->getAttribute('Id');
        $uri = $xpath->query('//ds:Reference')->item(0)->getAttribute('URI');

        $this->assertSame('#'.$id, $uri);
    }

    #[Test]
    public function usa_os_algoritmos_exigidos_pelo_manual_integrado(): void
    {
        // C14N inclusiva, RSA-SHA1 na assinatura, SHA1 no digest e transformada
        // enveloped. O SHA-1 é fraco, mas é o que o padrão nacional determina.
        $xpath = $this->xpath($this->dpsAssinada());

        $atributo = fn (string $caminho, string $nome) => $xpath->query($caminho)->item(0)->getAttribute($nome);

        $this->assertSame(
            'http://www.w3.org/TR/2001/REC-xml-c14n-20010315',
            $atributo('//ds:CanonicalizationMethod', 'Algorithm')
        );
        $this->assertSame(
            'http://www.w3.org/2000/09/xmldsig#rsa-sha1',
            $atributo('//ds:SignatureMethod', 'Algorithm')
        );
        $this->assertSame(
            'http://www.w3.org/2000/09/xmldsig#sha1',
            $atributo('//ds:DigestMethod', 'Algorithm')
        );

        $transformadas = [];

        foreach ($xpath->query('//ds:Transforms/ds:Transform') as $transformada) {
            $transformadas[] = $transformada->getAttribute('Algorithm');
        }

        $this->assertSame([
            'http://www.w3.org/2000/09/xmldsig#enveloped-signature',
            'http://www.w3.org/TR/2001/REC-xml-c14n-20010315',
        ], $transformadas);
    }

    #[Test]
    public function o_key_info_traz_apenas_o_certificado_do_titular(): void
    {
        // EndCertOnly: sem issuerSerial nem subjectName.
        $xpath = $this->xpath($this->dpsAssinada());

        $this->assertSame(1, $xpath->query('//ds:KeyInfo/ds:X509Data/ds:X509Certificate')->length);
        $this->assertSame(0, $xpath->query('//ds:X509IssuerSerial')->length);
        $this->assertSame(0, $xpath->query('//ds:X509SubjectName')->length);
    }

    #[Test]
    public function detecta_documento_adulterado_apos_a_assinatura(): void
    {
        // O ponto da assinatura: qualquer edição posterior — inclusive
        // reindentar o XML — invalida o digest.
        $adulterada = str_replace('<vServ>250.00</vServ>', '<vServ>1.00</vServ>', $this->dpsAssinada());

        $this->assertFalse($this->assinador->verificar($adulterada));
    }

    #[Test]
    public function recusa_assinar_documento_sem_o_atributo_id(): void
    {
        $semId = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<DPS xmlns="'.XmlNfseBuilder::NAMESPACE_NFSE.'" versao="1.01"><infDPS/></DPS>';

        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('Id');

        $this->assinador->assinar($semId, 'DPS', 'infDPS');
    }

    #[Test]
    public function recusa_xml_malformado(): void
    {
        $this->expectException(NfseException::class);

        $this->assinador->assinar('<DPS><infDPS></DPS>', 'DPS', 'infDPS');
    }

    #[Test]
    public function recusa_documento_sem_o_elemento_a_assinar(): void
    {
        $outro = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<DPS xmlns="'.XmlNfseBuilder::NAMESPACE_NFSE.'" versao="1.01"><outro Id="X"/></DPS>';

        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('infDPS');

        $this->assinador->assinar($outro, 'DPS', 'infDPS');
    }

    #[Test]
    public function le_o_documento_do_titular_e_a_validade_do_certificado(): void
    {
        $certificado = new CertificadoService(
            CertificadoDeTeste::gerar($this->diretorio),
            CertificadoDeTeste::SENHA
        );

        $this->assertTrue($certificado->estaValido());
        $this->assertSame('11222333000181', $certificado->documentoTitular());
        $this->assertGreaterThan(300, $certificado->diasParaExpirar());
    }
}
