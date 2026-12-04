<?php

namespace ClickNfse\Tests;

use ClickNfse\ClickNfseServiceProvider;
use DOMDocument;
use LibXMLError;

/**
 * Valida um documento contra o pacote oficial de esquemas XSD.
 *
 * É o teste que mais aproxima a suíte da Sefin sem tocar na rede: erro de
 * ordem, de tamanho ou de tipo é pego aqui, em milissegundos, em vez de custar
 * um número de DPS queimado em produção.
 */
trait ValidaContraSchema
{
    protected function assertValidoContraSchema(string $xml, string $schema): void
    {
        $this->assertSame([], $this->errosContraSchema($xml, $schema), "O documento não valida contra {$schema}.");
    }

    /**
     * Mensagens de erro do validador, sem os falsos positivos conhecidos.
     *
     * @return list<string>
     */
    protected function errosContraSchema(string $xml, string $schema): array
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;

        $this->assertTrue($doc->loadXML($xml), 'O documento gerado não é XML bem formado.');

        $anterior = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $doc->schemaValidate(ClickNfseServiceProvider::caminhoSchemas().'/'.$schema);

        $erros = array_filter(libxml_get_errors(), fn (LibXMLError $erro) => ! $this->ehFalsoPositivo($erro));

        libxml_clear_errors();
        libxml_use_internal_errors($anterior);

        return array_values(array_map(fn (LibXMLError $erro) => trim($erro->message), $erros));
    }

    /**
     * O pacote v1.01 traz TSSerieDPS com o padrão `^0{0,4}\d{1,5}$`. Em XML
     * Schema os padrões já são ancorados e `^`/`$` valem como literais, então
     * a regra só aceitaria a string "^00001$" — e nenhuma série real passa. O
     * validador da Sefin não aplica essa restrição; o erro é falso positivo.
     *
     * Ver resources/schemas/nfse/README.md.
     */
    private function ehFalsoPositivo(LibXMLError $erro): bool
    {
        return str_contains($erro->message, '}serie\'')
            && str_contains($erro->message, '^0{0,4}\\d{1,5}$');
    }
}
