<?php

namespace ClickNfse\Services;

use ClickNfse\Contracts\Faturavel;
use ClickNfse\Exceptions\NfseException;
use ClickNfse\Models\NotaFiscal;
use Illuminate\Database\Eloquent\Model;

/**
 * Decide se um faturável deve gerar NFS-e.
 *
 * Concentrar essa decisão num único lugar evita que o webhook, o comando de
 * lote retroativo e a reemissão manual apliquem critérios diferentes — o que,
 * num efeito fiscal irreversível, produziria notas indevidas.
 */
class NfseElegibilidadeService
{
    /**
     * Prefixo do motivo "já existe nota".
     *
     * NfseEmissaoService::prepararNota() distingue este caso dos demais para
     * não registrar uma segunda nota INAPTA sobre um faturável que já tem
     * documento; a constante evita que as duas pontas saiam de sincronia.
     */
    public const MOTIVO_NOTA_EXISTENTE = 'Já existe nota fiscal';

    public function __construct(private Emitentes $emitentes) {}

    public function deveEmitir(Model&Faturavel $faturavel): bool
    {
        return $this->motivoInelegibilidade($faturavel) === null;
    }

    /**
     * Decide se o faturável deve sequer entrar na fila fiscal.
     *
     * É deliberadamente mais permissivo que deveEmitir(): cobre apenas o que
     * torna o faturável irrelevante para o fisco (não pago, estornado, sem
     * valor) e o kill-switch. Impedimentos de negócio — falta de código de
     * serviço ou de documento do tomador — são avaliados depois, dentro de
     * prepararNota(), para que virem uma nota INAPTA visível no painel em vez
     * de o caso desaparecer sem registro.
     */
    public function deveProcessar(Model&Faturavel $faturavel): bool
    {
        if (! config('nfse.emissao.habilitada')) {
            return false;
        }

        if (! $faturavel->nfseEstaPago()) {
            return false;
        }

        if ($faturavel->nfseEstaEstornado() || $faturavel->nfseValorEmCentavos() <= 0) {
            return false;
        }

        return ! $this->jaPossuiNota($faturavel);
    }

    /**
     * Devolve o motivo pelo qual o faturável não gera nota, ou null quando gera.
     *
     * A mensagem é gravada na nota marcada como INAPTA, para que o operador veja
     * por que aquele faturável ficou sem documento fiscal em vez de o caso
     * desaparecer silenciosamente.
     *
     * `$ignorar` permite reavaliar a própria nota INAPTA sem que ela conte como
     * "já existe nota" — o que é o caso quando o cadastro do tomador é corrigido
     * e a emissão manual daquele placeholder é acionada.
     */
    public function motivoInelegibilidade(Model&Faturavel $faturavel, ?NotaFiscal $ignorar = null): ?string
    {
        if (! config('nfse.emissao.habilitada')) {
            return 'Emissão de NFS-e desabilitada na configuração.';
        }

        if (! $faturavel->nfseEstaPago()) {
            return 'Cobrança não confirmada: não representa serviço a tributar.';
        }

        if ($faturavel->nfseEstaEstornado()) {
            return 'Cobrança estornada.';
        }

        if ($faturavel->nfseValorEmCentavos() <= 0) {
            return 'Cobrança sem valor a tributar.';
        }

        if (blank($faturavel->nfseCodigoServico())) {
            return "Não há código de tributação (cTribNac) para {$faturavel->getMorphClass()}.";
        }

        try {
            $cnpj = $this->emitentes->doFaturavel($faturavel)->nfseDadosEmitente()['cnpj'] ?? null;
        } catch (NfseException $e) {
            return $e->getMessage();
        }

        if (blank($cnpj)) {
            return 'CNPJ do emitente não configurado.';
        }

        // Municípios recusam cancelar NFS-e sem tomador identificado (rejeição
        // E0824). Emitir sem o documento do cliente criaria uma nota que não
        // poderia ser anulada num eventual estorno, então é preferível segurar
        // a emissão até o cadastro ser regularizado.
        if (ValidadorDocumento::identificar($faturavel->nfseTomador()?->nfseDocumento()) === null) {
            return 'Tomador sem CPF/CNPJ válido cadastrado: a nota não poderia ser cancelada em caso de estorno.';
        }

        if ($this->jaPossuiNota($faturavel, $ignorar)) {
            return self::MOTIVO_NOTA_EXISTENTE.' para este faturável.';
        }

        return null;
    }

    /**
     * Código de tributação nacional (cTribNac) declarado pelo faturável.
     */
    public function codigoServico(Model&Faturavel $faturavel): ?string
    {
        return $faturavel->nfseCodigoServico();
    }

    private function jaPossuiNota(Model&Faturavel $faturavel, ?NotaFiscal $ignorar = null): bool
    {
        return NotaFiscal::query()
            ->where('faturavel_type', $faturavel->getMorphClass())
            ->where('faturavel_id', $faturavel->getKey())
            ->when($ignorar?->exists, fn ($q) => $q->whereKeyNot($ignorar->getKey()))
            ->exists();
    }
}
