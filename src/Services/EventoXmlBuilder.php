<?php

namespace NfseNacional\Services;

use NfseNacional\Exceptions\NfseException;
use NfseNacional\Models\NotaFiscal;
use DOMDocument;

/**
 * Monta os pedidos de registro de evento vinculados a uma NFS-e.
 *
 * Cobre o cancelamento direto (101101) e, para quando o prazo municipal de
 * cancelamento já tiver expirado, a solicitação de análise fiscal (101103).
 */
class EventoXmlBuilder extends XmlNfseBuilder
{
    /**
     * Descrições fixadas por enumeração no schema — qualquer outro texto
     * invalida o documento.
     */
    private const DESCRICAO_CANCELAMENTO = 'Cancelamento de NFS-e';

    private const DESCRICAO_ANALISE_FISCAL = 'Solicitacao de Analise Fiscal para Cancelamento de NFS-e';

    /**
     * O campo de justificativa (TSMotivo) exige no mínimo 15 caracteres.
     */
    private const TAMANHO_MINIMO_MOTIVO = 15;

    private const TAMANHO_MAXIMO_MOTIVO = 255;

    /**
     * Evento 101101 — cancelamento dentro do prazo.
     */
    public function cancelamento(NotaFiscal $nota, string $codigoMotivo, string $descricaoMotivo): string
    {
        return $this->construir(
            $nota,
            NotaFiscal::EVENTO_CANCELAMENTO,
            self::DESCRICAO_CANCELAMENTO,
            $codigoMotivo,
            $descricaoMotivo,
        );
    }

    /**
     * Evento 101103 — pedido de análise fiscal, usado quando o cancelamento
     * direto já não é aceito por decurso de prazo.
     */
    public function solicitacaoAnaliseFiscal(NotaFiscal $nota, string $codigoMotivo, string $descricaoMotivo): string
    {
        return $this->construir(
            $nota,
            NotaFiscal::EVENTO_SOLICITACAO_ANALISE_FISCAL,
            self::DESCRICAO_ANALISE_FISCAL,
            $codigoMotivo,
            $descricaoMotivo,
        );
    }

    private function construir(
        NotaFiscal $nota,
        string $tipoEvento,
        string $descricaoEvento,
        string $codigoMotivo,
        string $descricaoMotivo,
    ): string {
        if (blank($nota->chave_acesso)) {
            throw new NfseException(
                "Nota {$nota->id} não possui chave de acesso; não há documento a eventar."
            );
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;

        $raiz = $doc->createElementNS(self::NAMESPACE_NFSE, 'pedRegEvento');
        $raiz->setAttribute('versao', self::VERSAO_LEIAUTE);
        $doc->appendChild($raiz);

        $infPedReg = $doc->createElement('infPedReg');
        $infPedReg->setAttribute('Id', DpsIdGenerator::paraPedidoRegistroEvento(
            $nota->chave_acesso,
            $tipoEvento,
        ));
        $raiz->appendChild($infPedReg);

        // Ordem conforme o xs:sequence de TCInfPedReg. O nPedRegEvento não
        // integra o pedido: ele existe apenas no evento devolvido pela Sefin.
        $this->texto($infPedReg, 'tpAmb', (string) $nota->ambiente);
        $this->texto($infPedReg, 'verAplic', $this->versaoAplicativo());
        $this->texto($infPedReg, 'dhEvento', $this->dataHora(now()));
        $this->texto($infPedReg, 'CNPJAutor', $this->digitos(
            (string) config('nfse.emitente.cnpj')
        ));
        $this->texto($infPedReg, 'chNFSe', $nota->chave_acesso);

        $evento = $this->filho($infPedReg, 'e'.$tipoEvento);
        $this->texto($evento, 'xDesc', $descricaoEvento);
        $this->texto($evento, 'cMotivo', $codigoMotivo);
        $this->texto($evento, 'xMotivo', $this->normalizarMotivo($descricaoMotivo));

        return $doc->saveXML();
    }

    /**
     * Ajusta a justificativa aos limites do schema.
     *
     * O mínimo de 15 caracteres do TSMotivo invalidaria o documento inteiro
     * por uma justificativa lacônica, então textos curtos são complementados
     * em vez de derrubar o cancelamento.
     */
    private function normalizarMotivo(string $motivo): string
    {
        $texto = trim($motivo);

        if (mb_strlen($texto) < self::TAMANHO_MINIMO_MOTIVO) {
            $texto = trim($texto.' (registrado automaticamente pelo sistema)');
        }

        return $this->limitar($texto, self::TAMANHO_MAXIMO_MOTIVO);
    }
}
