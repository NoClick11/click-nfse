<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\NfseElegibilidadeService;
use ClickNfse\Tests\Fixtures\FaturavelDeTeste;
use ClickNfse\Tests\Fixtures\TomadorDeTeste;
use ClickNfse\Tests\TestCase;
use ClickNfse\Tests\UsaBancoDeTeste;
use PHPUnit\Framework\Attributes\Test;

/**
 * A decisão de emitir mora aqui, e o efeito de errá-la é fiscal e
 * irreversível. Os testes cobrem tanto o "sim" quanto cada "não", porque um
 * critério que deixe de valer silenciosamente produz nota indevida.
 */
class NfseElegibilidadeServiceTest extends TestCase
{
    use UsaBancoDeTeste;

    private NfseElegibilidadeService $elegibilidade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->elegibilidade = $this->app->make(NfseElegibilidadeService::class);
    }

    private function notaPara(FaturavelDeTeste $faturavel, array $atributos = []): NotaFiscal
    {
        return NotaFiscal::create(array_merge([
            'faturavel_type' => $faturavel->getMorphClass(),
            'faturavel_id' => $faturavel->getKey(),
            'ambiente' => 2,
            'serie' => '00001',
            'status' => NotaFiscal::STATUS_AUTORIZADA,
            'c_trib_nac' => '010301',
            'valor_servico' => 25000,
            'competencia' => now()->toDateString(),
        ], $atributos));
    }

    #[Test]
    public function faturavel_completo_e_elegivel(): void
    {
        $this->assertTrue($this->elegibilidade->deveEmitir(FaturavelDeTeste::elegivel()));
        $this->assertNull($this->elegibilidade->motivoInelegibilidade(FaturavelDeTeste::elegivel()));
    }

    #[Test]
    public function o_kill_switch_desliga_tudo(): void
    {
        config()->set('nfse.emissao.habilitada', false);

        $faturavel = FaturavelDeTeste::elegivel();

        $this->assertFalse($this->elegibilidade->deveEmitir($faturavel));
        $this->assertFalse($this->elegibilidade->deveProcessar($faturavel));
        $this->assertStringContainsString('desabilitada', (string) $this->elegibilidade->motivoInelegibilidade($faturavel));
    }

    #[Test]
    public function nao_emite_cobranca_nao_confirmada(): void
    {
        $faturavel = FaturavelDeTeste::elegivel(['pago' => false]);

        $this->assertFalse($this->elegibilidade->deveEmitir($faturavel));
        $this->assertFalse($this->elegibilidade->deveProcessar($faturavel));
        $this->assertStringContainsString('não confirmada', (string) $this->elegibilidade->motivoInelegibilidade($faturavel));
    }

    #[Test]
    public function nao_emite_cobranca_estornada(): void
    {
        $faturavel = FaturavelDeTeste::elegivel(['estornado' => true]);

        $this->assertFalse($this->elegibilidade->deveEmitir($faturavel));
        $this->assertFalse($this->elegibilidade->deveProcessar($faturavel));
        $this->assertSame('Cobrança estornada.', $this->elegibilidade->motivoInelegibilidade($faturavel));
    }

    #[Test]
    public function nao_emite_cobranca_sem_valor(): void
    {
        $faturavel = FaturavelDeTeste::elegivel(['valor_centavos' => 0]);

        $this->assertFalse($this->elegibilidade->deveEmitir($faturavel));
        $this->assertFalse($this->elegibilidade->deveProcessar($faturavel));
    }

    #[Test]
    public function nao_emite_sem_codigo_de_tributacao(): void
    {
        $faturavel = FaturavelDeTeste::elegivel(['codigo_servico' => null]);

        $this->assertFalse($this->elegibilidade->deveEmitir($faturavel));
        $this->assertStringContainsString('cTribNac', (string) $this->elegibilidade->motivoInelegibilidade($faturavel));
    }

    #[Test]
    public function a_falta_de_codigo_de_tributacao_nao_impede_o_processamento(): void
    {
        // Deliberado: sem código o caso vira nota INAPTA visível no painel,
        // em vez de sumir sem registro antes mesmo de entrar na fila.
        $this->assertTrue($this->elegibilidade->deveProcessar(FaturavelDeTeste::elegivel(['codigo_servico' => null])));
    }

    #[Test]
    public function nao_emite_sem_cnpj_do_emitente_configurado(): void
    {
        config()->set('nfse.emitente.cnpj', null);

        $this->assertStringContainsString(
            'CNPJ do emitente',
            (string) $this->elegibilidade->motivoInelegibilidade(FaturavelDeTeste::elegivel())
        );
    }

    #[Test]
    public function nao_emite_para_tomador_sem_documento_valido(): void
    {
        // Sem tomador identificado a nota não poderia ser cancelada num
        // estorno (E0824), então é melhor segurar a emissão.
        $faturavel = FaturavelDeTeste::elegivel();
        $faturavel->tomador = new TomadorDeTeste(documento: '52998224724');

        $this->assertStringContainsString(
            'não poderia ser cancelada',
            (string) $this->elegibilidade->motivoInelegibilidade($faturavel)
        );
    }

    #[Test]
    public function nao_emite_sem_tomador_algum(): void
    {
        $faturavel = FaturavelDeTeste::elegivel();
        $faturavel->tomador = null;

        $this->assertFalse($this->elegibilidade->deveEmitir($faturavel));
    }

    #[Test]
    public function aceita_tomador_pessoa_juridica(): void
    {
        $faturavel = FaturavelDeTeste::elegivel();
        $faturavel->tomador = new TomadorDeTeste(documento: '11.222.333/0001-81', nome: 'Cliente PJ LTDA');

        $this->assertTrue($this->elegibilidade->deveEmitir($faturavel));
    }

    #[Test]
    public function um_faturavel_que_ja_tem_nota_nao_gera_outra(): void
    {
        // A barreira contra emissão duplicada — webhook repetido, reprocesso
        // de fila, comando retroativo rodado duas vezes.
        $faturavel = FaturavelDeTeste::elegivel();
        $this->notaPara($faturavel);

        $this->assertFalse($this->elegibilidade->deveEmitir($faturavel));
        $this->assertFalse($this->elegibilidade->deveProcessar($faturavel));
        $this->assertStringStartsWith(
            NfseElegibilidadeService::MOTIVO_NOTA_EXISTENTE,
            (string) $this->elegibilidade->motivoInelegibilidade($faturavel)
        );
    }

    #[Test]
    public function a_nota_de_outro_faturavel_nao_bloqueia_a_emissao(): void
    {
        $this->notaPara(FaturavelDeTeste::elegivel());

        $this->assertTrue($this->elegibilidade->deveEmitir(FaturavelDeTeste::elegivel()));
    }

    #[Test]
    public function a_propria_nota_inapta_pode_ser_ignorada_na_reavaliacao(): void
    {
        // É o que permite corrigir o cadastro do tomador e emitir manualmente
        // reusando o mesmo registro, em vez de criar uma nota nova.
        $faturavel = FaturavelDeTeste::elegivel();
        $inapta = $this->notaPara($faturavel, ['status' => NotaFiscal::STATUS_INAPTA]);

        $this->assertNotNull($this->elegibilidade->motivoInelegibilidade($faturavel));
        $this->assertNull($this->elegibilidade->motivoInelegibilidade($faturavel, $inapta));
    }

    #[Test]
    public function o_codigo_de_servico_vem_do_faturavel(): void
    {
        $this->assertSame('010301', $this->elegibilidade->codigoServico(FaturavelDeTeste::elegivel()));
        $this->assertNull($this->elegibilidade->codigoServico(FaturavelDeTeste::elegivel(['codigo_servico' => null])));
    }
}
