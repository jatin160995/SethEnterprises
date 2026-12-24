<?php

namespace App\Filament\Resources\Products\Tables;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\Schemas\ProductForm;
use App\Models\CategoryField;
use App\Models\Product;
use App\Support\Access;
use App\Support\ProductSpreadsheet;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['category.fields', 'brand']))
            ->searchable()
            ->searchUsing(fn (Builder $query, string $search) => $query->search($search))
            ->searchPlaceholder('Search: k 36 ss310 thermotech')
            ->persistSearchInSession()
            ->persistFiltersInSession()
            ->columns([
                TextColumn::make('name')
                    ->sortable()
                    ->wrap()
                    ->weight('medium'),
                TextColumn::make('category.name')->label('Category')->badge()->sortable()->toggleable(),
                TextColumn::make('specs_summary')
                    ->label('Parameters')
                    ->state(fn (Product $record) => implode(' · ', $record->specValues()))
                    ->wrap()
                    ->color('gray')
                    ->toggleable(),
                TextColumn::make('purchase_price')->label('Purchase')
                    ->money('INR', locale: 'en_IN')->sortable()->alignEnd()
                    ->visible(fn () => Access::owner()),
                TextColumn::make('sale_price')->label('Sale price')
                    ->money('INR', locale: 'en_IN')->sortable()->alignEnd()->weight('bold')
                    ->description(fn (Product $record) => '/ '.$record->unit),
                TextColumn::make('wholesale_price')->label('Wholesale')
                    ->money('INR', locale: 'en_IN')->sortable()->alignEnd()->placeholder('—')
                    ->toggleable(),
                TextColumn::make('margin')
                    ->label('Margin')
                    ->state(fn (Product $record) => $record->margin_percent)
                    ->suffix('%')
                    ->alignEnd()
                    ->color(fn ($state) => $state === null ? 'gray' : ($state < 10 ? 'danger' : 'success'))
                    ->visible(fn () => Access::owner())
                    ->toggleable(),
                TextColumn::make('mrp')->label('MRP')->money('INR', locale: 'en_IN')->alignEnd()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('gst_rate')->label('GST %')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('hsn_code')->label('HSN')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stock_qty')->label('Stock')
                    ->numeric(decimalPlaces: 0)->sortable()->alignEnd()
                    ->color(fn (Product $record) => $record->stock_qty <= $record->min_stock ? 'danger' : null)
                    ->toggleable(),
                TextColumn::make('rack_location')->label('Rack')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')->label('Updated')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('category_id')->label('Category')->relationship('category', 'name')->preload()->multiple(),
                SelectFilter::make('brand_id')->label('Brand')->relationship('brand', 'name')->searchable()->preload()->multiple(),
                ...self::parameterFilters(),
                Filter::make('low_stock')->label('Low stock only')->toggle()
                    ->query(fn (Builder $query) => $query->whereColumn('stock_qty', '<=', 'min_stock')),
                Filter::make('no_sale_price')->label('Missing sale price')->toggle()
                    ->query(fn (Builder $query) => $query->whereNull('sale_price')),
                TernaryFilter::make('is_active')->label('Active')->default(true),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(4)
            ->recordUrl(fn (Product $record) => Access::owner() ? ProductResource::getUrl('edit', ['record' => $record]) : null)
            ->recordAction(fn () => Access::owner() ? null : 'view')
            ->recordActions([
                ViewAction::make()
                    ->mutateRecordDataUsing(function (array $data, Product $record) {
                        // attributesToArray() drops the hidden purchase price; add it back for the owner only.
                        if (Access::owner()) {
                            $data['purchase_price'] = $record->purchase_price;
                        }
                        $data['specs'] = ProductForm::specsState($record->category_id, $record->specs);

                        return $data;
                    })
                    ->hidden(fn () => Access::owner()),
                ActionGroup::make([
                    EditAction::make(),
                    ReplicateAction::make()
                        ->label('Duplicate')
                        ->modalDescription('Creates a copy (same prices and parameters) and opens it so you can change length, type, etc.')
                        ->excludeAttributes(['search_text'])
                        ->successRedirectUrl(fn (Product $replica) => ProductResource::getUrl('edit', ['record' => $replica])),
                    DeleteAction::make(),
                ])->visible(fn () => Access::owner()),
            ])
            ->toolbarActions([
                BulkAction::make('exportSelected')
                    ->label('Export selected (price list)')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->action(fn (Collection $records) => response()
                        ->download(ProductSpreadsheet::export($records, full: false), 'price-list-'.now()->format('Y-m-d').'.xlsx')
                        ->deleteFileAfterSend()),
                BulkActionGroup::make([
                    self::bulkPriceUpdate(),
                    DeleteBulkAction::make(),
                ])->visible(fn () => Access::owner()),
            ]);
    }

    /** One dropdown filter per "Show as filter" parameter, merged across categories by key. */
    private static function parameterFilters(): array
    {
        return CategoryField::query()
            ->where('type', 'select')
            ->where('is_filterable', true)
            ->orderBy('sort_order')
            ->get()
            ->groupBy('key')
            ->map(function ($fields, string $key) {
                $options = $fields->flatMap(fn ($f) => $f->options ?? [])->unique()->values()->all();

                return SelectFilter::make("spec_{$key}")
                    ->label($fields->first()->label)
                    ->options(array_combine($options, $options))
                    ->multiple()
                    ->query(fn (Builder $query, array $data) => filled($data['values'] ?? null)
                        ? $query->whereIn("specs->{$key}", $data['values'])
                        : $query);
            })
            ->values()
            ->all();
    }

    private static function bulkPriceUpdate(): BulkAction
    {
        return BulkAction::make('updatePrices')
            ->label('Update prices')
            ->icon(Heroicon::OutlinedCurrencyRupee)
            ->color('warning')
            ->modalDescription('Applies to all selected products. Every change is kept in the price history.')
            ->schema([
                Select::make('mode')
                    ->label('What to do')
                    ->options([
                        'sale_percent' => 'Change sale price by %',
                        'purchase_percent' => 'Change purchase price by %',
                        'wholesale_percent' => 'Change wholesale price by %',
                        'both_percent' => 'Change purchase and sale price by %',
                        'sale_amount' => 'Change sale price by ₹ amount',
                        'margin' => 'Set sale price = purchase price + margin %',
                    ])
                    ->default('sale_percent')
                    ->required()
                    ->live(),
                TextInput::make('value')
                    ->label(fn (Get $get) => match ($get('mode')) {
                        'sale_amount' => 'Amount in ₹ (use minus to reduce)',
                        'margin' => 'Margin %',
                        default => 'Percent (use minus to reduce, e.g. -5)',
                    })
                    ->numeric()
                    ->required(),
                Select::make('round_to')
                    ->label('Round sale / wholesale price to nearest')
                    ->options(['0' => 'No rounding', '1' => '₹1', '5' => '₹5', '10' => '₹10'])
                    ->default('1')
                    ->required(),
            ])
            ->action(function (Collection $records, array $data) {
                $value = (float) $data['value'];
                $round = (int) $data['round_to'];
                $roundSale = fn (float $price) => $round > 0 ? round($price / $round) * $round : round($price, 2);
                $skipped = 0;

                foreach ($records as $product) {
                    $purchase = $product->purchase_price === null ? null : (float) $product->purchase_price;
                    $sale = $product->sale_price === null ? null : (float) $product->sale_price;
                    $wholesale = $product->wholesale_price === null ? null : (float) $product->wholesale_price;

                    switch ($data['mode']) {
                        case 'sale_percent':
                            $sale = $sale === null ? null : $roundSale($sale * (1 + $value / 100));
                            break;
                        case 'purchase_percent':
                            $purchase = $purchase === null ? null : round($purchase * (1 + $value / 100), 2);
                            break;
                        case 'wholesale_percent':
                            $wholesale = $wholesale === null ? null : $roundSale($wholesale * (1 + $value / 100));
                            break;
                        case 'both_percent':
                            $purchase = $purchase === null ? null : round($purchase * (1 + $value / 100), 2);
                            $sale = $sale === null ? null : $roundSale($sale * (1 + $value / 100));
                            break;
                        case 'sale_amount':
                            $sale = $sale === null ? null : $roundSale($sale + $value);
                            break;
                        case 'margin':
                            $sale = $purchase === null ? $sale : $roundSale($purchase * (1 + $value / 100));
                            break;
                    }

                    if (($sale !== null && $sale < 0) || ($purchase !== null && $purchase < 0) || ($wholesale !== null && $wholesale < 0)) {
                        $skipped++;

                        continue;
                    }

                    $product->purchase_price = $purchase;
                    $product->sale_price = $sale;
                    $product->wholesale_price = $wholesale;
                    $product->priceChangeNote = 'Bulk: '.str_replace('_', ' ', $data['mode']).' '.$value;
                    $product->save();
                }

                Notification::make()
                    ->title('Prices updated for '.($records->count() - $skipped).' products')
                    ->body($skipped ? "{$skipped} skipped because the price would go below zero." : null)
                    ->success()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }
}
