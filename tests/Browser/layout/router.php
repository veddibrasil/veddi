<?php

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path !== '/' && is_file(dirname(__DIR__, 3).'/public'.$path)) {
    return false;
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$app = require __DIR__.'/boot.php';
$app->handleRequest(\Illuminate\Http\Request::capture());
