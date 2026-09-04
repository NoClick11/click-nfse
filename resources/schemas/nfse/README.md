# Esquemas XSD — NFS-e Nacional

Pacote oficial de esquemas do Sistema Nacional NFS-e, publicado pela
Secretaria-Executiva do CGNFS-e em
<https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica>.

Versão em uso: **v1.01 (09/02/2026)**, a vigente, do pacote
`NFSe-ESQUEMAS_XSD-v1.01-20260209.zip`. Cópia inalterada do pacote oficial,
inclusive nas quebras de linha (CRLF) — não editar nem normalizar.

O diretório `1.00/` guarda a versão anterior, que o schema ainda aceita
(`TVerNFSe` admite `1.00|1.01`), para municípios que não migraram.

## Para que servem aqui

Validar localmente, com `DOMDocument::schemaValidate()`, o XML gerado **antes**
de assiná-lo e enviá-lo. Um erro de estrutura pego aqui custa milissegundos; o
mesmo erro pego pela Sefin custa uma chamada de rede, um número de DPS queimado
e uma rejeição registrada.

Manter o pacote alinhado com o que a Sefin usa é essencial: um pacote defasado
valida documentos que o servidor recusa. Foi o que aconteceu com a versão de
setembro/2025, cujo `TSIdPedRefEvt` divergia do `TSIdPedRegEvt` real.

## Defeito conhecido no pacote v1.01

`TSSerieDPS` traz o padrão `^0{0,4}\d{1,5}$`. Em XML Schema os padrões já são
ancorados implicitamente e `^`/`$` valem como caracteres literais, então a
regra só aceitaria a string `^00001$` — rejeitando qualquer série válida.

O validador da Sefin não aplica essa restrição: séries como `00001` são aceitas
normalmente na emissão. Portanto, ao validar a DPS localmente contra este
pacote, o erro de pattern em `serie` é **falso positivo** e deve ser ignorado.
Os demais elementos continuam sendo validados de forma útil.

## Arquivos relevantes

| Arquivo | Documento |
|---|---|
| `DPS_v1.01.xsd` | Declaração de Prestação de Serviços (o que enviamos) |
| `NFSe_v1.01.xsd` | Nota Fiscal autorizada (o que a Sefin devolve) |
| `pedRegEvento_v1.01.xsd` | Pedido de registro de evento (cancelamento) |
| `evento_v1.01.xsd` | Evento registrado |
| `tiposComplexos_v1.01.xsd` | Tipos compostos, incluído pelos demais |
| `tiposSimples_v1.01.xsd` | Tipos primitivos e enumerações |
| `tiposEventos_v1.01.xsd` | Tipos específicos de cada evento |
| `xmldsig-core-schema.xsd` | Assinatura digital (W3C) |

`CNC_v1.00.xsd` e `tiposCnc_v1.00.xsd` cobrem o cadastro nacional de
contribuintes e não foram versionados para 1.01 no pacote oficial; ficam aqui
por integridade, mas não participam da emissão.

## Atualização

Quando o CGNFS-e publicar uma nova versão, substituir o diretório pelo novo
pacote, conferir o `pattern` de `TVerNFSe` em `tiposSimples`, ajustar
`XmlNfseBuilder::VERSAO_LEIAUTE` e revalidar a emissão em produção restrita.
