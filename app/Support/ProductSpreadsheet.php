<?php

namespace App\Support;

use App\Models\Brand;
use App\Models\Category;
use App\Models\CategoryField;
use App\Models\Product;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Excel export/import.
 *
 * Exports start with an "All products" sheet (every product, parameters in one text column),
 * followed by one sheet per category with each parameter in its own column.
 *
 * - "sale" export: no ID, no purchase price, no stock. Safe to share with the team.
 * - "full" export: everything, with an ID column, so the owner can edit in Excel and import it back.
 */
class ProductSpreadsheet
{
    /** Column header => product attribute, in sheet order (parameters are inserted after "Model No"). */
    private const FULL_BEFORE = ['ID' => 'id', 'Category' => 'category', 'Brand' => 'brand', 'Model No' => 'model_no'];

    /** Starts with the sale and wholesale prices, so they sit right next to the parameters. */
    private const FULL_AFTER = [
        'Sale Price' => 'sale_price', 'Wholesale Price' => 'wholesale_price', 'Purchase Price' => 'purchase_price',
        'Name' => 'name', 'Description' => 'description', 'HSN' => 'hsn_code', 'GST %' => 'gst_rate', 'Unit' => 'unit', 'MRP' => 'mrp',
        'Stock' => 'stock_qty', 'Min Stock' => 'min_stock', 'Rack' => 'rack_location', 'Active' => 'is_active',
    ];

    private const SALE_ONLY = ['Category', 'Brand', 'Model No', 'Name', 'Description', 'HSN', 'GST %', 'Unit', 'Sale Price', 'Wholesale Price', 'MRP'];

    public const ALL_SHEET = 'All products';

    /** @param  iterable<Product>  $products */
    public static function export(iterable $products, bool $full): string
    {
        $products = EloquentCollection::make($products)->loadMissing(['category.fields', 'brand'])
            ->sortBy(fn (Product $p) => [$p->category->name, $p->name]);

        $path = tempnam(sys_get_temp_dir(), 'price-list').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $header = (new Style)->setFontBold()->setBackgroundColor('FDE68A');

        // Sheet 1: every product, so nothing is missed by someone who never looks at the other tabs.
        $writer->getCurrentSheet()->setName(self::ALL_SHEET);
        $columns = self::summaryColumns($full);
        $writer->addRow(Row::fromValues(array_keys($columns), $header));
        foreach ($products as $product) {
            $writer->addRow(Row::fromValues(array_map(fn ($get) => $get($product), array_values($columns))));
        }
        if ($products->isEmpty()) {
            $writer->addRow(Row::fromValues(['No products match the current search and filters.']));
        }
        self::widenNameColumns($writer, array_keys($columns));

        // Then one sheet per category, with a column for each of its parameters.
        foreach ($products->groupBy('category_id') as $group) {
            $category = $group->first()->category;
            $writer->addNewSheetAndMakeItCurrent()->setName(self::sheetName($category->name, $writer));

            $columns = self::columns($category, $full);
            $writer->addRow(Row::fromValues(array_keys($columns), $header));
            foreach ($group as $product) {
                $writer->addRow(Row::fromValues(array_map(fn ($get) => $get($product), array_values($columns))));
            }
            self::widenNameColumns($writer, array_keys($columns));
        }

        $writer->close();

        return $path;
    }

    /** An empty sheet with the right headers for one category, for adding new products. */
    public static function template(Category $category): string
    {
        $path = tempnam(sys_get_temp_dir(), 'template').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName(self::sheetName($category->name, $writer));
        $columns = array_keys(self::columns($category, true));
        $writer->addRow(Row::fromValues($columns, (new Style)->setFontBold()->setBackgroundColor('FDE68A')));
        // One example row, so it is clear what goes where.
        $example = array_fill_keys($columns, '');
        $example['Category'] = $category->name;
        foreach ($category->fields as $field) {
            $example[$field->label] = $field->type === 'select' ? ($field->options[0] ?? '') : '';
        }
        $example['Unit'] = $category->default_unit;
        $example['HSN'] = $category->default_hsn;
        $example['GST %'] = $category->default_gst_rate;
        $writer->addRow(Row::fromValues(array_values($example)));
        $writer->close();

        return $path;
    }

    /** Columns of the "All products" sheet: parameters joined into one "Parameters" column. */
    private static function summaryColumns(bool $full): array
    {
        $labels = ['ID', 'Category', 'Brand', 'Model No', 'Name', 'Parameters', 'Sale Price', 'Wholesale Price', 'Purchase Price',
            'Description', 'HSN', 'GST %', 'Unit', 'MRP', 'Stock', 'Min Stock', 'Rack', 'Active'];
        if (! $full) {
            $labels = array_values(array_intersect($labels, [...self::SALE_ONLY, 'Parameters']));
        }

        $attrs = self::FULL_BEFORE + self::FULL_AFTER;
        $columns = [];
        foreach ($labels as $label) {
            $columns[$label] = $label === 'Parameters'
                ? fn (Product $p) => implode(' · ', $p->specValues())
                : fn (Product $p) => self::value($p, $attrs[$label]);
        }

        return $columns;
    }

