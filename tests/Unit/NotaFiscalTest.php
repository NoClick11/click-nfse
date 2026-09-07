<?php

namespace ClickNfse\Tests\Unit;

use ClickNfse\Models\NotaFiscal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class NotaFiscalTest extends TestCase
{
    #[Test]
    public function formata_o_valor_do_servico_no_padrao_da_dps(): void
    {
        // vServ exige ponto decimal e duas casas: vírgula ou separador de
        // milhar invalidam o documento no schema.
        $this->assertSame('250.00', (new NotaFiscal(['valor_servico' => 25000]))->valorServicoFormatado());
        $this->assertSame('0.01', (new NotaFiscal(['valor_servico' => 1]))->valorServicoFormatado());
        $this->assertSame('12345.67', (new NotaFiscal(['valor_servico' => 1234567]))->valorServicoFormatado());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function statusDeReemissaoAutomatica(): array
    {
        return [
            NotaFiscal::STATUS_PENDENTE => [NotaFiscal::STATUS_PENDENTE, true],
            NotaFiscal::STATUS_ERRO => [NotaFiscal::STATUS_ERRO, true],
            // Rejeição é regra de negócio: reenviar sozinha repetiria o erro.
            NotaFiscal::STATUS_REJEITADA => [NotaFiscal::STATUS_REJEITADA, false],
            NotaFiscal::STATUS_AUTORIZADA => [NotaFiscal::STATUS_AUTORIZADA, false],
            NotaFiscal::STATUS_PROCESSANDO => [NotaFiscal::STATUS_PROCESSANDO, false],
            NotaFiscal::STATUS_CANCELADA => [NotaFiscal::STATUS_CANCELADA, false],
            NotaFiscal::STATUS_INAPTA => [NotaFiscal::STATUS_INAPTA, false],
        ];
    }

    #[Test]
    #[DataProvider('statusDeReemissaoAutomatica')]
    public function reemissao_automatica_cobre_apenas_falha_tecnica(string $status, bool $esperado): void
    {
        $this->assertSame($esperado, (new NotaFiscal(['status' => $status]))->podeReemitir());
    }

    #[Test]
    public function reemissao_manual_inclui_a_rejeitada(): void
    {
        // O admin corrigiu o cadastro antes de acionar; é justamente o caso em
        // que reenviar faz sentido.
        $this->assertTrue((new NotaFiscal(['status' => NotaFiscal::STATUS_REJEITADA]))->podeReemitirManualmente());
        $this->assertFalse((new NotaFiscal(['status' => NotaFiscal::STATUS_AUTORIZADA]))->podeReemitirManualmente());
    }

    #[Test]
    public function nunca_reemite_automaticamente_uma_nota_ja_autorizada(): void
    {
        // A barreira mais importante do model: emissão duplicada tem efeito
        // fiscal irreversível.
        $autorizada = new NotaFiscal(['status' => NotaFiscal::STATUS_AUTORIZADA]);

        $this->assertFalse($autorizada->podeReemitir());
        $this->assertFalse($autorizada->podeReemitirManualmente());
        $this->assertTrue($autorizada->estaAutorizada());
    }

    #[Test]
    public function reconhece_o_placeholder_inapto(): void
    {
        $this->assertTrue((new NotaFiscal(['status' => NotaFiscal::STATUS_INAPTA]))->estaInapta());
        $this->assertFalse((new NotaFiscal(['status' => NotaFiscal::STATUS_PENDENTE]))->estaInapta());
    }

    #[Test]
    public function os_codigos_de_evento_seguem_o_padrao_nacional(): void
    {
        // Congelados aqui de propósito: eles entram no identificador do evento
        // e uma troca silenciosa produziria pedido para o documento errado.
        $this->assertSame('101101', NotaFiscal::EVENTO_CANCELAMENTO);
        $this->assertSame('101103', NotaFiscal::EVENTO_SOLICITACAO_ANALISE_FISCAL);
        $this->assertSame('105102', NotaFiscal::EVENTO_CANCELAMENTO_SUBSTITUICAO);
        $this->assertSame('105104', NotaFiscal::EVENTO_CANCELAMENTO_DEFERIDO);
        $this->assertSame('105105', NotaFiscal::EVENTO_CANCELAMENTO_INDEFERIDO);
    }
}
