{{--
    DANFSe — Documento Auxiliar da Nota Fiscal de Serviço eletrônica.

    Template autônomo: não estende pdfs/layout.blade.php porque aquele layout
    carrega o rodapé "Relatório de caráter demonstrativo", inadequado para um
    documento fiscal. O visual (cores, tipografia) é o mesmo, para manter
    coerência com o restante do sistema.
--}}
<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <title>DANFSe {{ $numero ?? '' }}</title>

    <style>
        @page {
            size: A4 portrait;
            margin: 10mm 10mm 14mm 10mm;
            @bottom-right {
                content: "Página " counter(page) " de " counter(pages);
                font-family: Arial, Helvetica, sans-serif;
                font-size: 8px;
                color: #555;
            }
            @bottom-left {
                content: "Documento auxiliar. O documento fiscal é o XML autorizado.";
                font-family: Arial, Helvetica, sans-serif;
                font-size: 8px;
                color: #555;
            }
        }

        * { box-sizing: border-box; }

        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10px;
            color: #333;
            margin: 0;
            padding: 0;
            line-height: 1.35;
        }

        table { width: 100%; border-collapse: collapse; }
        tr { page-break-inside: avoid; }

        .text-center { text-align: center; }
        .text-end { text-align: right; }
        .fw-bold { font-weight: bold; }

        /* ── Cabeçalho ── */
        .cabecalho { border: 1px solid #003366; margin-bottom: 6px; }
        .cabecalho td { padding: 6px 8px; vertical-align: middle; }
        .titulo {
            color: #003366;
            font-size: 15px;
            font-weight: bold;
            line-height: 1.2;
        }
        .subtitulo { font-size: 9px; color: #555; }
        .caixa-numero {
            border-left: 1px solid #003366;
            width: 34%;
            font-size: 10px;
        }
        .caixa-numero .destaque { font-size: 14px; font-weight: bold; color: #003366; }

        /* ── Faixa de alerta ── */
        .faixa {
            padding: 5px 8px;
            margin-bottom: 6px;
            font-size: 10px;
            font-weight: bold;
            text-align: center;
        }
        .faixa-homologacao { border: 1px solid #b8860b; background: #fff8e1; color: #8a6100; }
        .faixa-cancelada { border: 1px solid #b02a37; background: #fdecee; color: #b02a37; }

        /* ── Chave de acesso ── */
        .chave-bloco { border: 1px solid #999; margin-bottom: 6px; }
        .chave-bloco td { padding: 6px 8px; vertical-align: middle; }
        .chave-valor {
            font-family: "DejaVu Sans Mono", monospace;
            font-size: 10px;
            letter-spacing: 0.4px;
            word-break: break-all;
        }
        .qr-celula { width: 96px; text-align: center; border-left: 1px solid #999; }
        .qr-celula img { width: 88px; height: 88px; }

        /* ── Seções ── */
        .secao { border: 1px solid #999; margin-bottom: 6px; }
        .secao-titulo {
            background: #003366;
            color: #fff;
            font-size: 9px;
            font-weight: bold;
            letter-spacing: 0.5px;
            padding: 3px 8px;
        }
        .secao td { padding: 4px 8px; vertical-align: top; }
        .rotulo {
            font-size: 8px;
            color: #666;
            text-transform: uppercase;
            display: block;
        }
        .valor { font-size: 10px; }
        .divisor-topo { border-top: 1px solid #ddd; }

        /* ── Valores ── */
        .tabela-valores th {
            background: #eef2f7;
            color: #003366;
            font-size: 8px;
            text-transform: uppercase;
            padding: 4px 8px;
            border-bottom: 1px solid #ccc;
            text-align: right;
        }
        .tabela-valores th:first-child { text-align: left; }
        .tabela-valores td {
            padding: 4px 8px;
            border-bottom: 1px solid #eee;
            text-align: right;
        }
        .tabela-valores td:first-child { text-align: left; }
        .linha-total td {
            border-top: 1px solid #003366;
            border-bottom: none;
            font-weight: bold;
            font-size: 11px;
            color: #003366;
        }

        .rodape-nota {
            font-size: 8px;
            color: #666;
            margin-top: 4px;
            line-height: 1.4;
        }
    </style>
</head>

<body>

@if ($homologacao)
    <div class="faixa faixa-homologacao">
        AMBIENTE DE HOMOLOGAÇÃO — DOCUMENTO SEM VALOR FISCAL
    </div>
@endif

@if ($cancelada)
    <div class="faixa faixa-cancelada">
        NFS-e CANCELADA
        @if ($nota->cancelado_at)
            EM {{ $nota->cancelado_at->format('d/m/Y H:i') }}
        @endif
        @if ($nota->cancelamento_motivo)
            — {{ $nota->cancelamento_motivo }}
        @endif
    </div>
@endif

<table class="cabecalho">
    <tr>
        <td>
            <div class="titulo">DANFSe</div>
            <div class="subtitulo">
                Documento Auxiliar da Nota Fiscal de Serviço eletrônica<br>
                {{ $municipioEmissor ?? '—' }}
            </div>
        </td>
        <td class="caixa-numero">
            <span class="rotulo">Número da NFS-e</span>
            <span class="destaque">{{ $numero ?? '—' }}</span><br>
            <span class="rotulo">Competência</span>{{ $competencia ?? '—' }}<br>
            <span class="rotulo">Emissão</span>{{ $dataEmissao ?? '—' }}
        </td>
    </tr>
</table>

<table class="chave-bloco">
    <tr>
        <td>
            <span class="rotulo">Chave de acesso</span>
            <div class="chave-valor">{{ $chaveFormatada ?: '—' }}</div>
            <div class="rodape-nota">
                Confira a autenticidade em {{ $urlConsulta }},
                informando a chave de acesso acima.
            </div>
        </td>
        {{--
            O QR Code é gerado pelo host, a partir de $urlConsulta. Com
            chillerlan/php-qrcode e dompdf, o data-URI PNG evita requisição de
            rede na renderização (o dompdf roda com acesso remoto desabilitado)
            e sai bem menor que o SVG, que viraria milhares de retângulos:

                $qrCode = (new QRCode(new QROptions([
                    'outputInterface' => QRGdImagePNG::class,
                    'outputBase64'    => true,
                    'scale'           => 5,
                    'quietzoneSize'   => 2,
                ])))->render($urlConsulta);
        --}}
        @isset($qrCode)
            <td class="qr-celula">
                <img src="{{ $qrCode }}" alt="QR Code da NFS-e">
            </td>
        @endisset
    </tr>
</table>

<table class="secao">
    <tr><td colspan="2" class="secao-titulo">PRESTADOR DO SERVIÇO</td></tr>
    <tr>
        <td colspan="2">
            <span class="rotulo">Nome / Razão social</span>
            <span class="valor fw-bold">{{ $prestador['nome'] ?? '—' }}</span>
        </td>
    </tr>
    <tr class="divisor-topo">
        <td width="50%">
            <span class="rotulo">Inscrição federal</span>
            <span class="valor">{{ $prestador['documento'] ?? '—' }}</span>
        </td>
        <td>
            <span class="rotulo">Inscrição municipal</span>
            <span class="valor">{{ $prestador['im'] ?? '—' }}</span>
        </td>
    </tr>
    @if ($prestador['endereco'] || $prestador['contato'])
        <tr class="divisor-topo">
            <td>
                <span class="rotulo">Endereço</span>
                <span class="valor">{{ $prestador['endereco'] ?? '—' }}</span>
            </td>
            <td>
                <span class="rotulo">Contato</span>
                <span class="valor">{{ $prestador['contato'] ?? '—' }}</span>
            </td>
        </tr>
    @endif
</table>

<table class="secao">
    <tr><td colspan="2" class="secao-titulo">TOMADOR DO SERVIÇO</td></tr>
    @if ($tomador['nome'] || $tomador['documento'])
        <tr>
            <td colspan="2">
                <span class="rotulo">Nome / Razão social</span>
                <span class="valor fw-bold">{{ $tomador['nome'] ?? '—' }}</span>
            </td>
        </tr>
        <tr class="divisor-topo">
            <td width="50%">
                <span class="rotulo">Inscrição federal</span>
                <span class="valor">{{ $tomador['documento'] ?? '—' }}</span>
            </td>
            <td>
                <span class="rotulo">Contato</span>
                <span class="valor">{{ $tomador['contato'] ?? '—' }}</span>
            </td>
        </tr>
        @if ($tomador['endereco'])
            <tr class="divisor-topo">
                <td colspan="2">
                    <span class="rotulo">Endereço</span>
                    <span class="valor">{{ $tomador['endereco'] }}</span>
                </td>
            </tr>
        @endif
    @else
        <tr>
            <td colspan="2"><span class="valor">Tomador não identificado</span></td>
        </tr>
    @endif
</table>

<table class="secao">
    <tr><td colspan="2" class="secao-titulo">DISCRIMINAÇÃO DO SERVIÇO</td></tr>
    <tr>
        <td colspan="2">
            <span class="rotulo">Descrição</span>
            <span class="valor">{{ $servico['descricao'] ?? '—' }}</span>
        </td>
    </tr>
    <tr class="divisor-topo">
        <td width="50%">
            <span class="rotulo">Código de tributação nacional</span>
            <span class="valor">{{ $servico['codigo'] ?? '—' }}</span>
            @if ($servico['descricaoCodigo'])
                <div class="rodape-nota">{{ $servico['descricaoCodigo'] }}</div>
            @endif
        </td>
        <td>
            <span class="rotulo">Local da prestação</span>
            <span class="valor">{{ $municipioPrestacao ?? '—' }}</span>
            @if ($municipioIncidencia)
                <div class="rodape-nota">Incidência do ISSQN: {{ $municipioIncidencia }}</div>
            @endif
        </td>
    </tr>
</table>

<table class="secao">
    <tr><td colspan="2" class="secao-titulo">VALORES</td></tr>
    <tr>
        <td colspan="2" style="padding: 0;">
            <table class="tabela-valores">
                <tr>
                    <th>Descrição</th>
                    <th>Valor (R$)</th>
                </tr>
                <tr>
                    <td>Valor do serviço</td>
                    <td>{{ $valores['servico'] ?? '—' }}</td>
                </tr>
                @if ($valores['baseCalculo'])
                    <tr>
                        <td>Base de cálculo do ISSQN</td>
                        <td>{{ $valores['baseCalculo'] }}</td>
                    </tr>
                @endif
                @if ($valores['aliquota'])
                    <tr>
                        <td>Alíquota aplicada</td>
                        <td>{{ $valores['aliquota'] }}%</td>
                    </tr>
                @endif
                @if ($valores['issqn'])
                    <tr>
                        <td>ISSQN</td>
                        <td>{{ $valores['issqn'] }}</td>
                    </tr>
                @endif
                @if ($valores['retencoes'])
                    <tr>
                        <td>Total de retenções</td>
                        <td>{{ $valores['retencoes'] }}</td>
                    </tr>
                @endif
                <tr class="linha-total">
                    <td>Valor líquido</td>
                    <td>{{ $valores['liquido'] ?? '—' }}</td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<table class="secao">
    <tr><td class="secao-titulo">INFORMAÇÕES COMPLEMENTARES</td></tr>
    <tr>
        <td>
            @if ($totalTributos)
                <div class="valor">
                    Valor aproximado dos tributos: {{ $totalTributos }}% do valor do serviço
                    (Lei nº 12.741/2012).
                </div>
            @endif
            @if ($informacoesComplementares)
                <div class="valor">{{ $informacoesComplementares }}</div>
            @endif
            <div class="rodape-nota">
                Série {{ $serie ?? '—' }} · DPS nº {{ $numeroDps ?? '—' }}
                @if ($dataProcessamento)
                    · Processada em {{ $dataProcessamento }}
                @endif
                @if ($versaoAplicativo)
                    · {{ $versaoAplicativo }}
                @endif
                <br>
                DANFSe gerado em {{ $geradoEm }}. Este documento é uma representação
                da NFS-e; o documento fiscal com validade legal é o XML autorizado,
                conferível na consulta pública pelo QR Code ou pela chave de acesso.
            </div>
        </td>
    </tr>
</table>

</body>

</html>
