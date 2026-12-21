<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CategoryField extends Model
{
    public const TYPES = ['select' => 'Dropdown', 'text' => 'Text', 'number' => 'Number'];

    protected $fillable = [
        'category_id', 'label', 'key', 'type', 'options', 'unit',
        'is_required', 'is_filterable', 'show_in_name', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'is_required' => 'boolean',
            'is_filterable' => 'boolean',
            'show_in_name' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** The value as shown in names and lists, with its unit (e.g. "22 mm"). */
    public function display(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->unit && $this->type === 'number' ? "{$value} {$this->unit}" : (string) $value;
    }
}
