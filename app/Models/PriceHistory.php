<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PriceHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'product_id', 'user_id', 'old_purchase_price', 'new_purchase_price',
        'old_sale_price', 'new_sale_price', 'old_wholesale_price', 'new_wholesale_price', 'note',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
