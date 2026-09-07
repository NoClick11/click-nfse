# NFS-e Nacional para Laravel

Emissão de Nota Fiscal de Serviço eletrônica no **padrão nacional** (Sistema
Nacional NFS-e / Sefin Nacional) em aplicações Laravel.

> **Status: pré-lançamento.** O núcleo fiscal vem de um sistema em produção, mas
> a API de integração (contratos que o seu app implementa) ainda está sendo
> definida e vai mudar antes do `1.0`.

## O que faz

- Monta a **DPS** (Declaração de Prestação de Serviços) no leiaute v1.01, com
  `DOMDocument` — ordem de elementos conforme o `xs:sequence` do schema.
- **Assina em XMLDSIG** com certificado ICP-Brasil A1, nos parâmetros exigidos
  pelo Manual Integrado (C14N inclusiva, RSA-SHA1, `EndCertOnly`).
- **Envia à Sefin Nacional** por HTTP com autenticação mútua TLS (mTLS),
  GZip + base64 no corpo JSON.
- **Numeração da DPS** transacional por ambiente e série, com recuperação
  automática quando a sequência local está atrás da Sefin (rejeição E0014).
- **Reconciliação** de notas que ficaram travadas entre o envio e o retorno —
  consulta a Sefin pelo identificador da DPS antes de reenviar, para nunca
  emitir o mesmo documento duas vezes.
- **Cancelamento** (evento 101101) com escalonamento automático para
  **solicitação de análise fiscal** (101103) quando o prazo direto expirou, e
  acompanhamento do deferimento (105104) / indeferimento (105105).
- **Dados do DANFSe** extraídos do XML autorizado, prontos para impressão — a
  lib não escolhe motor de PDF por você (veja `examples/`).
- **Verificação do certificado A1**: validade, titular e EKU de autenticação
  cliente, com alerta de expiração.

## Requisitos

- PHP 8.2+ com `openssl`, `dom`, `simplexml`, `zlib`
- Laravel 11, 12 ou 13
- Certificado ICP-Brasil **A1 (e-CNPJ)** com EKU "Autenticação Cliente"
- Município do emitente **aderente ao Emissor Nacional** (verificável pela
  consulta de convênio embutida)

## Instalação

```bash
composer require noclick11/click-nfse
php artisan vendor:publish --tag=nfse-config
php artisan vendor:publish --tag=nfse-migrations
php artisan migrate
```

Configure o `.env` (veja `config/nfse.php` para a lista completa):

```dotenv
NFSE_AMBIENTE=2                 # 1 = produção, 2 = homologação (produção restrita)
NFSE_HABILITADA=false           # kill-switch da emissão automática
NFSE_CERT_PATH=storage/app/private/certificados/nfse.pfx
NFSE_CERT_SENHA=
NFSE_EMITENTE_CNPJ=
NFSE_EMITENTE_COD_MUNICIPIO=    # código IBGE, 7 dígitos
NFSE_SERIE=00001
```

Confira a instalação antes de qualquer emissão:

```bash
php artisan nfse:verificar-certificado
```

## Comandos

| Comando | Função |
|---|---|
| `nfse:verificar-certificado` | Valida o A1: validade, titular e autenticação cliente |
| `nfse:reconciliar` | Consulta na Sefin o desfecho de notas travadas em processamento |
| `nfse:acompanhar-analises` | Verifica desfecho dos pedidos de análise fiscal |

Agende os dois últimos (exemplo em `examples/laravel-app/routes/`):

```php
Schedule::command('nfse:reconciliar')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('nfse:acompanhar-analises')->dailyAt('06:00');
Schedule::command('nfse:verificar-certificado')->dailyAt('06:30');
```

## Integração

Implemente `Faturavel` no model que representa o que gera a nota — um
pagamento, uma cobrança, uma fatura. A lib guarda uma relação polimórfica com
ele e nunca precisa conhecer as suas tabelas:

```php
use ClickNfse\Contracts\Faturavel;
use ClickNfse\Contracts\Tomador;

class Pagamento extends Model implements Faturavel
{
    public function nfseValorEmCentavos(): int    { return $this->valor; }
    public function nfseCodigoServico(): ?string  { return '010301'; }   // cTribNac
    public function nfseDescricaoServico(): ?string { return 'Consultoria em TI'; }
    public function nfseCompetencia(): CarbonInterface { return $this->pago_em; }
    public function nfseReferenciaExterna(): ?string { return $this->gateway_id; }
    public function nfseTomador(): ?Tomador       { return $this->cliente; }  // implementa Tomador
    public function nfseEstaPago(): bool          { return $this->status === 'pago'; }
    public function nfseEstaEstornado(): bool     { return (bool) $this->estornado; }
}
```

Emitir (na fila, com retry e backoff próprios):

```php
use ClickNfse\Jobs\EmitirNfseJob;

EmitirNfseJob::dispatch($pagamento);
```

Ou de forma síncrona, quando você quer o desfecho na hora:

```php
$nota = app(NfseEmissaoService::class)->prepararNota($pagamento);
$nota = app(NfseEmissaoService::class)->emitir($nota);
```

Cancelar:

```php
use ClickNfse\Jobs\CancelarNfseJob;
use ClickNfse\Models\NotaFiscal;

CancelarNfseJob::dispatch($nota, NotaFiscal::MOTIVO_SERVICO_NAO_PRESTADO, 'Estorno do pagamento');
```

O cancelamento tenta o evento direto (101101) e, se o prazo municipal já
expirou, escala sozinho para solicitação de análise fiscal (101103) — desde
que você tenha listado os códigos de rejeição correspondentes em
`nfse.cancelamento.codigos_prazo_expirado`. Sem essa lista, ele não escala,
para não abrir pedido indevido ao fisco.

### Nota INAPTA

Quando o faturável não pode gerar nota (tomador sem CPF/CNPJ válido, código de
serviço ausente), a lib **registra a nota como `INAPTA`** com o motivo, em vez
de falhar em silêncio. Corrigido o cadastro, `emitirInapta()` reavalia e emite
reusando o mesmo registro.

### Impressão do DANFSe

`DanfseService::dadosParaView()` devolve o XML autorizado já achatado e
formatado (prestador, tomador, valores, chave, URL para o QR Code). A
renderização é sua — em `examples/laravel-app/` há uma view Blade completa e um
controller que a imprime com dompdf.

## Esquemas XSD

`resources/schemas/nfse/` traz o pacote oficial de esquemas publicado pela
Secretaria-Executiva do CGNFS-e, versões 1.00 e 1.01, sem modificação. Veja o
README daquele diretório para as particularidades — inclusive um defeito
conhecido no `TSSerieDPS` da v1.01 que produz falso positivo na validação local.

## Aviso

Emissão de documento fiscal produz efeito legal e, em boa parte dos casos,
irreversível. Homologue em produção restrita (`NFSE_AMBIENTE=2`) e valide com a
sua contabilidade antes de habilitar em produção. O software é fornecido sem
garantias (veja `LICENSE`).

## Licença

MIT.
