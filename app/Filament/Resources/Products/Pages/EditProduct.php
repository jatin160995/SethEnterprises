<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\Schemas\ProductForm;
use App\Support\Access;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // Purchase price is a hidden attribute on the model; only the owner gets it in the form.
        if (Access::owner()) {
            $data['purchase_price'] = $this->record->purchase_price;
        }
        $data['specs'] = ProductForm::specsState($this->record->category_id, $this->record->specs);

        return $data;
    }
}
