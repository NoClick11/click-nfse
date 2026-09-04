<?php

namespace NfseNacional\Services;

use NfseNacional\Exceptions\NfseException;

/**
 * Monta os identificadores da DPS e dos eventos de NFS-e.
 *
 * A concatenação errada destes campos é a falha de integração mais comum no
 * padrão nacional (rejeições E0004 e E1263), porque o identificador precisa
 * reproduzir exatamente os valores enviados no corpo do documento. Por isso
 * cada método valida o resultado contra o padrão do schema antes de devolver.
 */
final class DpsIdGenerator
{
    /**
     * Atenção à ordem: no leiaute nacional 1 é CPF e 2 é CNPJ, ao contrário
     * do que a intuição sugere.
     */
    public const TIPO_INSCRICAO_CPF = '1';

    public const TIPO_INSCRICAO_CNPJ = '2';

    /**
     * "DPS" + Cód.Mun (7) + Tipo Insc. Federal (1) + Inscrição Federal (14)
     *       + Série (5) + Núm. DPS (15) = 45 posições.
     */
    public static function paraDps(
        string $codigoMunicipio,
        string $tipoInscricao,
        string $inscricaoFederal,
        string $serie,
        int $numeroDps,
    ): string {
        $id = 'DPS'
            .self::somenteDigitos($codigoMunicipio, 7)
            .self::somenteDigitos($tipoInscricao, 1)
            .self::somenteDigitos($inscricaoFederal, 14)
            .self::somenteDigitos($serie, 5)
            .self::somenteDigitos((string) $numeroDps, 15);

        return self::validar($id, '/^DPS[0-9]{42}$/', 'DPS');
    }

    /**
     * Identificador do **pedido** de registro de evento — o documento que nós
     * enviamos.
     *
     * "PRE" + Chave de acesso (50) + Tipo do evento (6) = 59 posições.
     *
     * Atenção: a documentação textual do schema afirma que o número do pedido
     * (nPedRegEvento) também entra na concatenação, mas o padrão exigido é
     * PRE[0-9]{56}, ou seja, apenas chave e tipo. Incluir o número produz a
     * rejeição E1235 ("Falha no esquema XML do DF-e").
     *
     * Não confundir com o identificador do evento já registrado, que usa o
     * prefixo "EVT", inclui o número do pedido e é gerado pela Sefin.
     */
    public static function paraPedidoRegistroEvento(
        string $chaveAcesso,
        string $tipoEvento,
    ): string {
        $id = 'PRE'
            .self::somenteDigitos($chaveAcesso, 50)
            .self::somenteDigitos($tipoEvento, 6);

        return self::validar($id, '/^PRE[0-9]{56}$/', 'pedido de registro de evento');
    }

    /**
     * Identificador do evento registrado, atribuído pela Sefin.
     *
     * "EVT" + Chave de acesso (50) + Tipo do evento (6)
     *       + Nº do pedido de registro (3) = 62 posições.
     */
    public static function paraEvento(
        string $chaveAcesso,
        string $tipoEvento,
        int $numeroPedidoRegistro,
    ): string {
        $id = 'EVT'
            .self::somenteDigitos($chaveAcesso, 50)
            .self::somenteDigitos($tipoEvento, 6)
            .self::somenteDigitos((string) $numeroPedidoRegistro, 3);

        return self::validar($id, '/^EVT[0-9]{59}$/', 'evento');
    }

    /**
     * Remove máscaras e completa com zeros à esquerda até o tamanho exigido.
     * CPF (11 dígitos) ocupa o mesmo campo de 14 do CNPJ, preenchido com zeros.
     */
    private static function somenteDigitos(string $valor, int $tamanho): string
    {
        $digitos = preg_replace('/\D/', '', $valor) ?? '';

        if (strlen($digitos) > $tamanho) {
            throw new NfseException(
                "Valor \"{$valor}\" excede as {$tamanho} posições previstas no identificador."
            );
        }

        return str_pad($digitos, $tamanho, '0', STR_PAD_LEFT);
    }

    private static function validar(string $id, string $padrao, string $rotulo): string
    {
        if (preg_match($padrao, $id) !== 1) {
            throw new NfseException(
                "Identificador de {$rotulo} gerado fora do padrão do schema: {$id}"
            );
        }

        return $id;
    }
}
