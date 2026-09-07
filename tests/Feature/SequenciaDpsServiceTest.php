<?php

namespace ClickNfse\Tests\Feature;

use ClickNfse\Services\SequenciaDpsService;
use ClickNfse\Tests\TestCase;
use ClickNfse\Tests\UsaBancoDeTeste;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class SequenciaDpsServiceTest extends TestCase
{
    use UsaBancoDeTeste;

    private SequenciaDpsService $sequencia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sequencia = new SequenciaDpsService;
    }

    #[Test]
    public function comeca_em_um_e_avanca_de_um_em_um(): void
    {
        $this->assertSame(1, $this->sequencia->proximoNumero(2, '00001'));
        $this->assertSame(2, $this->sequencia->proximoNumero(2, '00001'));
        $this->assertSame(3, $this->sequencia->proximoNumero(2, '00001'));
    }

    #[Test]
    public function cria_a_linha_de_sequencia_na_primeira_chamada(): void
    {
        $this->assertDatabaseCount('nfse_sequencias', 0);

        $this->sequencia->proximoNumero(2, '00001');

        $this->assertDatabaseHas('nfse_sequencias', [
            'ambiente' => 2,
            'serie' => '00001',
            'ultimo_numero' => 1,
        ]);
    }

    #[Test]
    public function conta_separadamente_por_ambiente(): void
    {
        // Homologação e produção são universos distintos: contaminar um com o
        // contador do outro geraria buraco ou colisão de numeração em produção.
        $this->sequencia->proximoNumero(2, '00001');
        $this->sequencia->proximoNumero(2, '00001');

        $this->assertSame(1, $this->sequencia->proximoNumero(1, '00001'));
    }

    #[Test]
    public function conta_separadamente_por_serie(): void
    {
        // A regra E0014 é sobre série + número: séries diferentes podem — e
        // devem — reusar o mesmo número.
        $this->sequencia->proximoNumero(2, '00001');
        $this->sequencia->proximoNumero(2, '00001');

        $this->assertSame(1, $this->sequencia->proximoNumero(2, '00002'));
    }

    #[Test]
    public function nunca_devolve_o_mesmo_numero_duas_vezes(): void
    {
        // A garantia que sustenta tudo: um número reutilizado é rejeição
        // E0014 na melhor hipótese e nota duplicada na pior.
        $numeros = [];

        for ($i = 0; $i < 50; $i++) {
            $numeros[] = $this->sequencia->proximoNumero(2, '00001');
        }

        $this->assertSame($numeros, array_unique($numeros));
        $this->assertSame(range(1, 50), $numeros);
    }

    #[Test]
    public function ultimo_numero_consulta_sem_reservar(): void
    {
        $this->sequencia->proximoNumero(2, '00001');
        $this->sequencia->proximoNumero(2, '00001');

        $this->assertSame(2, $this->sequencia->ultimoNumero(2, '00001'));
        // A consulta não pode ter avançado o contador.
        $this->assertSame(3, $this->sequencia->proximoNumero(2, '00001'));
    }

    #[Test]
    public function ultimo_numero_e_zero_para_serie_ainda_nao_usada(): void
    {
        $this->assertSame(0, $this->sequencia->ultimoNumero(2, '09999'));
        $this->assertDatabaseCount('nfse_sequencias', 0);
    }

    #[Test]
    public function retoma_de_onde_parou_mesmo_com_a_sequencia_avancada_manualmente(): void
    {
        // Cenário real: a sequência local ficou atrás da Sefin (E0014) e foi
        // reposicionada à mão. A alocação seguinte precisa respeitar isso.
        $this->sequencia->proximoNumero(2, '00001');

        DB::table('nfse_sequencias')->where('ambiente', 2)->update(['ultimo_numero' => 500]);

        $this->assertSame(501, $this->sequencia->proximoNumero(2, '00001'));
    }
}
