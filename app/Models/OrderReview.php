<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Avaliação do cliente (N5): uma por pedido. */
class OrderReview extends Model
{
    use BelongsToCompany;

    public const TAGS = ['Comida quente', 'Entrega rápida', 'Boa embalagem', 'Pedido incompleto', 'Atraso'];

    protected $fillable = [
        'company_id', 'branch_id', 'order_id', 'customer_id', 'driver_id', 'rating', 'delivery_rating',
        'comment', 'tags', 'channel', 'google_redirect_clicked_at', 'manager_reply', 'replied_by', 'replied_at',
    ];

    protected $casts = [
        'rating' => 'integer',
        'delivery_rating' => 'integer',
        'tags' => 'array',
        'google_redirect_clicked_at' => 'datetime',
        'replied_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderReviewItem::class);
    }

    public function repliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by');
    }
}
