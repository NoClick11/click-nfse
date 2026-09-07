<?php

namespace ClickNfse\Tests\Unit;

use ClickNfse\Services\ValidadorDocumento;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ValidadorDocumentoTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function cpfsValidos(): array
    {
        return [
            'sem máscara' => ['52998224725'],
            'com máscara' => ['529.982.247-25'],
            'com dígito verificador zero' => ['11144477735'],
        ];
    }

    #[Test]
    #[DataProvider('cpfsValidos')]
    public function aceita_cpf_valido(string $cpf): void
    {
        $this->assertTrue(ValidadorDocumento::cpfValido($cpf));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function cpfsInvalidos(): array
    {
        return [
            'dígito verificador errado' => ['52998224724'],
            'curto' => ['5299822472'],
            'longo' => ['529982247250'],
            'vazio' => [''],
            // Sequências repetidas passam no cálculo do dígito verificador e
            // são rejeitadas por regra explícita — 111.111.111-11 é o exemplo
            // clássico que vaza em cadastro sem validação.
            'todos os dígitos iguais' => ['11111111111'],
            'só letras' => ['abcdefghijk'],
        ];
    }

    #[Test]
    #[DataProvider('cpfsInvalidos')]
    public function recusa_cpf_invalido(string $cpf): void
    {
        $this->assertFalse(ValidadorDocumento::cpfValido($cpf));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function cnpjsValidos(): array
    {
        return [
            'sem máscara' => ['11222333000181'],
            'com máscara' => ['11.222.333/0001-81'],
        ];
    }

    #[Test]
    #[DataProvider('cnpjsValidos')]
    public function aceita_cnpj_valido(string $cnpj): void
    {
        $this->assertTrue(ValidadorDocumento::cnpjValido($cnpj));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function cnpjsInvalidos(): array
    {
        return [
            'dígito verificador errado' => ['11222333000182'],
            'curto' => ['1122233300018'],
            'todos os dígitos iguais' => ['00000000000000'],
            'vazio' => [''],
        ];
    }

    #[Test]
    #[DataProvider('cnpjsInvalidos')]
    public function recusa_cnpj_invalido(string $cnpj): void
    {
        $this->assertFalse(ValidadorDocumento::cnpjValido($cnpj));
    }

    #[Test]
    public function identifica_o_tipo_e_devolve_apenas_os_digitos(): void
    {
        $this->assertSame(
            ['tipo' => ValidadorDocumento::TIPO_CPF, 'numero' => '52998224725'],
            ValidadorDocumento::identificar('529.982.247-25')
        );

        $this->assertSame(
            ['tipo' => ValidadorDocumento::TIPO_CNPJ, 'numero' => '11222333000181'],
            ValidadorDocumento::identificar('11.222.333/0001-81')
        );
    }

    #[Test]
    public function devolve_null_para_documento_ausente_ou_invalido(): void
    {
        // O null aqui é o que segura a emissão em NfseElegibilidadeService:
        // sem tomador identificado a nota não poderia ser cancelada (E0824).
        $this->assertNull(ValidadorDocumento::identificar(null));
        $this->assertNull(ValidadorDocumento::identificar(''));
        $this->assertNull(ValidadorDocumento::identificar('52998224724'));
        // 12 dígitos não é nem CPF nem CNPJ.
        $this->assertNull(ValidadorDocumento::identificar('112223330001'));
    }
}
