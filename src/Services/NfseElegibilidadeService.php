<?php

namespace NfseNacional\Services;

use NfseNacional\Models\NotaFiscal;
use App\Models\Pagamento;

/**
 * Decide se um pagamento deve gerar NFS-e.
 *
 * Concentrar essa decisão num único lugar evita que o webhook, o comando de
 * lote retroativo e a reemissão manual apliquem critérios diferentes — o que,
 * num efeito fiscal irreversível, produziria notas indevidas.
 */
class NfseElegibilidadeService
{
    public function deveEmitir(Pagamento $pagamento): bool
    {
        return $this->motivoInelegibilidade($pagamento) === null;
    }

    /**
     * Decide se o pagamento deve sequer entrar na fila fiscal.
     *
     * É deliberadamente mais permissivo que deveEmitir(): cobre apenas o que
     * torna o pagamento irrelevante para o fisco (não pago, estornado, sem
     * produto) e o kill-switch. Impedimentos de negócio — falta de código de
     * serviço ou de documento do tomador — são avaliados depois, dentro de
     * prepararNota(), para que virem uma nota INAPTA visível no painel em vez
     * de o caso desaparecer sem registro.
     */
    public function deveProcessar(Pagamento $pagamento): bool
    {
        if (! config('nfse.emissao.habilitada')) {
            return false;
        }

        if (! in_array($pagamento->status, Pagamento::STATUS_PAGOS, true)) {
            return false;
        }

        if ((bool) $pagamento->estornado || (int) $pagamento->valor <= 0) {
            return false;
        }

        if (blank($pagamento->payable_type)) {
            return false;
        }

        return ! $this->jaPossuiNota($pagamento);
    }

    /**
     * Devolve o motivo pelo qual o pagamento não gera nota, ou null quando gera.
     *
     * A mensagem é gravada na nota marcada como INAPTA, para que o admin veja
     * no painel por que aquele pagamento ficou sem documento fiscal em vez de
     * o caso desaparecer silenciosamente.
     *
     * `$ignorar` permite reavaliar a própria nota INAPTA sem que ela conte como
     * "já existe nota" — o que é o caso quando o admin corrige o cadastro do
     * tomador e aciona a emissão manual daquele placeholder.
     */
    public function motivoInelegibilidade(Pagamento $pagamento, ?NotaFiscal $ignorar = null): ?string
    {
        if (! config('nfse.emissao.habilitada')) {
            return 'Emissão de NFS-e desabilitada na configuração.';
        }

        if (! in_array($pagamento->status, Pagamento::STATUS_PAGOS, true)) {
            return "Pagamento com status \"{$pagamento->status}\" não representa cobrança confirmada.";
        }

        if ((bool) $pagamento->estornado) {
            return 'Pagamento estornado.';
        }

        if ((int) $pagamento->valor <= 0) {
            return 'Pagamento sem valor a tributar.';
        }

        if (blank($pagamento->payable_type)) {
            return 'Pagamento sem produto associado.';
        }

        if (blank($this->codigoServico($pagamento))) {
            return "Não há código de tributação configurado para {$pagamento->payable_type}.";
        }

        if (blank(config('nfse.emitente.cnpj'))) {
            return 'CNPJ do emitente não configurado.';
        }

        // Salvador recusa cancelar NFS-e sem tomador identificado (rejeição
        // E0824). Emitir sem o documento do cliente criaria uma nota que não
        // poderia ser anulada num eventual estorno, então é preferível segurar
        // a emissão até o cadastro ser regularizado.
        if (ValidadorDocumento::identificar($pagamento->assinante?->user?->detail?->cpf) === null) {
            return 'Tomador sem CPF/CNPJ válido cadastrado: a nota não poderia ser cancelada em caso de estorno.';
        }

        if ($this->jaPossuiNota($pagamento, $ignorar)) {
            return 'Já existe nota fiscal para este pagamento.';
        }

        return null;
    }

    /**
     * Código de tributação nacional (cTribNac) correspondente ao produto.
     */
    public function codigoServico(Pagamento $pagamento): ?string
    {
        $mapa = (array) config('nfse.servicos');

        return $mapa[$pagamento->payable_type] ?? null;
    }

    private function jaPossuiNota(Pagamento $pagamento, ?NotaFiscal $ignorar = null): bool
    {
        return NotaFiscal::query()
            ->where('pagamento_id', $pagamento->id)
            ->when($ignorar?->exists, fn ($q) => $q->whereKeyNot($ignorar->getKey()))
            ->exists();
    }
}
