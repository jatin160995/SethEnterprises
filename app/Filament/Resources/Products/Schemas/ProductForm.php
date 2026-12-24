<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Models\Category;
use App\Support\Access;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class ProductForm
{
    public const UNITS = ['pcs' => 'pcs', 'mtr' => 'mtr', 'set' => 'set', 'kg' => 'kg', 'roll' => 'roll'];

    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Product')
                ->columns(4)
                ->schema([
                    Select::make('category_id')
                        ->label('Category')
                        ->relationship('category', 'name')
                        ->required()
                        ->preload()
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(function (Get $get, Set $set, $state) {
                            $set('specs', self::specsState($state));
                            if ($category = Category::find($state)) {
                                $set('unit', $category->default_unit);
                                $set('hsn_code', $get('hsn_code') ?: $category->default_hsn);
                                $set('gst_rate', $get('gst_rate') ?: $category->default_gst_rate);
                            }
                        }),
                    Select::make('brand_id')
                        ->label('Brand')
                        ->relationship('brand', 'name')
                        ->searchable()
                        ->preload()
                        ->createOptionForm([TextInput::make('name')->required()->unique('brands', 'name')]),
                    TextInput::make('model_no')->label('Model no.')->placeholder('M-6, TC-19')->maxLength(50),
                    Toggle::make('auto_name')->label('Build name automatically')->default(true)->live()->inline(false),
                    TextInput::make('name')
                        ->columnSpanFull()
                        ->maxLength(255)
                        ->disabled(fn (Get $get) => (bool) $get('auto_name'))
                        ->dehydrated(fn (Get $get) => ! $get('auto_name'))
                        ->required(fn (Get $get) => ! $get('auto_name'))
                        ->placeholder('Built from category, model, parameters and brand when saved'),
                ]),

            Section::make('Parameters')
                ->key('parameters')
                ->description(fn (Get $get) => Category::find($get('category_id'))?->name)
                ->columns(4)
                ->visible(fn (Get $get) => filled($get('category_id')))
                ->schema(fn (Get $get) => self::specFields($get('category_id'))),

            Section::make('Price')
                ->columns(4)
                ->schema([
                    TextInput::make('purchase_price')->label('Purchase price')->numeric()->minValue(0)->prefix('₹')
                        ->visible(fn () => Access::owner())
                        ->helperText('Only the owner can see this'),
                    TextInput::make('sale_price')->label('Sale price')->numeric()->minValue(0)->prefix('₹'),
                    TextInput::make('wholesale_price')->label('Wholesale price')->numeric()->minValue(0)->prefix('₹')
                        ->helperText('For business customers'),
                    TextInput::make('mrp')->label('MRP')->numeric()->minValue(0)->prefix('₹'),
                    Select::make('unit')->options(self::UNITS)->default('pcs')->required()->selectablePlaceholder(false)
                        ->helperText('Price is per this unit'),
                    TextInput::make('gst_rate')->label('GST %')->numeric()->minValue(0)->maxValue(100)->suffix('%'),
                    TextInput::make('hsn_code')->label('HSN code')->maxLength(20),
                ]),

            Section::make('Stock')
                ->columns(4)
                ->collapsible()
                ->schema([
                    TextInput::make('stock_qty')->label('In stock')->numeric()->default(0),
                    TextInput::make('min_stock')->label('Alert below')->numeric()->default(0),
                    TextInput::make('rack_location')->label('Rack / shelf')->maxLength(50),
                    Toggle::make('is_active')->label('Active')->default(true)->inline(false),
                    Textarea::make('description')->rows(2)->columnSpanFull(),
                ]),
        ]);
    }

    /**
     * Form state for "specs" with every parameter key present. An empty PHP array reaches the browser
     * as a JS array, where a parameter called "length" would read the array's own .length (0).
     */
    public static function specsState(?int $categoryId, ?array $specs = []): array
    {
        $keys = Category::find($categoryId)?->fields()->pluck('key')->all() ?? [];

        return array_merge(array_fill_keys($keys, null), $specs ?? []) ?: ['_' => null];
    }

    /** The category's own parameters, stored in the product's "specs" JSON column. */
    public static function specFields(?int $categoryId): array
    {
        $category = Category::with('fields')->find($categoryId);
        if (! $category) {
            return [];
        }

        return $category->fields->map(function ($field) {
            $name = "specs.{$field->key}";

            $input = match ($field->type) {
                'select' => Select::make($name)
                    ->options(array_combine($field->options ?? [], $field->options ?? []))
                    ->searchable()
                    ->helperText(empty($field->options) ? 'No choices yet: add them under Setup > Categories' : null),
                'number' => TextInput::make($name)->numeric()->suffix($field->unit),
                default => TextInput::make($name)->suffix($field->unit),
            };

            return $input->label($field->label)->required($field->is_required);
        })->all();
    }
}
