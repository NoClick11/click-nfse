<?php

namespace ClickNfse\Services;

use Carbon\CarbonImmutable;
use ClickNfse\Exceptions\NfseException;
use ClickNfse\Models\NotaFiscal;
use SimpleXMLElement;

/**
 * Dados do DANFSe — a representação impressa da NFS-e.
 *
 * A API central que produzia o PDF foi descontinuada, então cada sistema
 * emissor precisa montá-lo localmente seguindo o leiaute da Nota Técnica
 * 008/2026.
 *
 * Esta classe só achata o XML autorizado (leitura igual à do sistema em
 * produção de onde a lib saiu); o motor de PDF e a imagem do QR Code ficam a
 * cargo do host, que recebe o conteúdo do QR em `qrCodeConteudo`.
 *
 * O documento fiscal com valor legal é o XML autorizado; a representação é
 * gerada sob demanda, nunca armazenada — se o leiaute mudar, basta gerar de
 * novo a partir do mesmo XML.
 */
class DanfseService
{
    private const NAMESPACE_NFSE = 'http://www.sped.fazenda.gov.br/nfse';

    private const EMITENTE = ['1' => 'Prestador', '2' => 'Tomador', '3' => 'Intermediário'];

    private const FINALIDADE = ['0' => 'NFS-e regular'];

    private const OPTANTE_SN = [
        '1' => 'Não optante',
        '2' => 'Optante - Microempreendedor Individual (MEI)',
        '3' => 'Optante - Microempresa ou Empresa de Pequeno Porte (ME/EPP)',
    ];

    private const APURACAO_SN = [
        '1' => 'Regime de apuração dos tributos federais e municipal pelo Simples Nacional',
        '2' => 'Regime de apuração dos tributos federais pelo Simples Nacional e do ISSQN pela NFS-e conforme legislação municipal',
        '3' => 'Regime de apuração dos tributos federais e municipal pela NFS-e conforme legislação federal e municipal',
    ];

    private const TRIBUTACAO_ISSQN = [
        '1' => 'Operação tributável',
        '2' => 'Imunidade',
        '3' => 'Exportação de serviço',
        '4' => 'Não incidência',
    ];

    private const RETENCAO_ISSQN = [
        '1' => 'Não retido',
        '2' => 'Retido pelo tomador',
        '3' => 'Retido pelo intermediário',
    ];

    public function nomeArquivo(NotaFiscal $nota): string
    {
        return 'DANFSe-'.($nota->chave_acesso ?: $nota->id).'.pdf';
    }

