<?php

namespace ClickNfse\Tests\Unit;

use ClickNfse\Exceptions\NfseException;
use ClickNfse\Services\DpsIdGenerator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * O identificador precisa reproduzir exatamente os valores enviados no corpo
 * do documento: um dígito fora do lugar vira rejeição E0004 ou E1263, já com
 * a nota gravada localmente. Daí o cuidado com posições e preenchimento.
 */
class DpsIdGeneratorTest extends TestCase
{
    #[Test]
    public function monta_o_id_da_dps_com_45_posicoes_na_ordem_do_leiaute(): void
    {
        $id = DpsIdGenerator::paraDps(
            codigoMunicipio: '2927408',
            tipoInscricao: DpsIdGenerator::TIPO_INSCRICAO_CNPJ,
            inscricaoFederal: '11222333000181',
            serie: '00001',
            numeroDps: 42,
        );

        $this->assertSame(
            'DPS'
            .'2927408'          // município (7)
            .'2'                // tipo de inscrição (1)
            .'11222333000181'   // inscrição federal (14)
            .'00001'            // série (5)
            .'000000000000042', // número da DPS (15)
            $id
        );
        $this->assertSame(45, strlen($id));
    }

    #[Test]
    public function remove_mascaras_antes_de_concatenar(): void
    {
        // O host normalmente guarda o CNPJ formatado; deixar a máscara entrar
        // no identificador estouraria o tamanho e derrubaria a emissão.
        $comMascara = DpsIdGenerator::paraDps('2927408', '2', '11.222.333/0001-81', '00001', 1);
        $limpo = DpsIdGenerator::paraDps('2927408', '2', '11222333000181', '00001', 1);

        $this->assertSame($limpo, $comMascara);
    }

    #[Test]
    public function preenche_o_cpf_no_campo_de_14_posicoes_do_cnpj(): void
    {
        $id = DpsIdGenerator::paraDps('2927408', DpsIdGenerator::TIPO_INSCRICAO_CPF, '52998224725', '00001', 1);

        $this->assertStringContainsString('00052998224725', $id);
        $this->assertSame(45, strlen($id));
    }

    #[Test]
    public function recusa_valor_maior_que_o_campo(): void
    {
        $this->expectException(NfseException::class);

        DpsIdGenerator::paraDps('2927408', '2', '11222333000181', '000001', 1);
    }

    #[Test]
    public function o_pedido_de_registro_de_evento_nao_inclui_o_numero_do_pedido(): void
    {
        // Incluir nPedRegEvento aqui produz E1235: o número só existe no
        // evento devolvido pela Sefin, nunca no pedido que enviamos.
        $chave = str_repeat('1', 50);

        $id = DpsIdGenerator::paraPedidoRegistroEvento($chave, '101101');

        $this->assertSame('PRE'.$chave.'101101', $id);
        $this->assertSame(59, strlen($id));
    }

    #[Test]
    public function o_evento_registrado_inclui_o_numero_do_pedido_com_tres_posicoes(): void
    {
        $chave = str_repeat('1', 50);

        $id = DpsIdGenerator::paraEvento($chave, '101101', 1);

        $this->assertSame('EVT'.$chave.'101101'.'001', $id);
        $this->assertSame(62, strlen($id));
    }

    #[Test]
    public function recusa_chave_de_acesso_maior_que_o_campo(): void
    {
        $this->expectException(NfseException::class);

        DpsIdGenerator::paraPedidoRegistroEvento(str_repeat('1', 51), '101101');
    }

    /**
     * Documenta um limite conhecido: o preenchimento com zeros à esquerda não
     * distingue uma chave curta de uma chave válida, porque o padrão do schema
     * só verifica o tamanho final. Quem chama precisa garantir a origem da
     * chave — na lib ela vem sempre do retorno da Sefin.
     */
    #[Test]
    public function chave_curta_e_preenchida_com_zeros_em_vez_de_recusada(): void
    {
        $id = DpsIdGenerator::paraPedidoRegistroEvento('123', '101101');

        $this->assertSame('PRE'.str_pad('123', 50, '0', STR_PAD_LEFT).'101101', $id);
    }
}
