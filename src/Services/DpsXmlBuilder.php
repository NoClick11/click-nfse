<?php

namespace ClickNfse\Services;

use ClickNfse\Contracts\Emitente;
use ClickNfse\Exceptions\NfseException;
use ClickNfse\Models\NotaFiscal;
use DOMDocument;
use DOMElement;

/**
 * Monta o XML da Declaração de Prestação de Serviços (DPS).
 *
 * O documento é construído com DOMDocument, e não por concatenação de string,
 * para que o escaping de caracteres como "&" em razão social e descrição seja
 * tratado pelo próprio DOM. A ordem dos elementos importa: o schema define
 * xs:sequence, então trocar dois campos de lugar invalida o documento.
 */
class DpsXmlBuilder extends XmlNfseBuilder
{
    /** Emitente da DPS: 1 - Prestador. */
    private const TP_EMIT_PRESTADOR = '1';

    /** Tributação do ISSQN: 1 - Operação tributável. */
    private const TRIB_ISSQN_TRIBUTAVEL = '1';

    /** Finalidade da emissão (NT 009/2026, exigida em infDPS após tpEmit): 0 - NFS-e regular. */
    private const FIN_NFSE_REGULAR = '0';

    /**
     * Devolve o XML da DPS, ainda sem assinatura.
     *
     * Sem emitente informado, usa o da nota (Emitentes::daNota()).
     */
    public function construir(NotaFiscal $nota, ?Emitente $emitente = null): string
    {
        $emitente ??= app(Emitentes::class)->daNota($nota);

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = true;
        $doc->formatOutput = false;

        $dps = $doc->createElementNS(self::NAMESPACE_NFSE, 'DPS');
        $dps->setAttribute('versao', self::VERSAO_LEIAUTE);
        $doc->appendChild($dps);

        $infDPS = $doc->createElement('infDPS');
        $infDPS->setAttribute('Id', $nota->dps_id);
        $dps->appendChild($infDPS);

        // A ordem abaixo reproduz o xs:sequence de TCInfDPS.
        $this->texto($infDPS, 'tpAmb', (string) $nota->ambiente);
        $this->texto($infDPS, 'dhEmi', $this->dataHora($nota->created_at ?? now()));
        $this->texto($infDPS, 'verAplic', $this->versaoAplicativo());
        $this->texto($infDPS, 'serie', $nota->serie);
        $this->texto($infDPS, 'nDPS', (string) $nota->n_dps);
        $this->texto($infDPS, 'dCompet', $nota->competencia->format('Y-m-d'));
        $this->texto($infDPS, 'tpEmit', self::TP_EMIT_PRESTADOR);

        if ($this->deveEnviarFinNfse($nota)) {
            $this->texto($infDPS, 'finNFSe', self::FIN_NFSE_REGULAR);
        }

        $this->texto($infDPS, 'cLocEmi', $this->codigoMunicipioEmitente($emitente));

        $this->adicionarPrestador($infDPS, $emitente);
        $this->adicionarTomador($infDPS, $nota);
        $this->adicionarServico($infDPS, $nota, $emitente);
        $this->adicionarValores($infDPS, $nota, $emitente);

        return $doc->saveXML();
    }

