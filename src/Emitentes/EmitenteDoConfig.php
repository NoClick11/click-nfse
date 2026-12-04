<?php

namespace ClickNfse\Emitentes;

use ClickNfse\Contracts\Emitente;

/**
 * O emitente único descrito no config (`nfse.emitente`, `nfse.regime`,
 * `nfse.certificado`), para sistemas com um só CNPJ emissor.
 *
 * Lê o config a cada chamada, e não no construtor, para que uma alteração em
 * tempo de execução (como as que os testes fazem) tenha efeito imediato.
 */
class EmitenteDoConfig implements Emitente
{
    public const CHAVE = 'padrao';

    public function nfseChaveEmitente(): string
    {
        return self::CHAVE;
    }

    public function nfseAmbiente(): int
    {
        return (int) config('nfse.ambiente');
    }

    public function nfseSerie(): string
    {
        return (string) config('nfse.emissao.serie');
    }

    public function nfseDadosEmitente(): array
    {
        $emitente = (array) config('nfse.emitente');

        return [
            'cnpj' => $emitente['cnpj'] ?? null,
            'inscricao_municipal' => $emitente['inscricao_municipal'] ?? null,
            'enviar_im_na_dps' => (bool) ($emitente['enviar_im_na_dps'] ?? false),
            'razao_social' => $emitente['razao_social'] ?? null,
            'cod_municipio' => $emitente['cod_municipio'] ?? null,
            'endereco' => [
                'logradouro' => $emitente['endereco']['logradouro'] ?? null,
                'numero' => $emitente['endereco']['numero'] ?? null,
                'complemento' => $emitente['endereco']['complemento'] ?? null,
                'bairro' => $emitente['endereco']['bairro'] ?? null,
                'cep' => $emitente['endereco']['cep'] ?? null,
                'uf' => $emitente['endereco']['uf'] ?? null,
            ],
            'fone' => $emitente['fone'] ?? null,
            'email' => $emitente['email'] ?? null,
        ];
    }

    public function nfseRegime(): array
    {
        $regime = (array) config('nfse.regime');

        return [
            'op_simp_nac' => (int) ($regime['op_simp_nac'] ?? 0),
            'reg_ap_trib_sn' => (int) ($regime['reg_ap_trib_sn'] ?? 0),
            'reg_esp_trib' => (int) ($regime['reg_esp_trib'] ?? 0),
            'tp_ret_issqn' => (int) ($regime['tp_ret_issqn'] ?? 1),
            'p_aliq' => $regime['p_aliq'] ?? null,
            'p_tot_trib_sn' => $regime['p_tot_trib_sn'] ?? null,
        ];
    }

    /**
     * O emitente do config continua usando o CertificadoService ligado ao
     * caminho em `nfse.certificado.path` (ver Emitentes::certificado()); este
     * método serve a quem precisa dos bytes, como a validação de certificado.
     */
    public function nfseCertificadoPkcs12(): ?string
    {
        $caminho = (string) config('nfse.certificado.path');

        if ($caminho === '') {
            return null;
        }

        if (! str_starts_with($caminho, '/') && preg_match('/^[A-Za-z]:[\\\\\/]/', $caminho) !== 1) {
            $caminho = base_path($caminho);
        }

        $conteudo = is_file($caminho) ? file_get_contents($caminho) : false;

        return $conteudo === false ? null : $conteudo;
    }

    public function nfseCertificadoSenha(): ?string
    {
        $senha = config('nfse.certificado.senha');

        return $senha === null ? null : (string) $senha;
    }

    /**
     * Sem cadastro mensal no config: o percentual de `nfse.regime.p_tot_trib_sn`
     * vale até ser trocado. Quem precisar da trava mensal implementa o próprio
     * Emitente.
     */
    public function nfseAliquotaDoMesConfirmada(): bool
    {
        return true;
    }
}
