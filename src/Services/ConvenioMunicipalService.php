<?php

namespace NfseNacional\Services;

use NfseNacional\Gateways\NfseNacionalGateway;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Consulta a situação do convênio do município no Sistema Nacional NFS-e.
 *
 * O dado que importa é o `aderenteEmissorNacional`: enquanto ele for 0, o
 * município não autoriza seus contribuintes a emitir pelo Emissor Nacional, e
 * qualquer tentativa de emissão em produção é recusada. Como a Resolução CGSN
 * nº 189/2026 obriga ME/EPP do Simples a usar o Emissor Nacional a partir de
 * 1º/09/2026, essa flag é o gatilho para a virada de ambiente.
 */
class ConvenioMunicipalService
{
    /**
     * A situação muda raramente — é ato cadastral do município — então vale
     * cachear para não pagar uma chamada com mTLS a cada carregamento do painel.
     */
    private const TTL_MINUTOS = 180;

    public function __construct(private CertificadoService $certificado) {}

    /**
     * Situação do convênio no ambiente informado.
     *
     * @return array{
     *     disponivel: bool,
     *     ambiente: int,
     *     aderente_emissor_nacional?: bool,
     *     aderente_ambiente_nacional?: bool,
     *     aderente_man?: bool,
     *     emissao_padrao_rfb?: bool,
     *     erro?: string
     * }
     */
    public function situacao(int $ambiente): array
    {
        return Cache::remember(
            "nfse:convenio:{$ambiente}",
            now()->addMinutes(self::TTL_MINUTOS),
            fn () => $this->consultar($ambiente)
        );
    }

    /**
     * Descarta o cache — usado quando o admin quer conferir na hora.
     */
    public function esquecer(int $ambiente): void
    {
        Cache::forget("nfse:convenio:{$ambiente}");
    }

    /**
     * @return array<string, mixed>
     */
    private function consultar(int $ambiente): array
    {
        try {
            $gateway = new NfseNacionalGateway($this->certificado, $ambiente);
            $resposta = $gateway->consultarConvenio();

            if (! $resposta->successful()) {
                return [
                    'disponivel' => false,
                    'ambiente' => $ambiente,
                    'erro' => 'A consulta ao convênio respondeu '.$resposta->status().'.',
                ];
            }

            $p = $resposta->json('parametrosConvenio') ?? [];

            return [
                'disponivel' => true,
                'ambiente' => $ambiente,
                'aderente_emissor_nacional' => (int) ($p['aderenteEmissorNacional'] ?? 0) === 1,
                'aderente_ambiente_nacional' => (int) ($p['aderenteAmbienteNacional'] ?? 0) === 1,
                'aderente_man' => (int) ($p['aderenteMAN'] ?? 0) === 1,
                'emissao_padrao_rfb' => (int) ($p['situacaoEmissaoPadraoContribuintesRFB'] ?? 0) === 1,
            ];
        } catch (Throwable $e) {
            Log::warning('NFS-e: não foi possível consultar o convênio municipal', [
                'ambiente' => $ambiente,
                'erro' => $e->getMessage(),
            ]);

            return [
                'disponivel' => false,
                'ambiente' => $ambiente,
                'erro' => $e->getMessage(),
            ];
        }
    }
}
