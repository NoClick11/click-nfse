<?php

namespace ClickNfse\Services;

use ClickNfse\Exceptions\NfseException;
use DOMDocument;
use DOMElement;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use Throwable;

/**
 * Assina documentos fiscais no padrão XMLDSIG exigido pela NFS-e Nacional.
 *
 * Os parâmetros abaixo vêm do Manual Integrado do Sistema Nacional NFS-e e não
 * são negociáveis: assinatura envelopada, canonicalização C14N inclusiva,
 * RSA-SHA1 para a assinatura, SHA1 para o digest e apenas o certificado do
 * titular no KeyInfo (EndCertOnly).
 *
 * O SHA-1 é criptograficamente fraco, mas é o que o padrão nacional determina —
 * não há alternativa aceita pela Sefin.
 */
class XmlDSigSigner
{
    public function __construct(private CertificadoService $certificado) {}

    /**
     * Assina o documento e devolve o XML final serializado.
     *
     * O retorno é a única representação que pode ser transmitida: reserializar
     * o DOM depois de assinar (ou reindentar o XML) altera a canonicalização e
     * invalida a assinatura, que é a causa mais comum da rejeição E0714.
     *
     * @param  string  $tagRaiz  elemento que recebe a assinatura (ex.: DPS)
     * @param  string  $tagAssinada  elemento que carrega o atributo Id (ex.: infDPS)
     */
    public function assinar(string $xml, string $tagRaiz, string $tagAssinada): string
    {
        $doc = new DOMDocument;
        // Sem estas duas linhas o DOM reformata o documento e o digest passa a
        // ser calculado sobre um conteúdo diferente do que será enviado.
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;

        // O @ é necessário: sob o handler de erros do Laravel o warning do
        // libxml vira ErrorException antes de loadXML() devolver false, e
        // quem chama receberia essa exceção genérica em vez da nossa.
        if (! @$doc->loadXML($xml)) {
            throw new NfseException('XML inválido: não foi possível carregar o documento para assinatura.');
        }

        $raiz = $this->localizar($doc, $tagRaiz);
        $assinado = $this->localizar($doc, $tagAssinada);

        if (! $assinado->hasAttribute('Id')) {
            throw new NfseException("O elemento <{$tagAssinada}> não possui o atributo Id exigido pela assinatura.");
        }

        // Prefixo vazio: o schema da NFS-e espera <Signature> no namespace
        // default do XMLDSIG, e não o <ds:Signature> que a biblioteca usa por padrão.
        $assinatura = new XMLSecurityDSig('');
        $assinatura->setCanonicalMethod(XMLSecurityDSig::C14N);

        // force_uri + id_name garantem que a URI da Reference aponte para o Id
        // que nós geramos. Sem isso a biblioteca cria um identificador próprio
        // e a chave de acesso deixa de bater com o corpo do documento (E0004).
        $assinatura->addReference(
            $assinado,
            XMLSecurityDSig::SHA1,
            [
                'http://www.w3.org/2000/09/xmldsig#enveloped-signature',
                XMLSecurityDSig::C14N,
            ],
            [
                'force_uri' => true,
                'id_name' => 'Id',
                'overwrite' => false,
            ]
        );

        $chave = new XMLSecurityKey(XMLSecurityKey::RSA_SHA1, ['type' => 'private']);
        $chave->loadKey($this->certificado->chavePrivadaPem(), false);

        $assinatura->sign($chave);

        // EndCertOnly: apenas o certificado do titular, sem issuerSerial nem
        // subjectName no KeyInfo.
        $assinatura->add509Cert($this->certificado->certificadoPem(), true, false);

        $assinatura->insertSignature($raiz);

        $resultado = $doc->saveXML();

        if ($resultado === false) {
            throw new NfseException('Não foi possível serializar o documento assinado.');
        }

        return $resultado;
    }

    /**
     * Confere a assinatura de um documento já assinado.
     *
     * Usado nos testes de homologação e no diagnóstico de rejeições: se falhar
     * aqui, o problema é local e não adianta enviar à Sefin.
     */
    public function verificar(string $xml): bool
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;

        if (! @$doc->loadXML($xml)) {
            return false;
        }

        $assinatura = new XMLSecurityDSig('');

        if ($assinatura->locateSignature($doc) === null) {
            return false;
        }

        try {
            $assinatura->canonicalizeSignedInfo();

            // A biblioteca sinaliza documento adulterado lançando exceção, e
            // não devolvendo false — aqui isso é um resultado esperado.
            $assinatura->validateReference();

            $chave = new XMLSecurityKey(XMLSecurityKey::RSA_SHA1, ['type' => 'public']);
            $chave->loadKey($this->certificado->certificadoPem(), false, true);

            return $assinatura->verify($chave) === 1;
        } catch (Throwable) {
            return false;
        }
    }

    private function localizar(DOMDocument $doc, string $tag): DOMElement
    {
        $elementos = $doc->getElementsByTagNameNS(DpsXmlBuilder::NAMESPACE_NFSE, $tag);

        $elemento = $elementos->item(0);

        if (! $elemento instanceof DOMElement) {
            throw new NfseException("Elemento <{$tag}> não encontrado no documento a assinar.");
        }

        return $elemento;
    }
}
