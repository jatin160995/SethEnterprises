<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\Product;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class CatalogStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $active = Product::where('is_active', true);

        return [
            Stat::make('Active products', (clone $active)->count())
                ->description(Category::count().' categories')
                ->url(ProductResource::getUrl()),
            Stat::make('Low stock', (clone $active)->whereColumn('stock_qty', '<=', 'min_stock')->where('min_stock', '>', 0)->count())
                ->description('At or below the alert level')
                ->color('danger'),
            Stat::make('Missing sale price', (clone $active)->whereNull('sale_price')->count())
                ->description('Staff will see these without a price')
                ->color('warning'),
        ];
    }
}
