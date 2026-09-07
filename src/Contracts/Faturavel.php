<?php

namespace ClickNfse\Contracts;

use Carbon\CarbonInterface;

/**
 * O que dá origem a uma NFS-e no seu domínio — um pagamento, uma cobrança,
 * uma ordem de serviço, uma fatura.
 *
 * Implemente esta interface no seu próprio model Eloquent: a nota guarda uma
 * relação polimórfica com ele, de modo que a lib nunca precisa conhecer as
 * suas tabelas.
 *
 *     class Pagamento extends Model implements Faturavel
 *     {
 *         public function nfseValorEmCentavos(): int { return $this->valor; }
 *         // ...
 *     }
 *
 * Os valores devolvidos aqui são congelados na nota no momento da preparação:
 * alterar o model depois não altera um documento já emitido, que é o
 * comportamento correto para efeito fiscal.
 */
interface Faturavel
{
    /**
     * Valor do serviço em centavos. Vira vServ na DPS.
     */
    public function nfseValorEmCentavos(): int;

    /**
     * Código de tributação nacional (cTribNac), no formato corrido de 6
     * dígitos — por exemplo "010301".
     *
     * Devolver null torna o faturável inelegível e a nota é registrada como
     * INAPTA, visível para correção, em vez de desaparecer sem rastro.
     */
    public function nfseCodigoServico(): ?string;

    /**
     * Descrição do serviço prestado (xDescServ), limitada a 2000 caracteres.
     */
    public function nfseDescricaoServico(): ?string;

    /**
     * Momento do fato gerador. Dele saem a competência (dCompet) e a data de
     * emissão (dhEmi), ambas convertidas para o fuso configurado em
     * `nfse.timezone` — o descasamento entre as duas é a rejeição E0015.
     */
    public function nfseCompetencia(): CarbonInterface;

    /**
     * Código interno do contribuinte (cIntContrib): a sua referência para
     * reconciliar nota e cobrança em auditoria. Aceita apenas [a-zA-Z0-9],
     * até 20 posições — a higienização é feita pela lib.
     */
    public function nfseReferenciaExterna(): ?string;

    public function nfseTomador(): ?Tomador;

    /**
     * A cobrança está confirmada? Enquanto false, nada é emitido.
     */
    public function nfseEstaPago(): bool;

    /**
     * Houve estorno? Um faturável estornado não gera nota nova, e a nota
     * existente é candidata a cancelamento.
     */
    public function nfseEstaEstornado(): bool;
}