    private static function widenNameColumns(Writer $writer, array $headers): void
    {
        foreach (['Name' => 45, 'Parameters' => 35, 'Category' => 20] as $label => $width) {
            $index = array_search($label, $headers, true);
            if ($index !== false) {
                $writer->getCurrentSheet()->setColumnWidth($width, $index + 1);
            }
        }
    }

    /** @return array<string, callable(Product): mixed> */
    private static function columns(Category $category, bool $full): array
    {
        $columns = [];
        foreach (self::FULL_BEFORE as $label => $attr) {
            $columns[$label] = fn (Product $p) => self::value($p, $attr);
        }
        foreach ($category->fields as $field) {
            $columns[$field->label] = fn (Product $p) => $p->specs[$field->key] ?? null;
        }
        foreach (self::FULL_AFTER as $label => $attr) {
            $columns[$label] = fn (Product $p) => self::value($p, $attr);
        }

        if (! $full) {
            $keep = [...self::SALE_ONLY, ...$category->fields->pluck('label')];
            $columns = array_intersect_key($columns, array_flip($keep));
        }

        return $columns;
    }

    private static function value(Product $product, string $attr): mixed
    {
        return match ($attr) {
            'category' => $product->category?->name,
            'brand' => $product->brand?->name,
            'is_active' => $product->is_active ? 'Yes' : 'No',
            'purchase_price', 'sale_price', 'wholesale_price', 'mrp', 'gst_rate', 'stock_qty', 'min_stock' => $product->{$attr} === null ? null : (float) $product->{$attr},
            default => $product->{$attr},
        };
    }

    private static function sheetName(string $name, Writer $writer): string
    {
        $name = mb_substr(trim(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name)), 0, 28) ?: 'Sheet';
        $taken = collect($writer->getSheets())->map->getName()->all();
        $candidate = $name;
        for ($i = 2; in_array($candidate, $taken, true); $i++) {
            $candidate = "{$name} {$i}";
        }

