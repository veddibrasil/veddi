<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Services\Catalog\ProductPriceResolver;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Preço por horário (Happy Hour). days_of_week usa Carbon::dayOfWeek (0 = domingo). Janela que
 * cruza a meia-noite (22:00–02:00) pertence ao dia em que começa: sexta 22h até sábado 2h.
 */
class PriceSchedule extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'branch_id', 'name', 'days_of_week', 'starts_at', 'ends_at', 'channels', 'active'];

    protected $casts = [
        'days_of_week' => 'array',
        'channels' => 'array',
        'active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saved(fn (self $model) => ProductPriceResolver::changed($model->company_id));
        static::deleted(fn (self $model) => ProductPriceResolver::changed($model->company_id));
    }

    public function items(): HasMany
    {
        return $this->hasMany(PriceScheduleItem::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function appliesToChannel(string $channel): bool
    {
        $channels = array_values(array_filter((array) $this->channels));

        return $channels === [] || in_array($channel, $channels, true);
    }

    public function isActiveAt(CarbonInterface $at): bool
    {
        if (! $this->active) {
            return false;
        }

        $days = array_map('intval', (array) $this->days_of_week);
        $start = substr((string) $this->starts_at, 0, 5);
        $end = substr((string) $this->ends_at, 0, 5);
        $now = $at->format('H:i');

        if ($start === $end) {
            return in_array($at->dayOfWeek, $days, true);
        }

        if ($start < $end) {
            return in_array($at->dayOfWeek, $days, true) && $now >= $start && $now < $end;
        }

        // Cruza a meia-noite: antes da meia-noite vale o dia de hoje; depois, o dia anterior.
        if ($now >= $start) {
            return in_array($at->dayOfWeek, $days, true);
        }

        return $now < $end && in_array(($at->dayOfWeek + 6) % 7, $days, true);
    }
}