    /**
     * Grupo <prest>: dados fiscais da própria empresa.
     */
    private function adicionarPrestador(DOMElement $infDPS, Emitente $origem): void
    {
        $emitente = $origem->nfseDadosEmitente();
        $prest = $this->filho($infDPS, 'prest');

        $this->texto($prest, 'CNPJ', $this->digitos((string) $emitente['cnpj']));

        // A IM só entra na DPS quando o município já registrou as informações
        // complementares do contribuinte no CNC; caso contrário a Sefin recusa
        // o documento inteiro com E0120.
        if ($emitente['enviar_im_na_dps'] && filled($emitente['inscricao_municipal'])) {
            $this->texto($prest, 'IM', $this->digitos((string) $emitente['inscricao_municipal']));
        }

        if (filled($emitente['razao_social'])) {
            $this->texto($prest, 'xNome', $this->limitar((string) $emitente['razao_social'], 300));
        }

        if (filled($emitente['fone'])) {
            $this->texto($prest, 'fone', $this->digitos((string) $emitente['fone']));
        }

        if (filled($emitente['email'])) {
            $this->texto($prest, 'email', $this->limitar((string) $emitente['email'], 80));
        }

        $regime = $origem->nfseRegime();
        $regTrib = $this->filho($prest, 'regTrib');

        $this->texto($regTrib, 'opSimpNac', (string) $regime['op_simp_nac']);

        // regApTribSN é obrigatório para optante ME/EPP (regra E0166) e
        // proibido para não optante e MEI.
        if ((int) $regime['op_simp_nac'] === 3) {
            $this->texto($regTrib, 'regApTribSN', (string) $regime['reg_ap_trib_sn']);
        }

        $this->texto($regTrib, 'regEspTrib', (string) $regime['reg_esp_trib']);
    }

    /**
     * Grupo <toma>, opcional.
     *
     * O endereço não é informado porque, para os códigos de serviço que
     * emitimos, a incidência do ISSQN ocorre no estabelecimento do prestador —
     * a regra E0234 só exige endereço quando a incidência é no tomador.
     */
    private function adicionarTomador(DOMElement $infDPS, NotaFiscal $nota): void
    {
        if (blank($nota->tomador_documento) || blank($nota->tomador_nome)) {
            return;
        }

        $toma = $this->filho($infDPS, 'toma');

        $this->texto(
            $toma,
            $nota->tomador_tipo_doc === 'CNPJ' ? 'CNPJ' : 'CPF',
            $this->digitos($nota->tomador_documento)
        );

        // xNome é obrigatório dentro do grupo (não tem minOccurs="0").
        $this->texto($toma, 'xNome', $this->limitar($nota->tomador_nome, 300));

        if (filled($nota->tomador_email)) {
            $this->texto($toma, 'email', $this->limitar($nota->tomador_email, 80));
        }
    }

    /**
     * Grupo <serv>: o que foi prestado e onde.
     */
    private function adicionarServico(DOMElement $infDPS, NotaFiscal $nota, Emitente $emitente): void
    {
        $serv = $this->filho($infDPS, 'serv');

        $locPrest = $this->filho($serv, 'locPrest');
        $this->texto($locPrest, 'cLocPrestacao', $this->codigoMunicipioEmitente($emitente));

        $cServ = $this->filho($serv, 'cServ');
        $this->texto($cServ, 'cTribNac', $nota->c_trib_nac);
        $this->texto($cServ, 'xDescServ', $this->limitar($this->descricaoServico($nota), 2000));

        // Código interno do contribuinte: guarda a referência que o host
        // informou, o que facilita reconciliar nota e cobrança em auditoria.
        $referencia = $this->alfanumerico((string) $nota->referencia_externa);

        if ($referencia !== '') {
            $this->texto($cServ, 'cIntContrib', $referencia);
        }
    }

