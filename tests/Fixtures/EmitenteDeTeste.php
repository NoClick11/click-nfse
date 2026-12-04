<?php

namespace ClickNfse\Tests\Fixtures;

use ClickNfse\Contracts\Emitente;

/**
 * Emitente fora do config, no papel do cadastro fiscal que um host com vários
 * CNPJs guarda no próprio banco.
 */
class EmitenteDeTeste implements Emitente
{
    public function __construct(
        public string $chave,
        public string $cnpj,
        public string $pkcs12,
        public string $senha = CertificadoDeTeste::SENHA,
        public int $ambiente = 2,
        public string $serie = '00001',
        public string $codMunicipio = '2927408',
        public int $opSimpNac = 3,
        public string $percentualTributos = '6.00',
        public bool $aliquotaConfirmada = true,
    ) {}

    public function nfseChaveEmitente(): string
    {
        return $this->chave;
    }

    public function nfseAmbiente(): int
    {
        return $this->ambiente;
    }

    public function nfseSerie(): string
    {
        return $this->serie;
    }

    public function nfseDadosEmitente(): array
    {
        return [
            'cnpj' => $this->cnpj,
            'inscricao_municipal' => null,
            'enviar_im_na_dps' => false,
            'razao_social' => 'Clinica '.$this->chave,
            'cod_municipio' => $this->codMunicipio,
            'endereco' => ['logradouro' => null, 'numero' => null, 'complemento' => null, 'bairro' => null, 'cep' => null, 'uf' => null],
            'fone' => null,
            'email' => null,
        ];
    }

    public function nfseRegime(): array
    {
        return [
            'op_simp_nac' => $this->opSimpNac,
            'reg_ap_trib_sn' => 1,
            'reg_esp_trib' => 0,
            'tp_ret_issqn' => 1,
            'p_aliq' => null,
            'p_tot_trib_sn' => $this->percentualTributos,
        ];
    }

    public function nfseCertificadoPkcs12(): ?string
    {
        return $this->pkcs12;
    }

    public function nfseCertificadoSenha(): ?string
    {
        return $this->senha;
    }

    public function nfseAliquotaDoMesConfirmada(): bool
    {
        return $this->aliquotaConfirmada;
    }
}
