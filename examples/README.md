# Exemplos de integração

Nada aqui faz parte do pacote — não é carregado pelo autoload nem publicado.
É código de referência, extraído de um sistema real em produção, para servir de
ponto de partida.

## `laravel-app/`

Painel administrativo de notas fiscais sobre a lib:

| Arquivo | O que mostra |
|---|---|
| `Http/Controllers/NotaFiscalController.php` | Listagem com filtros, métricas, reemissão, emissão de INAPTA, cancelamento em fila, download de XML e impressão do DANFSe |
| `Http/Requests/CancelarNotaFiscalRequest.php` | Validação da justificativa de cancelamento (15 a 255 caracteres, exigência do schema) |
| `Http/Resources/*.php` | Serialização da nota para o front |
| `views/danfse.blade.php` | Leiaute completo do DANFSe em Blade, pronto para dompdf |
| `routes/api-admin-nfse-routes.php` | Rotas, protegidas por permissão |
| `routes/console-nfse-schedule.php` | Agendamento dos comandos do pacote |

### Dependências que o exemplo usa (a lib não)

O controller e a view imprimem PDF; para reproduzi-los você precisa de:

```bash
composer require barryvdh/laravel-dompdf chillerlan/php-qrcode
```

A lib deliberadamente não depende de nenhum dos dois: ela entrega os dados do
DANFSe (`DanfseService::dadosParaView()`) e deixa a escolha do motor de PDF e
do gerador de QR Code para você.
