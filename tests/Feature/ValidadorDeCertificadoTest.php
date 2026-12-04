<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\Exceptions\NfseException;
use ClickNfse\Services\CertificadoService;
use ClickNfse\Services\ValidadorDeCertificado;
use ClickNfse\Tests\Fixtures\CertificadoDeTeste;
use ClickNfse\Tests\Fixtures\CertificadoIndisponivel;
use ClickNfse\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Um certificado errado nunca pode substituir o que está em uso: a validação
 * acontece antes de o host gravar qualquer coisa.
 */
class ValidadorDeCertificadoTest extends TestCase
{
    private string $diretorio;

    private string $pkcs12;

    protected function setUp(): void
    {
        parent::setUp();

        $this->diretorio = sys_get_temp_dir().DIRECTORY_SEPARATOR.'click-nfse-'.bin2hex(random_bytes(6));
        mkdir($this->diretorio, 0700, true);

        try {
            $this->pkcs12 = (string) file_get_contents(CertificadoDeTeste::gerar($this->diretorio));
        } catch (CertificadoIndisponivel $e) {
            $this->markTestSkipped($e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->diretorio.'/*') as $arquivo) {
            @unlink((string) $arquivo);
        }

        @rmdir($this->diretorio);

        parent::tearDown();
    }

    #[Test]
    public function aceita_certificado_do_proprio_emitente(): void
    {
        $resumo = (new ValidadorDeCertificado)->validar($this->pkcs12, CertificadoDeTeste::SENHA, '11.222.333/0001-81');

        $this->assertSame('11222333000181', $resumo['titular']);
        $this->assertGreaterThan(300, $resumo['dias_para_expirar']);
    }

    #[Test]
    public function recusa_certificado_de_outro_cnpj(): void
    {
        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('diferente do CNPJ do emitente');

        (new ValidadorDeCertificado)->validar($this->pkcs12, CertificadoDeTeste::SENHA, '45723174000110');
    }

    #[Test]
    public function recusa_senha_errada(): void
    {
        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('senha incorreta');

        (new ValidadorDeCertificado)->validar($this->pkcs12, 'senha-errada');
    }

    #[Test]
    public function os_pem_do_certificado_por_conteudo_somem_com_a_instancia(): void
    {
        // Eles carregam a chave privada em texto: não podem sobreviver ao
        // processamento do emitente.
        $certificado = CertificadoService::doConteudo($this->pkcs12, CertificadoDeTeste::SENHA);
        [$certPem, $chavePem] = $certificado->caminhosMtls();

        $this->assertFileExists($chavePem);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($chavePem)), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname($chavePem))), -4));

        unset($certificado);

        $this->assertFileDoesNotExist($certPem);
        $this->assertFileDoesNotExist($chavePem);
        $this->assertDirectoryDoesNotExist(dirname($chavePem));
    }
}
