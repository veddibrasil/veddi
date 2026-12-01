<?php

// ConnectTEF falso: aceita pagamento, fila e impressão.
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents(__DIR__.'/stub.log', date('c').' '.$_SERVER['REQUEST_METHOD'].' '.$path.' '.file_get_contents('php://input')."\n", FILE_APPEND);
http_response_code(202);
echo json_encode(['aceito' => true, 'targets' => [['status' => 'enviado']]]);
