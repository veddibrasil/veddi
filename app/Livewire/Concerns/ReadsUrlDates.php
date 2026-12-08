<?php

namespace App\Livewire\Concerns;

use Carbon\CarbonInterface;

trait ReadsUrlDates
{
    /** Data que veio da URL só vale no formato do campo (Y-m-d); senão usa o padrão. */
    protected function urlDate(string $value, CarbonInterface $default): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false
            ? $value
            : $default->format('Y-m-d');
    }
}