    /**
     * Achata o XML autorizado no conjunto de dados que a view consome.
     *
     * Todos os acessos são tolerantes a campo ausente: o leiaute tem muitos
     * grupos opcionais, e um DANFSe incompleto é melhor do que um erro na cara
     * do cliente que só queria baixar a nota.
     *
     * @return array<string, mixed>
     */
    public function dadosParaView(NotaFiscal $nota): array
    {
        if (blank($nota->nfse_xml)) {
            throw new NfseException(
                "Nota {$nota->id} não possui XML autorizado; não há DANFSe a gerar."
            );
        }

        $xml = $this->carregar($nota->nfse_xml);
        $inf = $xml->infNFSe ?? null;
        $dps = $inf?->DPS?->infDPS ?? null;

        return [
            'nota' => $nota,
            'cancelada' => $nota->status === NotaFiscal::STATUS_CANCELADA,
            'homologacao' => (int) $nota->ambiente === 2,

            'chaveAcesso' => $nota->chave_acesso,
            'chaveFormatada' => $this->formatarChave((string) $nota->chave_acesso),
            // Conteúdo que o QR Code deve carregar. Gerar a imagem é do host:
            // a escolha entre PNG, SVG e escala depende do motor de impressão.
            'qrCodeConteudo' => blank($nota->chave_acesso)
                ? null
                : $this->urlConsulta((string) $nota->chave_acesso, (int) $nota->ambiente),
            'urlConsulta' => $this->urlConsulta((string) $nota->chave_acesso, (int) $nota->ambiente),

            'numero' => $this->texto($inf?->nNFSe),
            'competencia' => $this->dataCompleta($this->texto($dps?->dCompet)),
            // "Emissão da NFS-e" é o processamento pela Sefin; "emissão da DPS" é o envio.
            'dataEmissao' => $this->dataHoraSegundos($this->texto($inf?->dhProc)),
            'dataEmissaoDps' => $this->dataHoraSegundos($this->texto($dps?->dhEmi)),
            'dataProcessamento' => $this->dataHora($this->texto($inf?->dhProc)),
            'ambienteGerador' => $this->texto($inf?->ambGer),
            'tipoAmbiente' => $this->texto($dps?->tpAmb),
            'situacao' => $nota->status === NotaFiscal::STATUS_CANCELADA
                ? 'NFS-e Cancelada'
                : $this->rotuloSituacao($this->texto($inf?->cStat)),
            'emitenteDaNota' => $this->rotulo(self::EMITENTE, $this->texto($dps?->tpEmit)),
            'finalidade' => $this->rotulo(self::FINALIDADE, $this->texto($dps?->finNFSe)),
            'regime' => [
                'simplesNacional' => $this->rotulo(self::OPTANTE_SN, $this->texto($dps?->prest?->regTrib?->opSimpNac)),
                'apuracao' => $this->rotulo(self::APURACAO_SN, $this->texto($dps?->prest?->regTrib?->regApTribSN)),
            ],
            'tributacaoIssqn' => [
                'tipo' => $this->rotulo(self::TRIBUTACAO_ISSQN, $this->texto($dps?->valores?->trib?->tribMun?->tribISSQN)),
                'retencao' => $this->rotulo(self::RETENCAO_ISSQN, $this->texto($dps?->valores?->trib?->tribMun?->tpRetISSQN)),
            ],
            'serie' => $this->texto($dps?->serie),
            'numeroDps' => $this->texto($dps?->nDPS),

            'municipioEmissor' => $this->texto($inf?->xLocEmi),
            'municipioPrestacao' => $this->texto($inf?->xLocPrestacao),
            'municipioIncidencia' => $this->texto($inf?->xLocIncid),

            'prestador' => $this->pessoaEmitente($inf?->emit, $dps?->prest),
            'tomador' => $this->pessoa($dps?->toma),

            'servico' => [
                'codigo' => $this->texto($dps?->serv?->cServ?->cTribNac),
                'descricaoCodigo' => $this->texto($inf?->xTribNac),
                'descricao' => $this->texto($dps?->serv?->cServ?->xDescServ),
            ],

            'valores' => [
                'servico' => $this->moeda($this->texto($dps?->valores?->vServPrest?->vServ)),
                'baseCalculo' => $this->moeda($this->texto($inf?->valores?->vBC)),
                'aliquota' => $this->texto($inf?->valores?->pAliqAplic),
                'issqn' => $this->moeda($this->texto($inf?->valores?->vISSQN)),
                'retencoes' => $this->moeda($this->texto($inf?->valores?->vTotalRet)),
                'liquido' => $this->moeda($this->texto($inf?->valores?->vLiq)),
                'descontoIncondicionado' => $this->moeda($this->texto($dps?->valores?->vDescCondIncond?->vDescIncond)),
                'descontoCondicionado' => $this->moeda($this->texto($dps?->valores?->vDescCondIncond?->vDescCond)),
                'retencaoPrevidenciaria' => $this->moeda($this->texto($dps?->valores?->trib?->tribFed?->vRetCP)),
                'retencaoIrrf' => $this->moeda($this->texto($dps?->valores?->trib?->tribFed?->vRetIRRF)),
                'retencaoCsll' => $this->moeda($this->texto($dps?->valores?->trib?->tribFed?->vRetCSLL)),
            ],

            // Percentual aproximado de tributos (Lei 12.741/2012).
            'totalTributos' => $this->texto($dps?->valores?->trib?->totTrib?->pTotTribSN),
            // O zip lê dentro de <valores>; o XSD põe xOutInf como irmão dele. Ler
            // os dois lugares não muda nada do que é enviado e evita perder o texto.
            'informacoesComplementares' => $this->texto($inf?->xOutInf) ?? $this->texto($inf?->valores?->xOutInf),
            'versaoAplicativo' => $this->texto($inf?->verAplic),
            'geradoEm' => CarbonImmutable::now()->format('d/m/Y H:i'),
        ];
    }

