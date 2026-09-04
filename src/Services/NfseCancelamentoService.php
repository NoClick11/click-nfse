<?php

namespace NfseNacional\Services;

use NfseNacional\Exceptions\NfseException;
use NfseNacional\Exceptions\NfseRejeicaoException;
use NfseNacional\Gateways\NfseNacionalGateway;
use NfseNacional\Jobs\AcompanharAnaliseFiscalNfseJob;
use NfseNacional\Models\NotaFiscal;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cancela uma NFS-e já autorizada.
 *
 * O caminho normal é o evento 101101, aceito dentro do prazo definido pelo
 * município. Passado esse prazo, o cancelamento direto é recusado e só resta
 * pedir análise fiscal (evento 101103), cujo desfecho vem depois como evento
 * 105104 (deferido) ou 105105 (indeferido).
 */
class NfseCancelamentoService
{
    /**
     * Códigos de rejeição que indicam prazo de cancelamento esgotado.
     *
     * A lista é configurável porque a Sefin não publica um código único para
     * esse cenário. Diante de um erro fora da lista o sistema **não** escalona
     * sozinho: abrir pedido de análise fiscal indevido cria trabalho para a
     * fiscalização municipal e para a contabilidade.
     *
     * @return array<int, string>
     */
    private function codigosPrazoExpirado(): array
    {
        return (array) config('nfse.cancelamento.codigos_prazo_expirado', []);
    }

    public function __construct(
        private NfseNacionalGateway $gateway,
        private EventoXmlBuilder $builder,
        private XmlDSigSigner $signer,
    ) {}

    /**
     * Cancela a nota, escalonando para análise fiscal se o prazo já passou.
     */
    public function cancelar(NotaFiscal $nota, string $codigoMotivo, string $descricaoMotivo): NotaFiscal
    {
        if ($nota->status === NotaFiscal::STATUS_CANCELADA) {
            return $nota;
        }

        if (! $nota->estaAutorizada()) {
            throw new NfseException(
                "Nota {$nota->id} está com status {$nota->status} e não pode ser cancelada na Sefin."
            );
        }

        $xml = $this->builder->cancelamento($nota, $codigoMotivo, $descricaoMotivo);

        $nota->forceFill([
            'cancelamento_tipo_evento' => NotaFiscal::EVENTO_CANCELAMENTO,
            'cancelamento_n_ped' => $nota->cancelamento_n_ped ?? 1,
            'cancelamento_motivo_codigo' => $codigoMotivo,
            'cancelamento_motivo' => $descricaoMotivo,
            'cancelamento_status' => NotaFiscal::CANC_SOLICITADO,
        ])->save();

        $resposta = $this->enviar($nota, $xml);

        if ($resposta->successful()) {
            return $this->registrarCancelamento($nota, $resposta);
        }

        if ($this->indicaPrazoExpirado($resposta)) {
            Log::warning('NFS-e: prazo de cancelamento direto expirado, solicitando análise fiscal', [
                'nota_id' => $nota->id,
                'erros' => $resposta->json('erros'),
            ]);

            return $this->solicitarAnaliseFiscal($nota, $codigoMotivo, $descricaoMotivo);
        }

        return $this->registrarFalhaCancelamento($nota, $resposta);
    }

    /**
     * Evento 101103: pede à fiscalização municipal autorização para cancelar.
     */
    public function solicitarAnaliseFiscal(NotaFiscal $nota, string $codigoMotivo, string $descricaoMotivo): NotaFiscal
    {
        $xml = $this->builder->solicitacaoAnaliseFiscal($nota, $codigoMotivo, $descricaoMotivo);

        $nota->forceFill([
            'cancelamento_tipo_evento' => NotaFiscal::EVENTO_SOLICITACAO_ANALISE_FISCAL,
            'cancelamento_motivo_codigo' => $codigoMotivo,
            'cancelamento_motivo' => $descricaoMotivo,
        ])->save();

        $resposta = $this->enviar($nota, $xml);

        if (! $resposta->successful()) {
            return $this->registrarFalhaCancelamento($nota, $resposta);
        }

        $nota->forceFill([
            'cancelamento_status' => NotaFiscal::CANC_ANALISE_SOLICITADA,
            'cancelamento_xml' => $xml,
            'cancelamento_retorno_xml' => $this->extrairXmlEvento($resposta),
            'cancelamento_erros' => null,
        ])->save();

        Log::info('NFS-e: análise fiscal de cancelamento solicitada', [
            'nota_id' => $nota->id,
            'chave_acesso' => $nota->chave_acesso,
        ]);

        // A fiscalização responde de forma assíncrona; o acompanhamento fica a
        // cargo do job, que se reagenda até haver decisão.
        AcompanharAnaliseFiscalNfseJob::dispatch($nota)->delay(now()->addHours(12));

        return $nota;
    }

