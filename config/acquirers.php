<?php

/**
 * Credenciadoras conhecidas, para a NFC-e (nome e CNPJ). A chave e os apelidos são comparados com o `adquirente`
 * que o ConnectTEF envia, sem acento, caixa, espaço ou pontuação (App\Support\CardTerminal\Acquirers).
 * CNPJ só entra depois de conferido em fonte oficial da credenciadora: não preencher de memória nem de agregador.
 * Adquirente fora desta lista: a maquininha fica ativa, a NFC-e sai sem CNPJ e o log avisa.
 * `remote_abort`: a remoção da fila também tira a cobrança da tela (FAQ do ConnectTEF: só PagBank e Stone).
 */
return [
    // Conferido em userede.com.br antes de 03/12/2026 (o site recusou a reconferência nesta data).
    'REDE' => ['name' => 'Redecard Instituição de Pagamento S.A.', 'cnpj' => '01425787000104', 'aliases' => ['REDECARD']],
    // Rodapé de mercadopago.com.br (03/12/2026).
    'MERCADOPAGO' => ['name' => 'Mercado Pago Instituição de Pagamento Ltda.', 'cnpj' => '10573521000191', 'aliases' => ['MERCADOPAGOPOINT']],
    // Rodapé de cielo.com.br (03/12/2026).
    'CIELO' => ['name' => 'Cielo S.A. - Instituição de Pagamento', 'cnpj' => '01027058000191'],
    // Rodapé de stone.com.br (03/12/2026).
    'STONE' => ['name' => 'Stone Instituição de Pagamento S.A.', 'cnpj' => '16501555000157', 'remote_abort' => true],
    // Rodapé de pagbank.com.br (03/12/2026).
    'PAGSEGURO' => ['name' => 'PagSeguro Internet Instituição de Pagamento S.A.', 'cnpj' => '08561701000101', 'aliases' => ['PAGBANK'], 'remote_abort' => true],
    // Rodapé de site.getnet.com.br (03/12/2026); a razão social completa não aparece lá.
    'GETNET' => ['name' => 'Getnet', 'cnpj' => '10440482000154'],
    // Termos de uso de fiserv.com.br; bin.com.br declara a Bin como marca da Fiserv (03/12/2026).
    'FISERV' => ['name' => 'Fiserv do Brasil Instituição de Pagamento Ltda.', 'cnpj' => '04962772000165', 'aliases' => ['BIN', 'FIRSTDATA']],
    // Rodapé de safrapay.com.br: produto do Banco Safra (03/12/2026).
    'SAFRAPAY' => ['name' => 'Banco Safra S.A.', 'cnpj' => '58160789000128', 'aliases' => ['SAFRA']],
    // Rodapé de cappta.com.br (03/12/2026).
    'CAPPTA' => ['name' => 'Cappta Instituição de Pagamento S.A.', 'cnpj' => '13966572000171'],
];
