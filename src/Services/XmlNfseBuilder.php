<?php

namespace ClickNfse\Services;

use Carbon\CarbonInterface;
use DOMElement;

/**
 * Base comum aos construtores de documentos da NFS-e.
 *
 * Os documentos são montados com DOMDocument, e não por concatenação de
 * string, para que o escaping de caracteres como "&" fique a cargo do DOM.
 */
abstract class XmlNfseBuilder
{
    public const NAMESPACE_NFSE = 'http://www.sped.fazenda.gov.br/nfse';

    /**
     * Versão do leiaute declarada nos documentos.
     *
     * O schema aceita 1.00 e 1.01. A 1.01 (fev/2026) é a vigente e acrescenta
     * apenas campos opcionais da Reforma Tributária — os elementos obrigatórios
     * são os mesmos, então a migração não exige mudança na montagem.
     */
    public const VERSAO_LEIAUTE = '1.01';

    /**
     * Fuso usado quando o host não configura `nfse.timezone`.
     *
     * O schema exige offset numérico explícito nos campos de data e hora — o
     * sufixo "Z" é recusado por TSDateTimeUTC.
     */
    public const TIMEZONE_PADRAO = 'America/Bahia';

    /**
     * Fuso em que dhEmi e dCompet são escritos.
     *
     * Os dois precisam sair do mesmo fuso: derivar a competência a partir da
     * data em UTC faz um fato gerador ocorrido de madrugada cair um dia à
     * frente da data de emissão local, e a Sefin rejeita com E0015. Por isso a
     * competência (NfseEmissaoService) consulta este mesmo método.
     */
    public static function timezone(): string
    {
        $configurado = config('nfse.timezone');

        return filled($configurado) ? (string) $configurado : self::TIMEZONE_PADRAO;
    }

    protected function filho(DOMElement $pai, string $nome): DOMElement
    {
        $elemento = $pai->ownerDocument->createElement($nome);
        $pai->appendChild($elemento);

        return $elemento;
    }

    protected function texto(DOMElement $pai, string $nome, string $valor): DOMElement
    {
        $elemento = $pai->ownerDocument->createElement($nome);
        $elemento->appendChild($pai->ownerDocument->createTextNode($valor));
        $pai->appendChild($elemento);

        return $elemento;
    }

    /**
     * Formata um instante no padrão TSDateTimeUTC, recuando-o quando
     * necessário para que nunca fique igual ou posterior ao processamento pela
     * Sefin — a rejeição E0008 ocorre mesmo com os relógios sincronizados
     * quando emissão e processamento caem no mesmo segundo.
     */
    protected function dataHora(CarbonInterface $momento): string
    {
        $limite = now()->subSeconds(
            (int) config('nfse.emissao.margem_dh_emi_segundos')
        );

        $instante = $momento->copy()->greaterThan($limite) ? $limite : $momento->copy();

        return $instante->setTimezone(static::timezone())->format('Y-m-d\TH:i:sP');
    }

    protected function digitos(string $valor): string
    {
        return preg_replace('/\D/', '', $valor) ?? '';
    }

    protected function limitar(string $valor, int $tamanho): string
    {
        return mb_substr(trim($valor), 0, $tamanho);
    }

    protected function versaoAplicativo(): string
    {
        return (string) config('nfse.emissao.ver_aplic');
    }
}