        return $candidate;
    }

    /**
     * Imports every sheet of a "Full export" or a blank import sheet.
     *
     * - Rows with an ID update that product; rows without an ID are added as new products.
     * - Only cells that differ from the product as it was before the import are applied, so the same
     *   product appearing on "All products" and on its category sheet is safe: an edit on either wins.
     * - Empty cells never overwrite values, and missing columns are left alone.
     * - Sheets without an ID column (a sale price list) are skipped, so they cannot create duplicates.
     *
     * @return array{created: int, updated: int, unchanged: int, new_options: int, errors: list<string>}
     */
    public static function import(string $path): array
    {
        $result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'new_options' => 0, 'errors' => []];
        $categories = Category::with('fields')->get()->keyBy(fn ($c) => mb_strtolower($c->name));

        // Every product as it is now, in the same form the export writes it.
        $before = Product::with(['category.fields', 'brand'])->get()->mapWithKeys(fn (Product $p) => [
            $p->id => self::snapshot($p),
        ])->all();
        $updatedIds = [];
        $seenIds = [];

        $reader = new Reader;
        $reader->open($path);

        DB::transaction(function () use ($reader, $categories, $before, &$updatedIds, &$seenIds, &$result) {
            foreach ($reader->getSheetIterator() as $sheet) {
                $headers = null;
                $isAllSheet = mb_strtolower($sheet->getName()) === mb_strtolower(self::ALL_SHEET);

                foreach ($sheet->getRowIterator() as $number => $row) {
                    $cells = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row->toArray());
                    if ($headers === null) {
                        $headers = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $cells);
                        if (! in_array('id', $headers, true)) {
                            $result['errors'][] = "Sheet \"{$sheet->getName()}\" skipped: it has no ID column (a sale price list?). Use \"Full export\" to edit, or the blank import sheet to add products.";

                            continue 2;
                        }

                        continue;
                    }
                    if (collect($cells)->filter(fn ($v) => $v !== null && $v !== '')->isEmpty()) {
                        continue;
                    }

                    $data = [];
                    foreach ($headers as $i => $header) {
                        $data[$header] = $cells[$i] ?? null;
                    }

                    try {
                        if ($isAllSheet && blank($data['id'] ?? null)) {
                            throw new \RuntimeException('add new products on a category sheet (this sheet has no parameter columns)');
                        }
                        $outcome = self::importRow($data, $categories, $before, $result);
                        if (filled($data['id'] ?? null)) {
                            $seenIds[(int) $data['id']] = true;
                        }
                        if ($outcome === 'updated') {
                            $updatedIds[(int) $data['id']] = true;
                        } elseif ($outcome === 'created') {
                            $result['created']++;
                        }
                    } catch (\Throwable $e) {
                        $result['errors'][] = "Sheet \"{$sheet->getName()}\" row {$number}: {$e->getMessage()}";
                    }
                }
            }
        });

        $reader->close();

        $result['updated'] = count($updatedIds);
        $result['unchanged'] = count(array_diff_key($seenIds, $updatedIds));

        return $result;
    }

    /** @return array<string, mixed> attribute => value as exported, plus "specs" => [key => value] */
    private static function snapshot(Product $product): array
    {
        $values = [];
        foreach (self::FULL_BEFORE + self::FULL_AFTER as $attr) {
            $values[$attr] = self::value($product, $attr);
        }
        $values['specs'] = $product->specs ?? [];

        return $values;
    }

    /** True when a cell holds the same value the product had before the import. */
    private static function same(mixed $cell, mixed $old): bool
    {
        if ($old === null || $old === '') {
            return false;
        }
        $clean = fn ($v) => str_replace([',', '₹', ' '], '', (string) $v);
        if (is_numeric($clean($cell)) && is_numeric($clean($old))) {
            return abs((float) $clean($cell) - (float) $clean($old)) < 0.005;
        }

        return str_replace(' ', '', SearchText::normalise((string) $cell)) === str_replace(' ', '', SearchText::normalise((string) $old));
    }

    /** @return 'created'|'updated'|'unchanged' */
    private static function importRow(array $data, Collection $categories, array $before, array &$result): string
    {
        $filled = fn (string $key) => array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '';

        $product = null;
        $old = [];
        if ($filled('id')) {
            $product = Product::find((int) $data['id']) ?? throw new \RuntimeException("no product with ID {$data['id']}");
            $old = $before[$product->id] ?? [];
        }
        // A cell counts only when it is filled and differs from the value before the import.
        $changed = fn (string $header, string $attr) => $filled($header) && ! self::same($data[$header], $old[$attr] ?? null);

        $category = $changed('category', 'category') ? $categories->get(mb_strtolower($data['category'])) : $product?->category;
        if (! $category) {
            throw new \RuntimeException($filled('category') ? "unknown category \"{$data['category']}\"" : 'Category is empty');
        }

        $product ??= new Product([
            'auto_name' => true,
            'unit' => $category->default_unit,
            'hsn_code' => $category->default_hsn,
            'gst_rate' => $category->default_gst_rate,
        ]);
        $product->category()->associate($category);

        if ($changed('brand', 'brand')) {
            $product->brand()->associate(Brand::firstOrCreate(['name' => trim($data['brand'])]));
        }

        $map = [
            'model no' => 'model_no', 'description' => 'description', 'hsn' => 'hsn_code', 'gst %' => 'gst_rate',
            'unit' => 'unit', 'purchase price' => 'purchase_price', 'sale price' => 'sale_price', 'wholesale price' => 'wholesale_price', 'mrp' => 'mrp',
            'stock' => 'stock_qty', 'min stock' => 'min_stock', 'rack' => 'rack_location',
        ];
        foreach ($map as $header => $attr) {
            if ($changed($header, $attr)) {
                $value = $data[$header];
                if (in_array($attr, ['purchase_price', 'sale_price', 'wholesale_price', 'mrp', 'gst_rate', 'stock_qty', 'min_stock'], true)) {
                    $value = str_replace([',', '₹', ' '], '', (string) $value);
                    if (! is_numeric($value)) {
                        throw new \RuntimeException("\"{$data[$header]}\" in column {$header} is not a number");
                    }
                }
                $product->{$attr} = $value;
            }
        }
        if ($changed('active', 'is_active')) {
            $product->is_active = in_array(mb_strtolower((string) $data['active']), ['yes', 'y', '1', 'true', 'active'], true);
        }
        if ($changed('name', 'name') && ! $product->auto_name) {
            $product->name = $data['name'];
        }

        $specs = $product->specs ?? [];
        foreach ($category->fields as $field) {
            $header = $filled(mb_strtolower($field->label)) ? mb_strtolower($field->label) : mb_strtolower($field->key);
            if ($filled($header) && ! self::same($data[$header], $old['specs'][$field->key] ?? null)) {
                $specs[$field->key] = self::matchOption($field, (string) $data[$header], $result);
            }
        }
        $product->specs = $specs;

        if ($product->exists && ! $product->isDirty()) {
            return 'unchanged';
        }

        $outcome = $product->exists ? 'updated' : 'created';
        $product->priceChangeNote = 'Excel import';
        $product->save();

        return $outcome;
    }

    /** Maps "ss 310" onto the existing dropdown choice "SS310"; adds genuinely new choices to the dropdown. */
    private static function matchOption(CategoryField $field, string $value, array &$result): string
    {
        if ($field->type !== 'select') {
            return $value;
        }

        $squash = fn (string $v) => str_replace(' ', '', SearchText::normalise($v));
        foreach ($field->options ?? [] as $option) {
            if ($squash($option) === $squash($value)) {
                return $option;
            }
        }

        $field->options = [...($field->options ?? []), $value];
        $field->save();
        $result['new_options']++;

        return $value;
    }
}
