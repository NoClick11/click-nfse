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
- **DANFSe** em PDF, gerado sob demanda a partir do XML autorizado, com QR Code.
- **Verificação do certificado A1**: validade, titular e EKU de autenticação
  cliente, com alerta de expiração.

## Requisitos

- PHP 8.2+ com `openssl`, `dom`, `simplexml`, `zlib`, `gd`
- Laravel 13+ *(por ora: o código usa atributos de model/command introduzidos no
  Laravel 13; ver "Decisões em aberto")*
- Certificado ICP-Brasil **A1 (e-CNPJ)** com EKU "Autenticação Cliente"
- Município do emitente **aderente ao Emissor Nacional** (verificável pela
  consulta de convênio embutida)

## Instalação

```bash
composer require manuelbaham/laravel-nfse-nacional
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

Em definição. O seu app vai descrever o que está sendo faturado através de um
contrato (`NfseNacional\Contracts\*`), e a lib cuida do resto — sem conhecer os
seus models. Enquanto isso não está publicado, veja `examples/laravel-app/`
para uma referência de painel administrativo (API de listagem, reemissão,
cancelamento, download de XML e DANFSe).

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
