<?php

$app = require __DIR__.'/../Browser/layout/boot.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Laravel's exception renderer can return a zero status in standalone PHP scripts.
// Operational harnesses must fail closed instead of continuing with incomplete fixtures.
set_exception_handler(function (\Throwable $exception): never {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage().PHP_EOL);
    exit(1);
});

return $app;
