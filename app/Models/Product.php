<?php

namespace App\Models;

use App\Support\SearchText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'category_id', 'brand_id', 'model_no', 'name', 'auto_name', 'description',
        'hsn_code', 'gst_rate', 'unit', 'purchase_price', 'sale_price', 'mrp',
        'stock_qty', 'min_stock', 'rack_location', 'specs', 'is_active',
    ];

    /** Never serialise cost data by accident. */
    protected $hidden = ['purchase_price', 'search_text'];

    // Note: Filament fills forms via attributesToArray(), so purchase_price is added back for owners only
    // (see EditProduct and the table's View action). Staff never receive it, not even hidden in page state.

    /** Optional note stored with the price history row (e.g. "Bulk +8%"). */
    public ?string $priceChangeNote = null;

    protected function casts(): array
    {
        return [
            'specs' => 'array',
            'auto_name' => 'boolean',
            'is_active' => 'boolean',
            'purchase_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'mrp' => 'decimal:2',
            'gst_rate' => 'decimal:2',
            'stock_qty' => 'decimal:2',
            'min_stock' => 'decimal:2',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function priceHistories(): HasMany
    {
        return $this->hasMany(PriceHistory::class)->latest('id');
    }

    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            // Keep only filled parameter values.
            $product->specs = array_filter(
                $product->specs ?? [],
                fn ($value, $key) => $key !== '_' && $value !== null && $value !== '',
                ARRAY_FILTER_USE_BOTH,
            );
            if ($product->auto_name || blank($product->name)) {
                $product->name = $product->buildName();
            }
            $product->search_text = $product->buildSearchText();
        });

        static::created(fn (Product $product) => $product->logPriceChange(null, null));

        static::updated(function (Product $product) {
            if ($product->wasChanged(['purchase_price', 'sale_price'])) {
                $product->logPriceChange($product->getOriginal('purchase_price'), $product->getOriginal('sale_price'));
            }
        });
    }

    /** "Head | K | 36 inch | SS310 | 22 mm" – values of the fields marked "show in name". */
    public function specValues(bool $onlyNameFields = false): array
    {
        $values = [];
        foreach ($this->category?->fields ?? [] as $field) {
            if ($onlyNameFields && ! $field->show_in_name) {
                continue;
            }
            $display = $field->display($this->specs[$field->key] ?? null);
            if ($display !== null) {
                $values[$field->key] = $display;
            }
        }

        return $values;
    }

    public function buildName(): string
    {
        $category = $this->category;
        $specs = $this->specValues(onlyNameFields: true);

        if ($category?->name_template) {
            $tokens = ['{category}' => $category->name, '{brand}' => $this->brand?->name, '{model}' => $this->model_no];
            foreach ($category->fields as $field) {
                $tokens['{'.$field->key.'}'] = $specs[$field->key] ?? null;
            }
            $name = strtr($category->name_template, array_map(fn ($v) => (string) $v, $tokens));
        } else {
            $name = implode(' ', array_filter([$category?->name, $this->model_no, ...array_values($specs)]));
            if ($this->brand) {
                $name .= ' - '.$this->brand->name;
            }
        }

        // Tidy up gaps left by empty tokens.
        $name = preg_replace('/\s+/', ' ', $name);
        $name = preg_replace('/\s*-\s*$/', '', trim($name));

        return $name !== '' ? $name : 'Untitled product';
    }

    public function buildSearchText(): string
    {
        // The full name is kept only as spaced words; its parts are added (spaced and squashed) below.
        return ' '.SearchText::normalise($this->name).SearchText::build([
            $this->category?->name, $this->brand?->name, $this->model_no,
            $this->hsn_code, $this->description, $this->rack_location,
            ...array_values($this->specValues()),
        ]);
    }

    /** Every search word must appear somewhere in the product. */
    public function scopeSearch(Builder $query, ?string $search): Builder
    {
        foreach (SearchText::terms((string) $search) as $term) {
            $query->where('search_text', 'like', '%'.$term.'%');
        }

        return $query;
    }

    public function getMarginPercentAttribute(): ?float
    {
        if (! $this->purchase_price || ! $this->sale_price || (float) $this->purchase_price == 0.0) {
            return null;
        }

        return round(((float) $this->sale_price - (float) $this->purchase_price) / (float) $this->purchase_price * 100, 1);
    }

    protected function logPriceChange(mixed $oldPurchase, mixed $oldSale): void
    {
        if ($this->purchase_price === null && $this->sale_price === null) {
            return;
        }

        $this->priceHistories()->create([
            'user_id' => auth()->id(),
            'old_purchase_price' => $oldPurchase,
            'new_purchase_price' => $this->purchase_price,
            'old_sale_price' => $oldSale,
            'new_sale_price' => $this->sale_price,
            'note' => $this->priceChangeNote ?? ($this->wasRecentlyCreated ? 'Created' : null),
        ]);
        $this->priceChangeNote = null;
    }
}
