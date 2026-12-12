<?php

$app = require __DIR__.'/../../Support/isolated-console.php';
require __DIR__.'/seed.php';
file_put_contents(getenv('SC').'/seed.ready', 'ready');
