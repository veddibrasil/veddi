<?php

/**
 * Credenciadoras conhecidas, pelo valor de `adquirente` que o ConnectTEF envia (maiúsculas).
 * CNPJ só entra depois de confirmado com a credenciadora: não preencher de memória.
 * Adquirente fora desta lista: a maquininha fica ativa, a NFC-e sai sem CNPJ e a operação é avisada.
 */
return [
    'REDE' => ['name' => 'Redecard Instituição de Pagamento S.A.', 'cnpj' => '01425787000104'],
];
