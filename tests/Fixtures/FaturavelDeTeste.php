<?php

namespace ClickNfse\Tests\Fixtures;

use Carbon\CarbonInterface;
use ClickNfse\Contracts\Faturavel;
use ClickNfse\Contracts\Tomador;
use Illuminate\Database\Eloquent\Model;

/**
 * O papel que o host desempenha: um model do domínio dele que implementa
 * Faturavel. Existe só nos testes, com uma tabela própria, para provar que a
 * lib funciona sem conhecer nada das tabelas de quem a instala.
 *
 * @property int $valor_centavos
 * @property string|null $codigo_servico
 * @property string|null $descricao
 * @property string|null $referencia
 * @property bool $pago
 * @property bool $estornado
 */
class FaturavelDeTeste extends Model implements Faturavel
{
    protected $table = 'faturaveis_de_teste';

    protected $guarded = [];

    protected $casts = [
        'valor_centavos' => 'integer',
        'pago' => 'boolean',
        'estornado' => 'boolean',
        'competencia' => 'datetime',
    ];

    public ?Tomador $tomador = null;

    public function nfseValorEmCentavos(): int
    {
        return (int) $this->valor_centavos;
    }

    public function nfseCodigoServico(): ?string
    {
        return $this->codigo_servico;
    }

    public function nfseDescricaoServico(): ?string
    {
        return $this->descricao;
    }

    public function nfseCompetencia(): CarbonInterface
    {
        return $this->competencia ?? $this->freshTimestamp();
    }

    public function nfseReferenciaExterna(): ?string
    {
        return $this->referencia;
    }

    public function nfseTomador(): ?Tomador
    {
        return $this->tomador;
    }

    public function nfseEstaPago(): bool
    {
        return (bool) $this->pago;
    }

    public function nfseEstaEstornado(): bool
    {
        return (bool) $this->estornado;
    }

    /**
     * Instância pronta e elegível; cada teste altera só o que quer negar.
     */
    public static function elegivel(array $atributos = []): self
    {
        $faturavel = static::create(array_merge([
            'valor_centavos' => 25000,
            'codigo_servico' => '010301',
            'descricao' => 'Consultoria em tecnologia da informacao',
            'referencia' => 'CHAR_ABC123',
            'competencia' => now(),
            'pago' => true,
            'estornado' => false,
        ], $atributos));

        $faturavel->tomador = new TomadorDeTeste;

        return $faturavel;
    }
}
