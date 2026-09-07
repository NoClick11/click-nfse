<?php

namespace ClickNfse\Services;

use Carbon\CarbonImmutable;
use ClickNfse\Exceptions\NfseException;
use ClickNfse\Models\NotaFiscal;
use SimpleXMLElement;

/**
 * Extrai do XML autorizado os dados do DANFSe — a representação impressa da
 * NFS-e.
 *
 * A API central que produzia este PDF foi descontinuada, então cada sistema
 * emissor precisa montá-lo seguindo o leiaute da Nota Técnica 008/2026.
 *
 * A lib entrega os dados já achatados e formatados; a renderização fica com o
 * host, que escolhe o próprio motor de PDF e o próprio visual. Há uma view
 * Blade de referência, pronta para dompdf, em `examples/`.
 *
 * O documento fiscal com valor legal é o XML autorizado; o PDF é apenas uma
 * representação, e por isso deve ser gerado sob demanda e nunca armazenado —
 * se o leiaute mudar, basta renderizar de novo a partir do mesmo XML.
 */
class DanfseService
{
    private const NAMESPACE_NFSE = 'http://www.sped.fazenda.gov.br/nfse';

    public function nomeArquivo(NotaFiscal $nota): string
    {
        return 'DANFSe-'.($nota->chave_acesso ?: $nota->id).'.pdf';
    }

    /**
     * Achata o XML autorizado no conjunto de dados que a impressão consome.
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
            // a escolha entre PNG, SVG e escala depende do motor de PDF usado.
            'urlConsulta' => $this->urlConsulta((string) $nota->chave_acesso, (int) $nota->ambiente),

            'numero' => $this->texto($inf?->nNFSe),
            'competencia' => $this->data($this->texto($dps?->dCompet)),
            'dataEmissao' => $this->dataHora($this->texto($dps?->dhEmi)),
            'dataProcessamento' => $this->dataHora($this->texto($inf?->dhProc)),
            'serie' => $this->texto($dps?->serie),
            'numeroDps' => $this->texto($dps?->nDPS),

            'municipioEmissor' => $this->texto($inf?->xLocEmi),
            'municipioPrestacao' => $this->texto($inf?->xLocPrestacao),
            'municipioIncidencia' => $this->texto($inf?->xLocIncid),

            'prestador' => $this->pessoaEmitente($inf?->emit),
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
            ],

            // Percentual aproximado de tributos (Lei 12.741/2012).
            'totalTributos' => $this->texto($dps?->valores?->trib?->totTrib?->pTotTribSN),
            // xOutInf é irmão de <valores> em TCInfNFSe, não filho.
            'informacoesComplementares' => $this->texto($inf?->xOutInf),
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
    private function pessoaEmitente(?SimpleXMLElement $emit): array
    {
        if ($emit === null) {
            return ['nome' => null, 'documento' => null, 'im' => null, 'endereco' => null, 'contato' => null];
        }

        return [
            'nome' => $this->texto($emit->xNome),
            'documento' => $this->documento($this->texto($emit->CNPJ), $this->texto($emit->CPF)),
            // A inscrição municipal só volta no XML depois que o município
            // registra as informações complementares no CNC. Até lá, exibe-se a
            // configurada localmente para que o documento impresso não saia com
            // o campo em branco.
            'im' => $this->texto($emit->IM) ?? $this->inscricaoMunicipalConfigurada(),
            'endereco' => $this->endereco($emit->enderNac),
            'contato' => $this->contato($this->texto($emit->email), $this->texto($emit->fone)),
        ];
    }

    private function inscricaoMunicipalConfigurada(): ?string
    {
        $im = config('nfse.emitente.inscricao_municipal');

        return filled($im) ? (string) $im : null;
    }

    /**
     * @return array<string, string|null>
     */
    private function pessoa(?SimpleXMLElement $pessoa): array
    {
        if ($pessoa === null) {
            return ['nome' => null, 'documento' => null, 'im' => null, 'endereco' => null, 'contato' => null];
        }

        return [
            'nome' => $this->texto($pessoa->xNome),
            'documento' => $this->documento($this->texto($pessoa->CNPJ), $this->texto($pessoa->CPF)),
            'im' => $this->texto($pessoa->IM),
            'endereco' => $this->endereco($pessoa->end),
            'contato' => $this->contato($this->texto($pessoa->email), $this->texto($pessoa->fone)),
        ];
    }

    private function endereco(?SimpleXMLElement $endereco): ?string
    {
        if ($endereco === null) {
            return null;
        }

        $logradouro = collect([
            $this->texto($endereco->xLgr),
            $this->texto($endereco->nro),
            $this->texto($endereco->xCpl),
        ])->filter()->implode(', ');

        // O emitente traz CEP e UF no mesmo nível do logradouro
        // (TCEnderecoEmitente); o tomador os guarda num <endNac> aninhado
        // (TCEndereco), que também não tem UF — ela se deduz do município.
        $complemento = collect([
            $this->texto($endereco->xBairro),
            $this->cep($this->texto($endereco->CEP) ?? $this->texto($endereco->endNac?->CEP)),
            $this->texto($endereco->UF),
        ])->filter()->implode(' - ');

        return collect([$logradouro, $complemento])->filter()->implode(' - ') ?: null;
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
