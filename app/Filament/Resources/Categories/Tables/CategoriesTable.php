<?php

namespace App\Filament\Resources\Categories\Tables;

use App\Models\Category;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CategoriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->weight('bold'),
                TextColumn::make('fields.label')->label('Parameters')->badge()->limitList(6)->expandableLimitedList(),
                TextColumn::make('products_count')->counts('products')->label('Products')->sortable(),
                TextColumn::make('default_gst_rate')->label('GST %')->toggleable(),
                TextColumn::make('default_hsn')->label('HSN')->toggleable(),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->disabled(fn (Category $record) => $record->products()->exists())
                    ->tooltip(fn (Category $record) => $record->products()->exists() ? 'Move or delete its products first' : null),
            ]);
    }
}
