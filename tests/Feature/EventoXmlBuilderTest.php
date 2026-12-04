<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\Exceptions\NfseException;
use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\EventoXmlBuilder;
use ClickNfse\Services\XmlNfseBuilder;
use ClickNfse\Tests\TestCase;
use ClickNfse\Tests\ValidaContraSchema;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\Test;

class EventoXmlBuilderTest extends TestCase
{
    use ValidaContraSchema;

    /** Chave de 50 posições, no formato devolvido pela Sefin. */
    private const CHAVE = '29274082112223330001810000100000000000000712345678';

    private function nota(array $atributos = []): NotaFiscal
    {
        $nota = new NotaFiscal(array_merge([
            'ambiente' => 2,
            'serie' => '00001',
            'n_dps' => 7,
            'status' => NotaFiscal::STATUS_AUTORIZADA,
            'c_trib_nac' => '010301',
            'valor_servico' => 25000,
            'chave_acesso' => self::CHAVE,
        ], $atributos));

        $nota->id = 1;

        return $nota;
    }

    private function xpath(string $xml): DOMXPath
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml);

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('n', XmlNfseBuilder::NAMESPACE_NFSE);

        return $xpath;
    }

    private function valor(string $xml, string $caminho): ?string
    {
        return $this->xpath($xml)->query($caminho)->item(0)?->textContent;
    }

    #[Test]
    public function o_cancelamento_valida_contra_o_schema_oficial(): void
    {
        $xml = (new EventoXmlBuilder)->cancelamento(
            $this->nota(),
            NotaFiscal::MOTIVO_SERVICO_NAO_PRESTADO,
            'Servico nao prestado ao cliente',
        );

        $this->assertValidoContraSchema($xml, 'pedRegEvento_v1.01.xsd');
    }

    #[Test]
    public function a_solicitacao_de_analise_fiscal_so_diverge_do_schema_no_texto_da_descricao(): void
    {
        // O texto segue o sistema em produção de onde a lib saiu (sem acento),
        // enquanto o XSD 1.01 enumera a forma acentuada. Este teste trava a
        // divergência no único ponto conhecido: qualquer outro erro de schema
        // no pedido aparece aqui.
        $xml = (new EventoXmlBuilder)->solicitacaoAnaliseFiscal(
            $this->nota(),
            NotaFiscal::MOTIVO_ERRO_EMISSAO,
            'Prazo de cancelamento direto expirado',
        );

        $erros = $this->errosContraSchema($xml, 'pedRegEvento_v1.01.xsd');

        $this->assertCount(1, $erros);
        $this->assertStringContainsString('xDesc', $erros[0]);
        $this->assertStringContainsString('enumeration', $erros[0]);
    }

    #[Test]
    public function usa_o_elemento_e_a_descricao_fixados_por_enumeracao(): void
    {
        // As descrições são enumeradas no schema: qualquer outro texto
        // invalida o documento.
        $cancelamento = (new EventoXmlBuilder)->cancelamento($this->nota(), '2', 'Servico nao prestado ao cliente');
        $analise = (new EventoXmlBuilder)->solicitacaoAnaliseFiscal($this->nota(), '1', 'Prazo de cancelamento expirado');

        $this->assertSame('Cancelamento de NFS-e', $this->valor($cancelamento, '//n:e101101/n:xDesc'));
        // Sem acento, como envia o sistema em produção de onde a lib saiu (ver
        // EventoXmlBuilder::DESCRICAO_ANALISE_FISCAL).
        $this->assertSame(
            'Solicitacao de Analise Fiscal para Cancelamento de NFS-e',
            $this->valor($analise, '//n:e101103/n:xDesc')
        );
    }

    #[Test]
    public function o_id_do_pedido_nao_carrega_o_numero_do_pedido(): void
    {
        // nPedRegEvento só existe no evento devolvido pela Sefin; incluí-lo
        // aqui produz E1235.
        $xml = (new EventoXmlBuilder)->cancelamento($this->nota(), '2', 'Servico nao prestado ao cliente');

        $id = $this->xpath($xml)->query('//n:infPedReg')->item(0)->getAttribute('Id');

        $this->assertSame('PRE'.self::CHAVE.'101101', $id);
        $this->assertNull($this->valor($xml, '//n:nPedRegEvento'));
    }

    #[Test]
    public function respeita_a_ordem_do_xs_sequence(): void
    {
        $xpath = $this->xpath(
            (new EventoXmlBuilder)->cancelamento($this->nota(), '2', 'Servico nao prestado ao cliente')
        );

        $nomes = [];

        foreach ($xpath->query('//n:infPedReg/*') as $elemento) {
            $nomes[] = $elemento->nodeName;
        }

        $this->assertSame(['tpAmb', 'verAplic', 'dhEvento', 'CNPJAutor', 'chNFSe', 'e101101'], $nomes);
    }

    #[Test]
    public function complementa_justificativa_curta_em_vez_de_derrubar_o_cancelamento(): void
    {
        // TSMotivo exige 15 caracteres no mínimo. Perder o cancelamento por
        // uma justificativa lacônica seria pior que complementá-la.
        $xml = (new EventoXmlBuilder)->cancelamento($this->nota(), '9', 'Erro');

        $motivo = (string) $this->valor($xml, '//n:e101101/n:xMotivo');

        $this->assertSame('Erro (registrado automaticamente pelo sistema)', $motivo);
        $this->assertGreaterThanOrEqual(15, mb_strlen($motivo));
        $this->assertValidoContraSchema($xml, 'pedRegEvento_v1.01.xsd');
    }

    #[Test]
    public function trunca_justificativa_longa_no_limite_do_schema(): void
    {
        $xml = (new EventoXmlBuilder)->cancelamento($this->nota(), '9', str_repeat('a', 400));

        $this->assertSame(255, mb_strlen((string) $this->valor($xml, '//n:e101101/n:xMotivo')));
        $this->assertValidoContraSchema($xml, 'pedRegEvento_v1.01.xsd');
    }

    #[Test]
    public function recusa_eventar_nota_sem_chave_de_acesso(): void
    {
        // Sem chave não há documento a eventar: falhar aqui evita um pedido
        // apontando para chave preenchida com zeros.
        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('chave de acesso');

        (new EventoXmlBuilder)->cancelamento($this->nota(['chave_acesso' => null]), '2', 'Servico nao prestado');
    }
}
