<?php

namespace ClickNfse\Gateways;

use Carbon\CarbonInterface;
use ClickNfse\Services\CertificadoService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente HTTP do Sistema Nacional NFS-e.
 *
 * Cuida apenas do transporte: autenticação mútua TLS, URLs por ambiente e
 * serialização JSON. A montagem e a leitura dos documentos XML ficam nos
 * serviços de ClickNfse\Services.
 *
 * Todas as chamadas exigem certificado ICP-Brasil A1 ou A3 com a extensão
 * "Autenticação Cliente"; sem ele o servidor recusa ainda no handshake TLS.
 */
class NfseNacionalGateway
{
    private int $ambiente;

    private string $urlSefin;

    private string $urlAdn;

    /**
     * @param  string|null  $codigoMunicipio  município do emitente (IBGE), usado nas
     *                                        consultas de parametrização quando a
     *                                        chamada não informa outro
     */
    public function __construct(
        private CertificadoService $certificado,
        ?int $ambiente = null,
        private ?string $codigoMunicipio = null,
    ) {
        $this->ambiente = $ambiente ?? (int) config('nfse.ambiente');
        $this->urlSefin = rtrim((string) config("nfse.urls.{$this->ambiente}"), '/');
        $this->urlAdn = rtrim((string) config("nfse.urls_adn.{$this->ambiente}"), '/');
    }

    public function ambiente(): int
    {
        return $this->ambiente;
    }

    // ─── NFS-e ───────────────────────────────────────────────────

    /**
     * Recepciona a DPS e gera a NFS-e de forma síncrona.
     *
     * @param  string  $dpsXmlGzipB64  DPS assinada, comprimida em GZip e em base64
     */
    public function emitirDps(string $dpsXmlGzipB64): Response
    {
        return $this->cliente()->post($this->urlSefin.'/nfse', [
            'dpsXmlGZipB64' => $dpsXmlGzipB64,
        ]);
    }

    public function consultarNfse(string $chaveAcesso): Response
    {
        return $this->cliente()->get($this->urlSefin.'/nfse/'.$chaveAcesso);
    }

    // ─── DPS ─────────────────────────────────────────────────────

    /**
     * Recupera a chave de acesso da NFS-e a partir do identificador da DPS.
     */
    public function consultarDps(string $idDps): Response
    {
        return $this->cliente()->get($this->urlSefin.'/dps/'.$idDps);
    }

    /**
     * Verifica se já existe NFS-e gerada para uma DPS, sem trazer o corpo.
     *
     * É a checagem que evita emitir duas vezes quando a resposta do envio
     * anterior se perdeu na rede mas a Sefin chegou a processar o documento.
     */
    public function existeNfseParaDps(string $idDps): bool
    {
        return $this->cliente()->head($this->urlSefin.'/dps/'.$idDps)->successful();
    }

    // ─── Eventos ─────────────────────────────────────────────────

    /**
     * Registra um pedido de evento (cancelamento, análise fiscal, etc.).
     *
     * @param  string  $eventoXmlGzipB64  pedido assinado, comprimido e em base64
     */
    public function registrarEvento(string $chaveAcesso, string $eventoXmlGzipB64): Response
    {
        return $this->cliente()->post($this->urlSefin.'/nfse/'.$chaveAcesso.'/eventos', [
            'pedidoRegistroEventoXmlGZipB64' => $eventoXmlGzipB64,
        ]);
    }

    public function consultarEvento(string $chaveAcesso, string $tipoEvento, int $numeroSequencial = 1): Response
    {
        return $this->cliente()->get(
            $this->urlSefin.'/nfse/'.$chaveAcesso.'/eventos/'.$tipoEvento.'/'.$numeroSequencial
        );
    }

    // ─── Parametrização municipal (ADN) ──────────────────────────

    /**
     * Alíquota do ISSQN parametrizada pelo município para um serviço.
     *
     * O valor não é enviado na DPS no nosso cenário (ver DpsXmlBuilder), mas a
     * consulta serve para conferir se o código de serviço está parametrizado e
     * tributável no município, além de ser o teste mais simples do mTLS.
     *
     * O código do serviço é informado no formato "00.00.00.000".
     */
    public function consultarAliquota(string $codigoServico, CarbonInterface $competencia, ?string $codigoMunicipio = null): Response
    {
        $municipio = $codigoMunicipio ?? $this->codigoMunicipioPadrao();

        return $this->cliente()->get(sprintf(
            '%s/parametrizacao/%s/%s/%s/aliquota',
            $this->urlAdn,
            $municipio,
            $this->formatarCodigoServico($codigoServico),
            $competencia->format('Y-m-d\TH:i:s\Z'),
        ));
    }

    /**
     * Histórico de alíquotas do serviço, sem recorte por competência.
     */
    public function consultarHistoricoAliquotas(string $codigoServico, ?string $codigoMunicipio = null): Response
    {
        $municipio = $codigoMunicipio ?? $this->codigoMunicipioPadrao();

        return $this->cliente()->get(sprintf(
            '%s/parametrizacao/%s/%s/historicoaliquotas',
            $this->urlAdn,
            $municipio,
            $this->formatarCodigoServico($codigoServico),
        ));
    }

    /**
     * Parâmetros do convênio do município (situação, prazos, regras locais).
     */
    public function consultarConvenio(?string $codigoMunicipio = null): Response
    {
        $municipio = $codigoMunicipio ?? $this->codigoMunicipioPadrao();

        return $this->cliente()->get($this->urlAdn.'/parametrizacao/'.$municipio.'/convenio');
    }

    private function codigoMunicipioPadrao(): string
    {
        return $this->codigoMunicipio ?? (string) config('nfse.emitente.cod_municipio');
    }

    /**
     * A API de parametrização exige o código de serviço pontuado
     * ("01.03.01.000"), enquanto a DPS usa o cTribNac corrido ("010301").
     */
    private function formatarCodigoServico(string $codigo): string
    {
        if (str_contains($codigo, '.')) {
            return $codigo;
        }

        $digitos = preg_replace('/\D/', '', $codigo) ?? '';
        $digitos = str_pad($digitos, 9, '0', STR_PAD_RIGHT);

        return sprintf(
            '%s.%s.%s.%s',
            substr($digitos, 0, 2),
            substr($digitos, 2, 2),
            substr($digitos, 4, 2),
            substr($digitos, 6, 3),
        );
    }

    /**
     * Requisição base com o certificado cliente aplicado.
     *
     * O Guzzle não lê PKCS#12, por isso o par é entregue como arquivos PEM
     * materializados pelo CertificadoService.
     */
    private function cliente(): PendingRequest
    {
        [$certPem, $chavePem] = $this->certificado->caminhosMtls();

        return Http::withOptions([
            'cert' => $certPem,
            'ssl_key' => $chavePem,
            'verify' => true,
        ])
            ->timeout(60)
            ->connectTimeout(15)
            ->acceptJson()
            ->asJson();
    }
}
