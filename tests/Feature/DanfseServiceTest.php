<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\Exceptions\NfseException;
use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\DanfseService;
use ClickNfse\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * O DANFSe é impresso a partir do XML autorizado, nunca dos campos que a lib
 * gravou: o documento com valor legal é o que a Sefin devolveu.
 */
class DanfseServiceTest extends TestCase
{
    private const CHAVE = '29274082112223330001810000100000000000000712345678';

    private DanfseService $danfse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->danfse = new DanfseService;
    }

    private function nota(array $atributos = []): NotaFiscal
    {
        $nota = new NotaFiscal(array_merge([
            'ambiente' => 1,
            'serie' => '00001',
            'n_dps' => 7,
            'status' => NotaFiscal::STATUS_AUTORIZADA,
            'c_trib_nac' => '010301',
            'valor_servico' => 25000,
            'chave_acesso' => self::CHAVE,
            'numero_nfse' => 123,
            'nfse_xml' => file_get_contents(__DIR__.'/../Fixtures/nfse-autorizada.xml'),
        ], $atributos));

        $nota->id = 1;

        return $nota;
    }

    /**
     * @return array<string, mixed>
     */
    private function dados(array $atributos = []): array
    {
        return $this->danfse->dadosParaView($this->nota($atributos));
    }

    #[Test]
    public function extrai_a_identificacao_da_nota(): void
    {
        $dados = $this->dados();

        $this->assertSame('123', $dados['numero']);
        $this->assertSame('00001', $dados['serie']);
        $this->assertSame('7', $dados['numeroDps']);
        $this->assertSame(self::CHAVE, $dados['chaveAcesso']);
        $this->assertSame('01/09/2026', $dados['competencia']);
        // "Emissão da NFS-e" é o processamento pela Sefin; o envio da DPS fica à parte.
        $this->assertSame('01/09/2026 10:05:00', $dados['dataEmissao']);
        $this->assertSame('01/09/2026 10:00:00', $dados['dataEmissaoDps']);
        $this->assertSame('01/09/2026 10:05', $dados['dataProcessamento']);
        $this->assertSame('SEFIN-Nacional', $dados['versaoAplicativo']);
    }

    #[Test]
    public function extrai_o_prestador_com_endereco_e_contato(): void
    {
        $prestador = $this->dados()['prestador'];

        $this->assertSame('Empresa de Teste LTDA', $prestador['nome']);
        $this->assertSame('CNPJ 11.222.333/0001-81', $prestador['documento']);
        $this->assertSame('987654', $prestador['im']);
        $this->assertSame('Avenida Tancredo Neves, 1000, Sala 101, Caminho das Arvores', $prestador['endereco']);
        $this->assertSame('fiscal@exemplo.test - (71) 3333-4444', $prestador['contato']);
    }

    #[Test]
    public function extrai_o_endereco_do_tomador_apesar_do_end_nac_aninhado(): void
    {
        // No leiaute do tomador (TCEndereco) o CEP fica dentro de <endNac>,
        // enquanto logradouro e bairro ficam um nível acima — diferente do
        // emitente, cujo endereço é todo plano.
        $tomador = $this->dados()['tomador'];

        $this->assertSame('Cliente de Teste', $tomador['nome']);
        $this->assertSame('CPF 529.982.247-25', $tomador['documento']);
        $this->assertSame('Rua das Flores, 25, Centro', $tomador['endereco']);
        $this->assertSame('cliente@exemplo.test - (71) 98888-7777', $tomador['contato']);
    }

    #[Test]
    public function extrai_o_servico_e_os_valores_formatados_em_pt_br(): void
    {
        $dados = $this->dados();

        $this->assertSame('010301', $dados['servico']['codigo']);
        $this->assertSame('Analise e desenvolvimento de sistemas', $dados['servico']['descricaoCodigo']);
        $this->assertSame('Consultoria em tecnologia da informacao', $dados['servico']['descricao']);

        $this->assertSame('250,00', $dados['valores']['servico']);
        $this->assertSame('250,00', $dados['valores']['baseCalculo']);
        $this->assertSame('2.00', $dados['valores']['aliquota']);
        $this->assertSame('5,00', $dados['valores']['issqn']);
        $this->assertSame('0,00', $dados['valores']['retencoes']);
        $this->assertSame('250,00', $dados['valores']['liquido']);
        $this->assertSame('6.00', $dados['totalTributos']);
    }

    #[Test]
    public function extrai_as_informacoes_complementares_do_nivel_certo(): void
    {
        // xOutInf é irmão de <valores> em TCInfNFSe, não filho: lê-lo no lugar
        // errado deixava o campo sempre vazio no documento impresso.
        $this->assertSame(
            'Documento emitido por ME ou EPP optante pelo Simples Nacional.',
            $this->dados()['informacoesComplementares']
        );
    }

    #[Test]
    public function a_chave_e_impressa_sem_separadores(): void
    {
        // Quem copia do PDF leva os espaços junto, e a consulta pública
        // rejeita a chave assim.
        $this->assertSame(self::CHAVE, $this->dados()['chaveFormatada']);
    }

    #[Test]
    public function a_url_de_consulta_segue_o_ambiente_da_nota(): void
    {
        $this->assertStringStartsWith(
            'https://www.nfse.gov.br/consultapublica',
            $this->dados()['urlConsulta']
        );

        $this->assertStringStartsWith(
            'https://www.producaorestrita.nfse.gov.br/consultapublica',
            $this->dados(['ambiente' => 2])['urlConsulta']
        );

        $this->assertStringContainsString(self::CHAVE, $this->dados()['urlConsulta']);
    }

    #[Test]
    public function marca_o_documento_como_homologacao_e_como_cancelado(): void
    {
        // As duas tarjas do DANFSe: sem elas, um documento de teste pode ser
        // confundido com o real.
        $this->assertFalse($this->dados()['homologacao']);
        $this->assertTrue($this->dados(['ambiente' => 2])['homologacao']);

        $this->assertFalse($this->dados()['cancelada']);
        $this->assertTrue($this->dados(['status' => NotaFiscal::STATUS_CANCELADA])['cancelada']);
    }

    #[Test]
    public function imprime_so_a_inscricao_municipal_que_consta_no_xml(): void
    {
        // O DANFSe só imprime o que consta no documento autorizado: a IM volta
        // no XML depois que o município registra o contribuinte no CNC.
        $xml = str_replace('<IM>987654</IM>', '', file_get_contents(__DIR__.'/../Fixtures/nfse-autorizada.xml'));

        $this->assertNull($this->dados(['nfse_xml' => $xml])['prestador']['im']);
    }

    #[Test]
    public function entrega_o_conteudo_do_qr_code_para_o_host_renderizar(): void
    {
        $this->assertSame($this->dados()['urlConsulta'], $this->dados()['qrCodeConteudo']);
        $this->assertNull($this->dados(['chave_acesso' => null])['qrCodeConteudo']);
    }

    #[Test]
    public function tolera_grupos_opcionais_ausentes(): void
    {
        // Um DANFSe incompleto é melhor que um erro na cara de quem só queria
        // baixar a nota.
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01">'
            .'<infNFSe><nNFSe>123</nNFSe></infNFSe></NFSe>';

        $dados = $this->dados(['nfse_xml' => $xml]);

        $this->assertSame('123', $dados['numero']);
        $this->assertNull($dados['tomador']['nome']);
        $this->assertNull($dados['servico']['codigo']);
        $this->assertNull($dados['valores']['servico']);
        $this->assertNull($dados['informacoesComplementares']);
    }

    #[Test]
    public function recusa_nota_sem_xml_autorizado(): void
    {
        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('não possui XML autorizado');

        $this->danfse->dadosParaView($this->nota(['nfse_xml' => null]));
    }

    #[Test]
    public function recusa_xml_ilegivel(): void
    {
        $this->expectException(NfseException::class);
        $this->expectExceptionMessage('não pôde ser interpretado');

        $this->danfse->dadosParaView($this->nota(['nfse_xml' => '<NFSe><infNFSe></NFSe>']));
    }

    #[Test]
    public function nomeia_o_arquivo_pela_chave_de_acesso(): void
    {
        $this->assertSame('DANFSe-'.self::CHAVE.'.pdf', $this->danfse->nomeArquivo($this->nota()));
        $this->assertSame('DANFSe-1.pdf', $this->danfse->nomeArquivo($this->nota(['chave_acesso' => null])));
    }
}
