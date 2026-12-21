<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    protected $fillable = ['name', 'name_template', 'default_hsn', 'default_gst_rate', 'default_unit'];

    public function fields(): HasMany
    {
        return $this->hasMany(CategoryField::class)->orderBy('sort_order');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** Called after the category or its fields change: names and search text depend on them. */
    public function rebuildProducts(): void
    {
        $this->unsetRelation('fields');
        $this->products()->with(['category.fields', 'brand'])->each(fn (Product $p) => $p->saveQuietly());
    }
}
