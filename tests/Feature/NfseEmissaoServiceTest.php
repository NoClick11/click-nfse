<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\Contracts\ResolvedorDeEmitente;
use ClickNfse\Exceptions\NfseAliquotaDesatualizadaException;
use ClickNfse\Exceptions\NfseException;
use ClickNfse\Models\NotaFiscal;
use ClickNfse\Services\CertificadoService;
use ClickNfse\Services\GzipBase64Codec;
use ClickNfse\Services\NfseEmissaoService;
use ClickNfse\Tests\Fixtures\CertificadoDeTeste;
use ClickNfse\Tests\Fixtures\CertificadoIndisponivel;
use ClickNfse\Tests\Fixtures\EmitenteDeTeste;
use ClickNfse\Tests\Fixtures\FaturavelDeTeste;
use ClickNfse\Tests\Fixtures\ResolvedorDeTeste;
use ClickNfse\Tests\TestCase;
use ClickNfse\Tests\UsaBancoDeTeste;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

/**
 * Emissão de ponta a ponta contra a Sefin simulada, com vários emitentes no
 * mesmo banco: cada um com o seu CNPJ, a sua numeração e o seu certificado.
 */
class NfseEmissaoServiceTest extends TestCase
{
    use UsaBancoDeTeste;

    private string $diretorio;

    private ResolvedorDeTeste $resolvedor;

    private EmitenteDeTeste $clinicaA;

    private EmitenteDeTeste $clinicaB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->diretorio = sys_get_temp_dir().DIRECTORY_SEPARATOR.'click-nfse-'.bin2hex(random_bytes(6));
        mkdir($this->diretorio, 0700, true);

        try {
            $pfxA = (string) file_get_contents(CertificadoDeTeste::gerar($this->diretorio));
            $pfxB = (string) file_get_contents(CertificadoDeTeste::gerar($this->diretorio));
        } catch (CertificadoIndisponivel $e) {
            $this->markTestSkipped($e->getMessage());
        }

        $this->clinicaA = new EmitenteDeTeste('clinica:1', '11222333000181', $pfxA);
        $this->clinicaB = new EmitenteDeTeste('clinica:2', '45723174000110', $pfxB, codMunicipio: '3550308');

        $this->resolvedor = new ResolvedorDeTeste;
        $this->resolvedor->registrar($this->clinicaA);
        $this->resolvedor->registrar($this->clinicaB);

