<?php

namespace App\Filament\Resources\Categories\Schemas;

use App\Models\CategoryField;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class CategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Category')
                ->columns(4)
                ->schema([
                    TextInput::make('name')->required()->unique(ignoreRecord: true)->maxLength(100)->columnSpan(2),
                    Select::make('default_unit')->options(['pcs' => 'pcs', 'mtr' => 'mtr', 'set' => 'set', 'kg' => 'kg', 'roll' => 'roll'])
                        ->default('pcs')->required()->selectablePlaceholder(false),
                    TextInput::make('default_gst_rate')->label('Default GST %')->numeric()->minValue(0)->maxValue(100),
                    TextInput::make('default_hsn')->label('Default HSN code')->maxLength(20),
                    TextInput::make('name_template')
                        ->label('Product name pattern (optional)')
                        ->columnSpan(3)
                        ->placeholder('{category} {construction} {tc_type} {length} {sheath} - {brand}')
                        ->helperText('Leave empty to use: category, model no, parameters marked "Use in name", then brand. Tokens: {category} {brand} {model} and any parameter key below.'),
                ]),

            Section::make('Parameters')
                ->description('The columns this category needs. Use dropdowns wherever possible: free text like "SS310" vs "SS 310" makes search and filters unreliable.')
                ->schema([
                    Repeater::make('fields')
                        ->hiddenLabel()
                        ->relationship()
                        ->orderColumn('sort_order')
                        ->reorderableWithDragAndDrop()
                        ->collapsible()
                        ->itemLabel(fn (array $state) => ($state['label'] ?? null) ?: 'New parameter')
                        ->addActionLabel('Add parameter')
                        ->columns(6)
                        ->defaultItems(0)
                        ->schema([
                            TextInput::make('label')->required()->maxLength(60)->columnSpan(2)
                                ->live(onBlur: true)
                                ->afterStateUpdated(function (Get $get, Set $set, ?string $state, ?CategoryField $record) {
                                    if (! $record && blank($get('key'))) {
                                        $set('key', Str::snake(Str::slug((string) $state, ' ')));
                                    }
                                }),
                            TextInput::make('key')
                                ->required()->maxLength(40)->distinct()
                                ->regex('/^[a-z][a-z0-9_]*$/')
                                ->validationMessages(['regex' => 'Use lowercase letters, numbers and _ only.'])
                                ->helperText(fn (?CategoryField $record) => $record ? 'Fixed once saved: products store values under it.' : 'Used in the name pattern.')
                                ->disabled(fn (?CategoryField $record) => (bool) $record)
                                ->dehydrated(fn (?CategoryField $record) => ! $record),
                            Select::make('type')->options(CategoryField::TYPES)->default('select')->required()->live()->selectablePlaceholder(false),
                            TextInput::make('unit')->placeholder('mm, inch, mtr')->maxLength(15),
                            TagsInput::make('options')
                                ->label('Dropdown choices')
                                ->placeholder('Type a choice and press Enter')
                                ->columnSpanFull()
                                ->reorderable()
                                ->visible(fn (Get $get) => $get('type') === 'select')
                                ->required(fn (Get $get) => $get('type') === 'select'),
                            Toggle::make('show_in_name')->label('Use in name')->default(true)->columnSpan(2),
                            Toggle::make('is_filterable')->label('Show as filter')->default(true)->columnSpan(2)
                                ->helperText('Dropdown parameters only'),
                            Toggle::make('is_required')->label('Required')->columnSpan(2),
                        ]),
                ]),
        ]);
    }
}
