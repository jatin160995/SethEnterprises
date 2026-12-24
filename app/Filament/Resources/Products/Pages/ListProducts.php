<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Category;
use App\Support\Access;
use App\Support\ProductSpreadsheet;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportSale')
                ->label('Price list')
                ->tooltip('Excel of the products currently shown (search and filters apply). Sale and wholesale prices, no purchase prices.')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(fn () => $this->download(full: false)),

            ActionGroup::make([
                Action::make('exportFull')
                    ->label('Full export (with purchase prices)')
                    ->icon(Heroicon::OutlinedLockClosed)
                    ->action(fn () => $this->download(full: true)),
                Action::make('template')
                    ->label('Download blank import sheet')
                    ->icon(Heroicon::OutlinedDocumentArrowDown)
                    ->schema([
                        Select::make('category_id')->label('Category')->options(Category::orderBy('name')->pluck('name', 'id'))->required(),
                    ])
                    ->action(function (array $data) {
                        $category = Category::with('fields')->findOrFail($data['category_id']);

                        return response()->download(ProductSpreadsheet::template($category), "import-{$category->name}.xlsx")->deleteFileAfterSend();
                    }),
                Action::make('import')
                    ->label('Import from Excel')
                    ->icon(Heroicon::OutlinedArrowUpTray)
                    ->modalDescription('Use a "Full export" (edit prices on any sheet, including All products) or a blank import sheet (new products). Only changed cells are applied; empty cells never overwrite values. Rows without an ID on a category sheet are added as new products.')
                    ->schema([
                        FileUpload::make('file')
                            ->label('Excel file (.xlsx)')
                            ->disk('local')
                            ->directory('imports')
                            ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                            ->required(),
                    ])
                    ->action(function (array $data) {
                        $path = Storage::disk('local')->path($data['file']);
                        try {
                            $result = ProductSpreadsheet::import($path);
                        } finally {
                            Storage::disk('local')->delete($data['file']);
                        }

                        $body = "{$result['created']} added, {$result['updated']} updated, {$result['unchanged']} unchanged.";
                        if ($result['new_options']) {
                            $body .= " {$result['new_options']} new dropdown choices were added to categories.";
                        }
                        if ($result['errors']) {
                            $body .= "\n\nSkipped rows:\n".implode("\n", array_slice($result['errors'], 0, 15));
                            if (count($result['errors']) > 15) {
                                $body .= "\n…and ".(count($result['errors']) - 15).' more';
                            }
                        }

                        Notification::make()
                            ->title($result['errors'] ? 'Import finished with problems' : 'Import finished')
                            ->body(nl2br(e($body)))
                            ->status($result['errors'] ? 'warning' : 'success')
                            ->persistent()
                            ->send();
                    }),
            ])
                ->label('Excel')
                ->icon(Heroicon::OutlinedTableCells)
                ->button()
                ->color('gray')
                ->visible(fn () => Access::owner()),

            CreateAction::make(),
        ];
    }

    private function download(bool $full)
    {
        abort_if($full && ! Access::owner(), 403);

        $products = $this->getFilteredSortedTableQuery()->with(['category.fields', 'brand'])->get();
        $name = ($full ? 'full-product-list-' : 'price-list-').now()->format('Y-m-d').'.xlsx';

        return response()->download(ProductSpreadsheet::export($products, $full), $name)->deleteFileAfterSend();
    }
}
