<?php

namespace App\Filament\Resources\Categories\Pages;

use App\Filament\Resources\Categories\CategoryResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditCategory extends EditRecord
{
    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->disabled(fn () => $this->record->products()->exists()),
        ];
    }

    /** Parameters or the name pattern may have changed: refresh product names and search text. */
    protected function afterSave(): void
    {
        $this->record->rebuildProducts();
    }
}
