<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Support\Access;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class PriceHistoriesRelationManager extends RelationManager
{
    protected static string $relationship = 'priceHistories';

    protected static ?string $title = 'Price history';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Access::owner();
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $money = fn (TextColumn $c) => $c->money('INR', locale: 'en_IN')->alignEnd()->placeholder('—');

        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('d M Y, h:i a'),
                $money(TextColumn::make('old_purchase_price')->label('Purchase was')),
                $money(TextColumn::make('new_purchase_price')->label('Purchase now')),
                $money(TextColumn::make('old_sale_price')->label('Sale was')),
                $money(TextColumn::make('new_sale_price')->label('Sale now')->weight('bold')),
                $money(TextColumn::make('old_wholesale_price')->label('Wholesale was')),
                $money(TextColumn::make('new_wholesale_price')->label('Wholesale now')),
                TextColumn::make('user.name')->label('By')->placeholder('System'),
                TextColumn::make('note')->placeholder('Edited')->wrap(),
            ]);
    }
}