    private function carregar(string $xml): SimpleXMLElement
    {
        $anterior = libxml_use_internal_errors(true);
        $documento = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($anterior);

        if ($documento === false) {
            throw new NfseException('XML da NFS-e não pôde ser interpretado para gerar o DANFSe.');
        }

        $documento->registerXPathNamespace('n', self::NAMESPACE_NFSE);

        return $documento;
    }

    /**
     * @return array<string, string|null>
     */
    private function pessoaEmitente(?SimpleXMLElement $emit, ?SimpleXMLElement $prest = null): array
    {
        if ($emit === null) {
            return $this->pessoaVazia();
        }

        return [
            'nome' => $this->texto($emit->xNome),
            'documento' => $this->documento($this->texto($emit->CNPJ), $this->texto($emit->CPF)),
            // O DANFSe só imprime o que consta no XML: a inscrição municipal
            // volta da Sefin depois que o município registra o cadastro no CNC.
            'im' => $this->texto($emit->IM),
            'telefone' => $this->telefone($this->texto($prest?->fone) ?? $this->texto($emit->fone)),
            'email' => $this->texto($prest?->email) ?? $this->texto($emit->email),
            'endereco' => $this->logradouro($emit->enderNac),
            'municipioUf' => $this->municipioUf($emit->enderNac),
            'ibgeCep' => $this->ibgeCep($emit->enderNac),
            'contato' => $this->contato($this->texto($emit->email), $this->texto($emit->fone)),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function pessoa(?SimpleXMLElement $pessoa): array
    {
        if ($pessoa === null) {
            return $this->pessoaVazia();
        }

        return [
            'nome' => $this->texto($pessoa->xNome),
            'documento' => $this->documento($this->texto($pessoa->CNPJ), $this->texto($pessoa->CPF)),
            'im' => $this->texto($pessoa->IM),
            'telefone' => $this->telefone($this->texto($pessoa->fone)),
            'email' => $this->texto($pessoa->email),
            // No TCEndereco do tomador o logradouro fica em <end>; só CEP e
            // município ficam no <endNac> aninhado. (O sistema de origem lia o
            // logradouro dentro do <endNac> e o campo saía sempre vazio.)
            'endereco' => $this->logradouro($pessoa->end),
            'municipioUf' => $this->municipioUf($pessoa->end?->endNac),
            'ibgeCep' => $this->ibgeCep($pessoa->end?->endNac),
            'contato' => $this->contato($this->texto($pessoa->email), $this->texto($pessoa->fone)),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function pessoaVazia(): array
    {
        return [
            'nome' => null, 'documento' => null, 'im' => null, 'telefone' => null,
            'email' => null, 'endereco' => null, 'municipioUf' => null, 'ibgeCep' => null,
            'contato' => null,
        ];
    }

    private function logradouro(?SimpleXMLElement $endereco): ?string
    {
        if ($endereco === null) {
            return null;
        }

        $linha = collect([
            $this->texto($endereco->xLgr),
            $this->texto($endereco->nro),
            $this->texto($endereco->xCpl),
        ])->filter()->implode(', ');

        return collect([$linha, $this->texto($endereco->xBairro)])->filter()->implode(', ') ?: null;
    }

    private function municipioUf(?SimpleXMLElement $endereco): ?string
    {
        return collect([$this->texto($endereco?->xMun), $this->texto($endereco?->UF)])
            ->filter()->implode(' / ') ?: null;
    }

    private function ibgeCep(?SimpleXMLElement $endereco): ?string
    {
        return collect([
            $this->formatarIbge($this->texto($endereco?->cMun)),
            $this->cep($this->texto($endereco?->CEP)),
        ])->filter()->implode(' / ') ?: null;
    }

    private function contato(?string $email, ?string $fone): ?string
    {
        return collect([$email, $this->telefone($fone)])->filter()->implode(' - ') ?: null;
    }

    /**
     * Destino do QR Code e do link impresso.
     *
     * PENDENTE DE CONFIRMAÇÃO: a NT 008/2026 exige que a leitura do QR leve
     * direto à consulta da nota no Portal Nacional, mas a consulta pública é
     * um formulário POST protegido por captcha — abrir esta URL com a chave na
     * query string apenas carrega o formulário vazio, sem executar a busca.
     *
     * O parâmetro é mantido porque não custa nada e passa a funcionar caso o
     * portal venha a aceitar consulta por GET; o texto impresso no DANFSe
     * instrui a informar a chave manualmente, para não prometer o que a página
     * hoje não entrega. Confirmar o formato correto na NT 008/2026 antes de ir
     * para produção.
     */
    private function urlConsulta(string $chave, int $ambiente): string
    {
        $base = (string) config("nfse.urls_consulta_publica.{$ambiente}");

        return rtrim($base, '/').'?chaveAcesso='.$chave;
    }

    /**
     * A chave é impressa como uma sequência contínua, sem separadores.
     *
     * Agrupá-la em blocos facilitaria a leitura, mas quem copia o texto do PDF
     * levaria os espaços junto, e a consulta pública rejeita a chave assim.
     * Copiar e colar é o uso real; a legibilidade fica por conta da fonte
     * monoespaçada.
     */
    private function formatarChave(string $chave): string
    {
        return preg_replace('/\D/', '', $chave) ?? $chave;
    }

    private function documento(?string $cnpj, ?string $cpf): ?string
    {
        if (filled($cnpj)) {
            return 'CNPJ '.preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $cnpj);
        }

        if (filled($cpf)) {
            return 'CPF '.preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $cpf);
        }

        return null;
    }

    /**
     * Código IBGE no formato do DANFSe oficial: 2927408 → 29.27408.
     */
    private function formatarIbge(?string $codigo): ?string
    {
        return filled($codigo)
            ? preg_replace('/^(\d{2})(\d+)$/', '$1.$2', $codigo)
            : null;
    }

    private function cep(?string $cep): ?string
    {
        return filled($cep)
            ? preg_replace('/^(\d{5})(\d{3})$/', '$1-$2', $cep)
            : null;
    }

    private function telefone(?string $fone): ?string
    {
        if (blank($fone)) {
            return null;
        }

        return preg_replace('/^(\d{2})(\d{4,5})(\d{4})$/', '($1) $2-$3', $fone);
    }

    private function moeda(?string $valor): ?string
    {
        return $valor === null || $valor === ''
            ? null
            : number_format((float) $valor, 2, ',', '.');
    }

    private function data(?string $valor): ?string
    {
        return filled($valor)
            ? CarbonImmutable::parse($valor)->format('m/Y')
            : null;
    }

    private function dataCompleta(?string $valor): ?string
    {
        return filled($valor)
            ? CarbonImmutable::parse($valor)->format('d/m/Y')
            : null;
    }

    private function dataHoraSegundos(?string $valor): ?string
    {
        return filled($valor)
            ? CarbonImmutable::parse($valor)->format('d/m/Y H:i:s')
            : null;
    }

    /**
     * @param  array<string, string>  $tabela
     */
    private function rotulo(array $tabela, ?string $codigo): ?string
    {
        return $codigo === null ? null : ($tabela[$codigo] ?? $codigo);
    }

    private function rotuloSituacao(?string $codigo): ?string
    {
        return match ($codigo) {
            '100' => 'NFS-e Gerada',
            null => null,
            default => 'Código '.$codigo,
        };
    }

    private function dataHora(?string $valor): ?string
    {
        return filled($valor)
            ? CarbonImmutable::parse($valor)->format('d/m/Y H:i')
            : null;
    }

    private function texto(?SimpleXMLElement $no): ?string
    {
        if ($no === null) {
            return null;
        }

        $valor = trim((string) $no);

        return $valor === '' ? null : $valor;
    }
}
