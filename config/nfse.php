<?php

/*
|--------------------------------------------------------------------------
| NFS-e — Padrão Nacional (Sistema Nacional NFS-e)
|--------------------------------------------------------------------------
|
| Emissão de Nota Fiscal de Serviço eletrônica no padrão nacional (NFS-e),
| conforme o leiaute publicado pela Secretaria-Executiva do CGNFS-e.
|
| Publique este arquivo com:
|   php artisan vendor:publish --tag=nfse-config
|
*/

return [

    // 1 = Produção, 2 = Homologação (produção restrita)
    'ambiente' => (int) env('NFSE_AMBIENTE', 2),

    // Fuso em que dhEmi e dCompet são escritos na DPS. Use o do
    // estabelecimento emissor: os dois campos precisam sair do mesmo fuso, ou
    // um fato gerador de madrugada produz competência um dia à frente da
    // emissão e a Sefin rejeita com E0015.
    'timezone' => env('NFSE_TIMEZONE', 'America/Bahia'),

    // Sefin Nacional: emissão de DPS, consulta de NFS-e e registro de eventos
    /*
    | finNFSe (NT 009/2026): a produção restrita já exige o elemento, e a
    | produção o recusa (E1235) enquanto não migrar para o leiaute novo. Sem
    | valor, ele é enviado só no ambiente 2. true/false forçam o envio ou a
    | omissão quando a produção mudar.
    */
    'dps' => [
        'fin_nfse' => env('NFSE_DPS_FIN_NFSE') === null ? null : filter_var(env('NFSE_DPS_FIN_NFSE'), FILTER_VALIDATE_BOOLEAN),
    ],

    'urls' => [
        1 => env('NFSE_URL_PRODUCAO', 'https://sefin.nfse.gov.br/SefinNacional'),
        2 => env('NFSE_URL_HOMOLOGACAO', 'https://sefin.producaorestrita.nfse.gov.br/SefinNacional'),
    ],

    // Ambiente de Dados Nacional: parametrização municipal (alíquotas, convênio)
    'urls_adn' => [
        1 => env('NFSE_ADN_URL_PRODUCAO', 'https://adn.nfse.gov.br'),
        2 => env('NFSE_ADN_URL_HOMOLOGACAO', 'https://adn.producaorestrita.nfse.gov.br'),
    ],

    'certificado' => [
        // Certificado A1 (e-CNPJ) com EKU "Autenticação Cliente". Nunca versionar.
        'path' => env('NFSE_CERT_PATH', storage_path('app/private/certificados/nfse.pfx')),
        'senha' => env('NFSE_CERT_SENHA'),
        // O A1 vence em 1 ano; alertar os admins com esta antecedência.
        'alerta_expiracao_dias' => (int) env('NFSE_CERT_ALERTA_DIAS', 30),
    ],

    'emissao' => [
        // Kill-switch: enquanto false, nenhuma nota é emitida automaticamente.
        'habilitada' => (bool) env('NFSE_HABILITADA', false),
        // Identificação do sistema emissor enviada em verAplic.
        'ver_aplic' => env('NFSE_VER_APLIC', 'nfse-nacional-php'),
        'serie' => env('NFSE_SERIE', '00001'),
        // A Sefin rejeita (E0008) quando dhEmi cai no mesmo segundo do
        // processamento, ainda que os relógios estejam sincronizados.
        // Este recuo mínimo garante que a emissão seja sempre anterior.
        'margem_dh_emi_segundos' => (int) env('NFSE_MARGEM_DH_EMI', 60),
    ],

    'emitente' => [
        'cnpj' => env('NFSE_EMITENTE_CNPJ'),
        // Inscrição municipal real da empresa. É usada para exibição no
        // DANFSe; o envio na DPS é controlado separadamente abaixo.
        'inscricao_municipal' => env('NFSE_EMITENTE_IM'),
        // Enviar a IM dentro da DPS só é possível depois que o município
        // registrar as informações complementares do contribuinte no CNC do
        // Sistema Nacional. Antes disso a Sefin rejeita toda emissão com
        // E0120 ("IM do prestador não deve ser informado").
        'enviar_im_na_dps' => (bool) env('NFSE_EMITENTE_ENVIAR_IM', false),
        'razao_social' => env('NFSE_EMITENTE_RAZAO_SOCIAL'),
        // Código IBGE do município do emitente (7 dígitos).
        'cod_municipio' => env('NFSE_EMITENTE_COD_MUNICIPIO'),
        'endereco' => [
            'logradouro' => env('NFSE_EMITENTE_LOGRADOURO'),
            'numero' => env('NFSE_EMITENTE_NUMERO'),
            'complemento' => env('NFSE_EMITENTE_COMPLEMENTO'),
            'bairro' => env('NFSE_EMITENTE_BAIRRO'),
            'cep' => env('NFSE_EMITENTE_CEP'),
            'uf' => env('NFSE_EMITENTE_UF'),
        ],
        'fone' => env('NFSE_EMITENTE_FONE'),
        'email' => env('NFSE_EMITENTE_EMAIL'),
    ],

    'regime' => [
        // 1 - Não Optante; 2 - MEI; 3 - ME/EPP
        'op_simp_nac' => (int) env('NFSE_OP_SIMP_NAC', 3),
        // Obrigatório quando op_simp_nac = 3 (regra E0166).
        // 1 - Tributos federais e municipal pelo SN;
        // 2 - Federais pelo SN e ISSQN por fora; 3 - Todos por fora do SN.
        'reg_ap_trib_sn' => (int) env('NFSE_REG_AP_TRIB_SN', 1),
        // 0 - Nenhum regime especial de tributação municipal.
        'reg_esp_trib' => (int) env('NFSE_REG_ESP_TRIB', 0),
        // 1 - Não Retido; 2 - Retido pelo Tomador; 3 - Retido pelo Intermediário
        'tp_ret_issqn' => (int) env('NFSE_TP_RET_ISSQN', 1),
        // Alíquota do ISSQN (%). Só é enviada na DPS quando há retenção
        // (tp_ret_issqn 2 ou 3), cenário em que o mínimo aceito é 1,8%.
        // Sem retenção, informá-la é rejeitado (E0625).
        'p_aliq' => env('NFSE_P_ALIQ'),
        // Percentual aproximado dos tributos do Simples (Lei 12.741/2012).
        // Quando null, a DPS informa indTotTrib = 0 (não declarar estimativa).
        'p_tot_trib_sn' => env('NFSE_P_TOT_TRIB_SN'),
    ],

    // Consulta pública da nota — destino do QR Code impresso no DANFSe.
    'urls_consulta_publica' => [
        1 => env('NFSE_URL_CONSULTA_PRODUCAO', 'https://www.nfse.gov.br/consultapublica'),
        2 => env('NFSE_URL_CONSULTA_HOMOLOGACAO', 'https://www.producaorestrita.nfse.gov.br/consultapublica'),
    ],

    'cancelamento' => [
        // Códigos de rejeição que significam "prazo de cancelamento direto
        // esgotado" e autorizam escalar para o pedido de análise fiscal
        // (evento 101103). Preencher conforme os códigos observados em
        // produção: diante de um erro fora desta lista o sistema não
        // escalona sozinho, para não abrir pedido indevido ao fisco.
        'codigos_prazo_expirado' => array_filter(
            explode(',', (string) env('NFSE_CODIGOS_PRAZO_EXPIRADO', ''))
        ),
    ],

];