    /**
     * Verifica se a fiscalização já deferiu ou indeferiu o pedido.
     *
     * Enquanto nenhum dos dois eventos existir, a nota segue válida e o
     * acompanhamento continua.
     */
    public function consultarResultadoAnalise(NotaFiscal $nota): NotaFiscal
    {
        if ($nota->cancelamento_status !== NotaFiscal::CANC_ANALISE_SOLICITADA) {
            return $nota;
        }

        $deferido = $this->gateway->consultarEvento(
            $nota->chave_acesso,
            NotaFiscal::EVENTO_CANCELAMENTO_DEFERIDO,
            $nota->cancelamento_n_ped ?? 1,
        );

        if ($deferido->successful()) {
            $nota->forceFill([
                'status' => NotaFiscal::STATUS_CANCELADA,
                'cancelamento_status' => NotaFiscal::CANC_DEFERIDO,
                'cancelamento_retorno_xml' => $this->extrairXmlEvento($deferido),
                'cancelado_at' => now(),
            ])->save();

            Log::info('NFS-e: cancelamento deferido pela análise fiscal', ['nota_id' => $nota->id]);

            return $nota;
        }

        $indeferido = $this->gateway->consultarEvento(
            $nota->chave_acesso,
            NotaFiscal::EVENTO_CANCELAMENTO_INDEFERIDO,
            $nota->cancelamento_n_ped ?? 1,
        );

        if ($indeferido->successful()) {
            $nota->forceFill([
                'cancelamento_status' => NotaFiscal::CANC_INDEFERIDO,
                'cancelamento_retorno_xml' => $this->extrairXmlEvento($indeferido),
            ])->save();

            // A nota continua válida e há receita estornada sem documento
            // correspondente — exige decisão contábil, não automação.
            Log::error('NFS-e: cancelamento INDEFERIDO pela análise fiscal', [
                'nota_id' => $nota->id,
                'chave_acesso' => $nota->chave_acesso,
            ]);
        }

        return $nota;
    }

    /**
     * Marca como cancelada apenas no sistema, sem acionar a Sefin.
     *
     * Usado quando o estorno ocorre antes de a nota ter sido autorizada: não
     * há documento fiscal a cancelar, mas o número de DPS reservado continua
     * queimado, porque a sequência não admite reutilização.
     */
    public function cancelarLocalmente(NotaFiscal $nota, string $motivo): NotaFiscal
    {
        $nota->forceFill([
            'status' => NotaFiscal::STATUS_CANCELADA,
            'cancelamento_status' => NotaFiscal::CANC_DEFERIDO,
            'cancelamento_motivo' => $motivo,
            'cancelado_at' => now(),
        ])->save();

        Log::info('NFS-e: nota cancelada localmente (não chegou a ser autorizada)', [
            'nota_id' => $nota->id,
            'motivo' => $motivo,
        ]);

        return $nota;
    }

    private function enviar(NotaFiscal $nota, string $xml): Response
    {
        $assinado = $this->signer->assinar($xml, 'pedRegEvento', 'infPedReg');

        $nota->forceFill(['cancelamento_xml' => $assinado])->save();

        try {
            return $this->gateway->registrarEvento(
                $nota->chave_acesso,
                GzipBase64Codec::codificar($assinado)
            );
        } catch (Throwable $e) {
            $nota->forceFill([
                'cancelamento_status' => NotaFiscal::CANC_ERRO,
                'erro_mensagem' => $e->getMessage(),
            ])->save();

            throw new NfseException('Falha ao enviar o evento de cancelamento: '.$e->getMessage());
        }
    }

    private function registrarCancelamento(NotaFiscal $nota, Response $resposta): NotaFiscal
    {
        $nota->forceFill([
            'status' => NotaFiscal::STATUS_CANCELADA,
            'cancelamento_status' => NotaFiscal::CANC_DEFERIDO,
            'cancelamento_retorno_xml' => $this->extrairXmlEvento($resposta),
            'cancelamento_erros' => null,
            'cancelado_at' => now(),
        ])->save();

        Log::info('NFS-e cancelada', [
            'nota_id' => $nota->id,
            'chave_acesso' => $nota->chave_acesso,
            'motivo' => $nota->cancelamento_motivo_codigo,
        ]);

        return $nota;
    }

    private function registrarFalhaCancelamento(NotaFiscal $nota, Response $resposta): never
    {
        $erros = NfseRejeicaoException::extrairErros($resposta->json() ?? []);
        $excecao = NfseRejeicaoException::apartirDosErros($erros, $resposta->status());

        $nota->forceFill([
            'cancelamento_status' => NotaFiscal::CANC_ERRO,
            'cancelamento_erros' => $erros,
            'erro_mensagem' => $excecao->getMessage(),
        ])->save();

        Log::error('NFS-e: cancelamento recusado pela Sefin', [
            'nota_id' => $nota->id,
            'http' => $resposta->status(),
            'erros' => $erros,
        ]);

        throw $excecao;
    }

    private function indicaPrazoExpirado(Response $resposta): bool
    {
        $codigos = $this->codigosPrazoExpirado();

        if ($codigos === []) {
            return false;
        }

        return collect(NfseRejeicaoException::extrairErros($resposta->json() ?? []))
            ->contains(fn (array $erro) => in_array(
                array_change_key_case($erro)['codigo'] ?? '',
                $codigos,
                true
            ));
    }

    private function extrairXmlEvento(Response $resposta): ?string
    {
        $blob = $resposta->json('eventoXmlGZipB64');

        if (blank($blob)) {
            return null;
        }

        try {
            return GzipBase64Codec::decodificar($blob);
        } catch (NfseException $e) {
            Log::warning('NFS-e: não foi possível descompactar o XML do evento', [
                'erro' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
