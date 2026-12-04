<?php

namespace ClickNfse\Contracts;

/**
 * Quem emite a NFS-e: o prestador do serviço.
 *
 * Num sistema com um único CNPJ emissor, o emitente vem do config
 * (ClickNfse\Emitentes\EmitenteDoConfig). Num sistema com vários emissores —
 * cada cliente do seu SaaS com o próprio CNPJ e certificado —, implemente esta
 * interface no model que guarda o cadastro fiscal e registre um
 * ResolvedorDeEmitente que o encontre.
 *
 * Os formatos devolvidos são os mesmos dos blocos `nfse.emitente` e
 * `nfse.regime` do config, de propósito: o que entra na DPS não depende de
 * onde o dado veio.
 */
interface Emitente
{
    /**
     * Identificador estável do emitente, até 64 caracteres (ex.: "clinica:42").
     *
     * É gravado em cada nota e separa a numeração das DPS: dois emitentes nunca
     * compartilham sequência. Não mude a chave de um emitente que já emitiu.
     */
    public function nfseChaveEmitente(): string;

    /**
     * 1 = produção, 2 = produção restrita (homologação).
     */
    public function nfseAmbiente(): int;

    /**
     * Série da DPS, até 5 dígitos.
     */
    public function nfseSerie(): string;

    /**
     * @return array{
     *     cnpj: ?string,
     *     inscricao_municipal: ?string,
     *     enviar_im_na_dps: bool,
     *     razao_social: ?string,
     *     cod_municipio: ?string,
     *     endereco: array{logradouro: ?string, numero: ?string, complemento: ?string, bairro: ?string, cep: ?string, uf: ?string},
     *     fone: ?string,
     *     email: ?string,
     * }
     */
    public function nfseDadosEmitente(): array;

    /**
     * @return array{
     *     op_simp_nac: int,
     *     reg_ap_trib_sn: int,
     *     reg_esp_trib: int,
     *     tp_ret_issqn: int,
     *     p_aliq: string|float|int|null,
     *     p_tot_trib_sn: string|float|int|null,
     * }
     */
    public function nfseRegime(): array;

    /**
     * Conteúdo binário do certificado A1 (PKCS#12, .pfx/.p12), ou null quando
     * o emitente ainda não enviou o certificado.
     */
    public function nfseCertificadoPkcs12(): ?string;

    public function nfseCertificadoSenha(): ?string;

    /**
     * O percentual de tributos do Simples (pTotTribSN) foi confirmado para o
     * mês corrente?
     *
     * A contabilidade reajusta esse percentual todo mês. Enquanto devolver
     * false, a emissão de optante do Simples (opSimpNac = 3) fica em
     * AGUARDANDO_ALIQUOTA, para não sair com a alíquota do mês anterior. Para
     * os demais regimes o valor é ignorado.
     */
    public function nfseAliquotaDoMesConfirmada(): bool;
}