        $this->app->instance(ResolvedorDeEmitente::class, $this->resolvedor);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->diretorio.'/*') as $arquivo) {
            @unlink((string) $arquivo);
        }

        @rmdir($this->diretorio);

        parent::tearDown();
    }

    private function emissao(): NfseEmissaoService
    {
        return $this->app->make(NfseEmissaoService::class);
    }

    private function faturavelDe(EmitenteDeTeste $emitente): FaturavelDeTeste
    {
        $faturavel = FaturavelDeTeste::elegivel();
        $this->resolvedor->atribuir($faturavel, $emitente);

        return $faturavel;
    }

    private function sefinAutoriza(): void
    {
        $xml = (string) file_get_contents(__DIR__.'/../Fixtures/nfse-autorizada.xml');

        $emitidas = 0;

        // Cada autorização devolve uma chave de acesso própria, como na Sefin.
        Http::fake([
            '*/nfse' => function () use ($xml, &$emitidas) {
                $emitidas++;

                return Http::response([
                    'chaveAcesso' => '2927408211222333000181000010000000000000071234567'.$emitidas,
                    'nfseXmlGZipB64' => GzipBase64Codec::codificar($xml),
                ], 201);
            },
        ]);
    }

    /**
     * Certificado (base64, sem delimitadores) que assinou a DPS.
     */
    private function certificadoQueAssinou(NotaFiscal $nota): string
    {
        preg_match('/<X509Certificate>([^<]+)<\/X509Certificate>/', (string) $nota->dps_xml, $m);

        return $m[1] ?? '';
    }

    #[Test]
    public function cada_emitente_tem_a_propria_numeracao(): void
    {
        $this->sefinAutoriza();

        $a1 = $this->emissao()->prepararNota($this->faturavelDe($this->clinicaA));
        $a2 = $this->emissao()->prepararNota($this->faturavelDe($this->clinicaA));
        $b1 = $this->emissao()->prepararNota($this->faturavelDe($this->clinicaB));

        $this->assertSame([1, 2, 1], [$a1->n_dps, $a2->n_dps, $b1->n_dps]);
        $this->assertSame(['clinica:1', 'clinica:1', 'clinica:2'], [$a1->emitente, $a2->emitente, $b1->emitente]);

        // O id da DPS carrega município e CNPJ de quem emite.
        $this->assertStringContainsString('2927408211222333000181', (string) $a1->dps_id);
        $this->assertStringContainsString('3550308245723174000110', (string) $b1->dps_id);
    }

    #[Test]
    public function a_dps_sai_com_o_cnpj_e_assinada_pelo_certificado_do_proprio_emitente(): void
    {
        $this->sefinAutoriza();

        $notaA = $this->emissao()->emitir($this->emissao()->prepararNota($this->faturavelDe($this->clinicaA)));
        $notaB = $this->emissao()->emitir($this->emissao()->prepararNota($this->faturavelDe($this->clinicaB)));

        $this->assertSame(NotaFiscal::STATUS_AUTORIZADA, $notaA->status);
        $this->assertSame(NotaFiscal::STATUS_AUTORIZADA, $notaB->status);

        $this->assertStringContainsString('<CNPJ>11222333000181</CNPJ>', (string) $notaA->dps_xml);
        $this->assertStringContainsString('<CNPJ>45723174000110</CNPJ>', (string) $notaB->dps_xml);

        $certificadoA = CertificadoService::doConteudo($this->clinicaA->pkcs12, $this->clinicaA->senha)->certificadoBase64();
        $certificadoB = CertificadoService::doConteudo($this->clinicaB->pkcs12, $this->clinicaB->senha)->certificadoBase64();

        $this->assertNotSame($certificadoA, $certificadoB);
        $this->assertSame($certificadoA, $this->certificadoQueAssinou($notaA));
        $this->assertSame($certificadoB, $this->certificadoQueAssinou($notaB));
    }

    #[Test]
    public function segura_a_emissao_do_simples_ate_a_aliquota_do_mes_ser_confirmada(): void
    {
        Http::fake();
        $this->clinicaA->aliquotaConfirmada = false;

        $nota = $this->emissao()->prepararNota($this->faturavelDe($this->clinicaA));

        try {
            $this->emissao()->emitir($nota);
            $this->fail('A emissão deveria ficar em espera.');
        } catch (NfseAliquotaDesatualizadaException) {
        }

        $this->assertSame(NotaFiscal::STATUS_AGUARDANDO_ALIQUOTA, $nota->fresh()->status);
        Http::assertNothingSent();

        // Confirmado o percentual, a mesma nota (com o mesmo número) é emitida.
        $this->clinicaA->aliquotaConfirmada = true;
        $this->sefinAutoriza();

        $emitida = $this->emissao()->emitir($nota->fresh());

        $this->assertSame(NotaFiscal::STATUS_AUTORIZADA, $emitida->status);
        $this->assertSame($nota->n_dps, $emitida->n_dps);
    }

    #[Test]
    public function a_trava_mensal_nao_vale_para_mei(): void
    {
        $this->sefinAutoriza();
        $this->clinicaA->opSimpNac = 2;
        $this->clinicaA->aliquotaConfirmada = false;

        $nota = $this->emissao()->emitir($this->emissao()->prepararNota($this->faturavelDe($this->clinicaA)));

        $this->assertSame(NotaFiscal::STATUS_AUTORIZADA, $nota->status);
    }

    #[Test]
    public function a_falha_5xx_registra_o_trecho_da_resposta(): void
    {
        Http::fake(['*/nfse' => Http::response('Servico temporariamente indisponivel', 503)]);

        $nota = $this->emissao()->prepararNota($this->faturavelDe($this->clinicaA));

        try {
            $this->emissao()->emitir($nota);
            $this->fail('A falha técnica deveria ser lançada.');
        } catch (NfseException $e) {
            $this->assertStringContainsString('respondeu 503', $e->getMessage());
            $this->assertStringContainsString('Resposta: Servico temporariamente indisponivel', $e->getMessage());
        }

        $this->assertSame(NotaFiscal::STATUS_ERRO, $nota->fresh()->status);
    }

    #[Test]
    public function substitui_uma_nota_cancelada_guardando_a_versao_anterior(): void
    {
        $this->sefinAutoriza();

        $faturavel = $this->faturavelDe($this->clinicaA);
        $nota = $this->emissao()->emitir($this->emissao()->prepararNota($faturavel));
        $numeroAnterior = $nota->n_dps;

        $nota->forceFill(['status' => NotaFiscal::STATUS_CANCELADA, 'cancelado_at' => now()])->save();

        // O tomador do faturável de teste vive só em memória; recarregado do
        // banco, ele se perderia.
        $cancelada = $nota->fresh()->setRelation('faturavel', $faturavel);

        $substituta = $this->emissao()->emitirNovamente($cancelada);

        $this->assertSame(NotaFiscal::STATUS_AUTORIZADA, $substituta->status);
        $this->assertNotSame($numeroAnterior, $substituta->n_dps);
        $this->assertCount(1, $substituta->versoes_anteriores);
        $this->assertSame($numeroAnterior, $substituta->versoes_anteriores[0]['n_dps']);
        $this->assertSame(1, NotaFiscal::query()->count());
    }

    #[Test]
    public function nao_emite_para_faturavel_sem_emitente_cadastrado(): void
    {
        Http::fake();

        $nota = $this->emissao()->prepararNota(FaturavelDeTeste::elegivel());

        // Sem emitente não há nem como reservar número: o host decide quando
        // oferecer a emissão. A lib só não deixa o caso sumir.
        $this->assertSame(NotaFiscal::STATUS_INAPTA, $nota->status);
        $this->assertStringContainsString('sem emitente', (string) $nota->erro_mensagem);
        Http::assertNothingSent();
    }

    #[Test]
    public function as_consultas_vao_para_o_ambiente_do_emitente(): void
    {
        $this->clinicaB->ambiente = 1;
        $this->sefinAutoriza();

        $this->emissao()->emitir($this->emissao()->prepararNota($this->faturavelDe($this->clinicaB)));

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://sefin.nfse.gov.br/SefinNacional/nfse'));
    }
}
