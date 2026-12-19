<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class OrderReviewItem extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'order_review_id', 'product_id', 'rating'];

    protected $casts = ['rating' => 'integer'];
}
