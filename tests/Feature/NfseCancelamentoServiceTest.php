<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\Gateways\NfseNacionalGateway;
use ClickNfse\Jobs\AcompanharAnaliseFiscalNfseJob;
use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\CertificadoService;
use ClickNfse\Services\EventoXmlBuilder;
use ClickNfse\Services\GzipBase64Codec;
use ClickNfse\Services\NfseCancelamentoService;
use ClickNfse\Services\XmlDSigSigner;
use ClickNfse\Tests\Fixtures\CertificadoDeTeste;
use ClickNfse\Tests\Fixtures\CertificadoIndisponivel;
use ClickNfse\Tests\TestCase;
use ClickNfse\Tests\UsaBancoDeTeste;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;

/**
 * Cobre o que a Sefin devolve depois de aceitar um evento: o identificador do
 * registro e o número sequencial que ela mesma atribuiu — nenhum dos dois
 * viaja no pedido que enviamos.
 */
class NfseCancelamentoServiceTest extends TestCase
{
    use UsaBancoDeTeste;

    private const CHAVE = '29274082112223330001810000100000000000000712345678';

    private string $diretorio;

    private NfseCancelamentoService $cancelamento;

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

        $certificado = new CertificadoService($pfx, CertificadoDeTeste::SENHA);

        $this->cancelamento = new NfseCancelamentoService(
            new NfseNacionalGateway($certificado),
            new EventoXmlBuilder,
            new XmlDSigSigner($certificado),
        );
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->diretorio.'/{,.runtime/}*', GLOB_BRACE) as $caminho) {
            if (is_file($caminho)) {
                unlink($caminho);
            }
        }

        @rmdir($this->diretorio.'/.runtime');
        @rmdir($this->diretorio);

        parent::tearDown();
    }

    private function nota(array $atributos = []): NotaFiscal
    {
        return NotaFiscal::create(array_merge([
            'faturavel_type' => 'faturavel-de-teste',
            'faturavel_id' => 1,
            'ambiente' => 2,
            'serie' => '00001',
            'n_dps' => 7,
            'status' => NotaFiscal::STATUS_AUTORIZADA,
            'c_trib_nac' => '010301',
            'valor_servico' => 25000,
            'competencia' => '2026-09-01',
            'chave_acesso' => self::CHAVE,
            'numero_nfse' => 123,
        ], $atributos));
    }

    /**
     * Resposta da Sefin ao registro de um evento: o XML do evento registrado,
     * comprimido em GZip e em base64.
     */
    private function respostaDeEvento(string $tipoEvento, int $sequencia, ?string $id = null): array
    {
        $id ??= 'EVT'.self::CHAVE.$tipoEvento.str_pad((string) $sequencia, 3, '0', STR_PAD_LEFT);

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<evento xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01">'
            .'<infEvento Id="'.$id.'">'
            .'<verAplic>SEFIN-Nacional</verAplic>'
            .'<ambGer>1</ambGer>'
            .'<nSeqEvento>'.$sequencia.'</nSeqEvento>'
            .'<dhProc>2026-09-02T09:00:00-03:00</dhProc>'
            .'<nDFSe>456</nDFSe>'
            .'</infEvento>'
            .'</evento>';

        return ['eventoXmlGZipB64' => GzipBase64Codec::codificar($xml)];
    }

    #[Test]
    public function o_cancelamento_direto_guarda_o_identificador_do_evento_registrado(): void
    {
        Http::fake([
            '*/eventos' => Http::response($this->respostaDeEvento(NotaFiscal::EVENTO_CANCELAMENTO, 1)),
        ]);

        $nota = $this->cancelamento->cancelar(
            $this->nota(),
            NotaFiscal::MOTIVO_SERVICO_NAO_PRESTADO,
            'Servico nao prestado ao cliente',
        );

        $this->assertSame(NotaFiscal::STATUS_CANCELADA, $nota->status);
        $this->assertSame(
            'EVT'.self::CHAVE.NotaFiscal::EVENTO_CANCELAMENTO.'001',
            $nota->cancelamento_evento_id
        );
        $this->assertSame(1, $nota->cancelamento_n_ped);
        $this->assertStringContainsString('<nSeqEvento>1</nSeqEvento>', (string) $nota->cancelamento_retorno_xml);

        // E persistido, não só no objeto em memória.
        $this->assertDatabaseHas('notas_fiscais', [
            'id' => $nota->id,
            'cancelamento_evento_id' => 'EVT'.self::CHAVE.NotaFiscal::EVENTO_CANCELAMENTO.'001',
            'cancelamento_n_ped' => 1,
        ]);
    }

    #[Test]
    public function a_solicitacao_de_analise_fiscal_guarda_o_identificador_do_pedido(): void
    {
        // O escalonamento só ocorre para códigos que o host declarou como
        // "prazo expirado"; sem a lista, o serviço não escala sozinho.
        config()->set('nfse.cancelamento.codigos_prazo_expirado', ['E0999']);

        // A fiscalização responde de forma assíncrona; o acompanhamento fica
        // com o job, que não deve rodar dentro deste teste.
        Queue::fake();

        Http::fakeSequence()
            ->push(['erros' => [['Codigo' => 'E0999', 'Descricao' => 'Prazo esgotado']]], 400)
            ->push($this->respostaDeEvento(NotaFiscal::EVENTO_SOLICITACAO_ANALISE_FISCAL, 1));

        $nota = $this->cancelamento->cancelar(
            $this->nota(),
            NotaFiscal::MOTIVO_SERVICO_NAO_PRESTADO,
            'Servico nao prestado ao cliente',
        );

        $this->assertSame(NotaFiscal::CANC_ANALISE_SOLICITADA, $nota->cancelamento_status);
        $this->assertSame(NotaFiscal::EVENTO_SOLICITACAO_ANALISE_FISCAL, $nota->cancelamento_tipo_evento);
        $this->assertSame(
            'EVT'.self::CHAVE.NotaFiscal::EVENTO_SOLICITACAO_ANALISE_FISCAL.'001',
            $nota->cancelamento_evento_id
        );
        // A nota continua válida enquanto a fiscalização não decide, e o
        // acompanhamento do desfecho fica agendado.
        $this->assertSame(NotaFiscal::STATUS_AUTORIZADA, $nota->status);
        Queue::assertPushed(AcompanharAnaliseFiscalNfseJob::class);
    }

    #[Test]
    public function adota_o_sequencial_atribuido_pela_sefin_em_vez_de_presumir_um(): void
    {
        // É o que endereça o evento na consulta posterior. Presumir 1 só vale
        // enquanto houver um único evento daquele tipo na nota.
        Http::fake([
            '*/eventos' => Http::response($this->respostaDeEvento(NotaFiscal::EVENTO_CANCELAMENTO, 2)),
        ]);

        $nota = $this->cancelamento->cancelar($this->nota(), '2', 'Servico nao prestado ao cliente');

        $this->assertSame(2, $nota->cancelamento_n_ped);
    }

    #[Test]
    public function avisa_quando_o_identificador_devolvido_nao_corresponde_a_nota(): void
    {
        // Divergência aqui indica resposta associada a outro documento — é
        // problema de diagnóstico, não motivo para desfazer o cancelamento.
        Log::spy();

        $outraChave = str_repeat('9', 50);

        Http::fake([
            '*/eventos' => Http::response($this->respostaDeEvento(
                NotaFiscal::EVENTO_CANCELAMENTO,
                1,
                id: 'EVT'.$outraChave.NotaFiscal::EVENTO_CANCELAMENTO.'001',
            )),
        ]);

        $nota = $this->cancelamento->cancelar($this->nota(), '2', 'Servico nao prestado ao cliente');

        $this->assertSame(NotaFiscal::STATUS_CANCELADA, $nota->status);
        $this->assertStringContainsString($outraChave, (string) $nota->cancelamento_evento_id);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $mensagem) => str_contains($mensagem, 'difere do esperado'))
            ->once();
    }

    #[Test]
    public function nao_apaga_o_sequencial_ja_gravado_quando_o_retorno_vem_incompleto(): void
    {
        // A Sefin ocasionalmente devolve o corpo sem o blob do evento. Perder
        // o dado de auditoria é ruim; sobrescrevê-lo com null é pior.
        Http::fake(['*/eventos' => Http::response([])]);

        $nota = $this->cancelamento->cancelar(
            $this->nota(['cancelamento_n_ped' => 3, 'cancelamento_evento_id' => 'EVT-anterior']),
            '2',
            'Servico nao prestado ao cliente',
        );

        $this->assertSame(NotaFiscal::STATUS_CANCELADA, $nota->status);
        $this->assertSame(3, $nota->cancelamento_n_ped);
        $this->assertSame('EVT-anterior', $nota->cancelamento_evento_id);
    }

    #[Test]
    public function tolera_xml_de_evento_ilegivel_sem_derrubar_o_cancelamento(): void
    {
        Http::fake([
            '*/eventos' => Http::response([
                'eventoXmlGZipB64' => GzipBase64Codec::codificar('<evento><infEvento></evento>'),
            ]),
        ]);

        $nota = $this->cancelamento->cancelar($this->nota(), '2', 'Servico nao prestado ao cliente');

        // O cancelamento vale: a Sefin já o aceitou.
        $this->assertSame(NotaFiscal::STATUS_CANCELADA, $nota->status);
        $this->assertNull($nota->cancelamento_evento_id);
    }

    #[Test]
    public function nao_reenvia_evento_para_nota_ja_cancelada(): void
    {
        Http::fake();

        $nota = $this->cancelamento->cancelar(
            $this->nota(['status' => NotaFiscal::STATUS_CANCELADA]),
            '2',
            'Servico nao prestado ao cliente',
        );

        $this->assertSame(NotaFiscal::STATUS_CANCELADA, $nota->status);
        Http::assertNothingSent();
    }
}
