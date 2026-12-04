# XMLs de referência (golden)

Derivados de uma DPS e de uma NFS-e **reais**, autorizadas em produção pelo
sistema de onde esta lib foi extraída (dezembro/2026), e anonimizados:

- CNPJ do emitente, CPF/nome/e-mail do tomador, `cIntContrib`, endereço e
  contato do emitente trocados por valores de teste — e os identificadores que
  carregam o CNPJ (`Id` da DPS e da NFS-e) recalculados com o CNPJ de teste;
- assinaturas e certificados removidos (a DPS assinada guarda só o esqueleto
  do bloco `<Signature>`, com marcadores no lugar de digest, assinatura e
  certificado).

Estrutura, ordem dos elementos, formatos de data e de número e o texto do
serviço são os do documento autorizado. É contra isso que a lib é comparada.
