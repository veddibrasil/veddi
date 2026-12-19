<?php

namespace App\Services\Fiscal;

final readonly class TaxSuggestionDTO
{
    public function __construct(public array $fields, public string $confidence, public string $source, public string $reason) {}
}