    /**
     * Grupo <valores>: valor do serviço e tributação.
     */
    private function adicionarValores(DOMElement $infDPS, NotaFiscal $nota, Emitente $emitente): void
    {
        $regime = $emitente->nfseRegime();

        $valores = $this->filho($infDPS, 'valores');

        $vServPrest = $this->filho($valores, 'vServPrest');
        $this->texto($vServPrest, 'vServ', $nota->valorServicoFormatado());

        $trib = $this->filho($valores, 'trib');

        $tribMun = $this->filho($trib, 'tribMun');
        $this->texto($tribMun, 'tribISSQN', self::TRIB_ISSQN_TRIBUTAVEL);
        $this->texto($tribMun, 'tpRetISSQN', (string) $regime['tp_ret_issqn']);

        if ($this->deveEnviarAliquota($regime)) {
            $this->texto($tribMun, 'pAliq', number_format((float) $regime['p_aliq'], 2, '.', ''));
        }

        $totTrib = $this->filho($trib, 'totTrib');

        // Optante do Simples Nacional declara o percentual da própria alíquota
        // (pTotTribSN); para esse regime o indicador indTotTrib é recusado pela
        // Sefin com a rejeição E0712.
        if ((int) $regime['op_simp_nac'] === 3) {
            if (blank($regime['p_tot_trib_sn'])) {
                throw new NfseException(
                    'Optante do Simples Nacional precisa informar o percentual total de tributos '
                    .'(pTotTribSN; no emitente do config, NFSE_P_TOT_TRIB_SN). Consulte a contabilidade para a alíquota efetiva vigente.'
                );
            }

            $this->texto($totTrib, 'pTotTribSN', number_format((float) $regime['p_tot_trib_sn'], 2, '.', ''));

            return;
        }

        if (filled($regime['p_tot_trib_sn'])) {
            $this->texto($totTrib, 'pTotTribSN', number_format((float) $regime['p_tot_trib_sn'], 2, '.', ''));

            return;
        }

        // 0 - não declarar estimativa de tributos (Decreto 8.264/2014).
        $this->texto($totTrib, 'indTotTrib', '0');
    }

    /**
     * A alíquota do ISSQN só pode ser informada em cenários específicos.
     *
     * Para optante do Simples Nacional ME/EPP (opSimpNac = 3) apurando pelo SN
     * (regApTribSN = 1) num município ativo, informar a alíquota é proibido
     * quando não há retenção — rejeição E0625. Ela passa a ser obrigatória, com
     * mínimo de 1,8%, apenas quando há retenção pelo tomador ou intermediário
     * (E0621). Com apuração fora do SN e convênio ativo, também é proibida
     * (E0635).
     *
     * Como hoje as vendas não têm retenção, o método devolve false e a Sefin
     * aplica a alíquota parametrizada pelo município.
     *
     * @param  array<string, mixed>  $regime
     */
    private function deveEnviarAliquota(array $regime): bool
    {
        $optanteMeEpp = (int) $regime['op_simp_nac'] === 3;
        $apuraPeloSimples = (int) $regime['reg_ap_trib_sn'] === 1;
        $temRetencao = (int) $regime['tp_ret_issqn'] !== 1;

        return $optanteMeEpp && $apuraPeloSimples && $temRetencao;
    }

    /**
     * A descrição foi congelada na nota quando ela foi preparada; o fallback
     * cobre notas antigas e faturáveis que não informaram texto algum, já que
     * xDescServ é obrigatório no leiaute.
     */
    private function descricaoServico(NotaFiscal $nota): string
    {
        return filled($nota->descricao_servico)
            ? (string) $nota->descricao_servico
            : 'Prestacao de servico';
    }

    /**
     * O finNFSe (NT 009/2026) só existe no leiaute novo. A homologação (produção
     * restrita) já o exige; a produção recusa o elemento (E1235) enquanto não
     * migrar. NFSE_DPS_FIN_NFSE força o envio (true) ou a omissão (false) quando
     * a produção passar para o leiaute novo; sem valor, vale o ambiente da nota.
     */
    private function deveEnviarFinNfse(NotaFiscal $nota): bool
    {
        $forcado = config('nfse.dps.fin_nfse');

        return $forcado === null ? (int) $nota->ambiente === 2 : (bool) $forcado;
    }

    private function codigoMunicipioEmitente(Emitente $emitente): string
    {
        return $this->digitos((string) ($emitente->nfseDadosEmitente()['cod_municipio'] ?? ''));
    }

    /**
     * TSCodigoInternoContribuinte aceita apenas [a-zA-Z0-9] com até 20 posições,
     * então referências do gateway como "CHAR_ABC" precisam ser higienizadas.
     */
    private function alfanumerico(string $valor): string
    {
        return substr(preg_replace('/[^a-zA-Z0-9]/', '', $valor) ?? '', 0, 20);
    }
}
