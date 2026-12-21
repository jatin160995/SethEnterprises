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
 * Excel export/import. One sheet per category, because each category has its own parameter columns.
 *
 * - "sale" export: no ID, no purchase price, no stock. Safe to share with the team.
 * - "full" export: everything, with an ID column, so the owner can edit in Excel and import it back.
 */
class ProductSpreadsheet
{
    /** Column header => product attribute, in sheet order (parameters are inserted after "Model No"). */
    private const FULL_BEFORE = ['ID' => 'id', 'Category' => 'category', 'Brand' => 'brand', 'Model No' => 'model_no'];

    private const FULL_AFTER = [
        'Name' => 'name', 'Description' => 'description', 'HSN' => 'hsn_code', 'GST %' => 'gst_rate', 'Unit' => 'unit',
        'Purchase Price' => 'purchase_price', 'Sale Price' => 'sale_price', 'MRP' => 'mrp',
        'Stock' => 'stock_qty', 'Min Stock' => 'min_stock', 'Rack' => 'rack_location', 'Active' => 'is_active',
    ];

    private const SALE_ONLY = ['Category', 'Brand', 'Model No', 'Name', 'Description', 'HSN', 'GST %', 'Unit', 'Sale Price', 'MRP'];

    /** @param  iterable<Product>  $products */
    public static function export(iterable $products, bool $full): string
    {
        $products = EloquentCollection::make($products)->loadMissing(['category.fields', 'brand'])
            ->sortBy(fn (Product $p) => [$p->category->name, $p->name]);

        $path = tempnam(sys_get_temp_dir(), 'price-list').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $header = (new Style)->setFontBold()->setBackgroundColor('FDE68A');

        $first = true;
        foreach ($products->groupBy('category_id') as $group) {
            $category = $group->first()->category;
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $first = false;
            $sheet->setName(self::sheetName($category->name, $writer));

            $columns = self::columns($category, $full);
            $writer->addRow(Row::fromValues(array_keys($columns), $header));
            foreach ($group as $product) {
                $writer->addRow(Row::fromValues(array_map(fn ($get) => $get($product), array_values($columns))));
            }
            $sheet->setColumnWidth(45, array_search('Name', array_keys($columns), true) + 1);
        }

        if ($first) {
            $writer->addRow(Row::fromValues(['No products match the current search and filters.']));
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
            'purchase_price', 'sale_price', 'mrp', 'gst_rate', 'stock_qty', 'min_stock' => $product->{$attr} === null ? null : (float) $product->{$attr},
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
     * Imports every sheet. Rows with an ID update that product, rows without one are created.
     * Empty cells never overwrite existing values, and missing columns are left alone,
     * so a sale-price-only sheet cannot wipe purchase prices.
     *
     * @return array{created: int, updated: int, new_options: int, errors: list<string>}
     */
    public static function import(string $path): array
    {
        $result = ['created' => 0, 'updated' => 0, 'new_options' => 0, 'errors' => []];
        $categories = Category::with('fields')->get()->keyBy(fn ($c) => mb_strtolower($c->name));

        $reader = new Reader;
        $reader->open($path);

        DB::transaction(function () use ($reader, $categories, &$result) {
            foreach ($reader->getSheetIterator() as $sheet) {
                $headers = null;
                foreach ($sheet->getRowIterator() as $number => $row) {
                    $cells = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row->toArray());
                    if ($headers === null) {
                        $headers = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $cells);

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
                        self::importRow($data, $categories, $result);
                    } catch (\Throwable $e) {
                        $result['errors'][] = "Sheet \"{$sheet->getName()}\" row {$number}: {$e->getMessage()}";
                    }
                }
            }
        });

        $reader->close();

        return $result;
    }

    private static function importRow(array $data, Collection $categories, array &$result): void
    {
        $filled = fn (string $key) => array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '';

        $product = null;
        if ($filled('id')) {
            $product = Product::find((int) $data['id']) ?? throw new \RuntimeException("no product with ID {$data['id']}");
        }

        $category = $filled('category') ? $categories->get(mb_strtolower($data['category'])) : $product?->category;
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

        if ($filled('brand')) {
            $product->brand()->associate(Brand::firstOrCreate(['name' => trim($data['brand'])]));
        }

        $map = [
            'model no' => 'model_no', 'description' => 'description', 'hsn' => 'hsn_code', 'gst %' => 'gst_rate',
            'unit' => 'unit', 'purchase price' => 'purchase_price', 'sale price' => 'sale_price', 'mrp' => 'mrp',
            'stock' => 'stock_qty', 'min stock' => 'min_stock', 'rack' => 'rack_location',
        ];
        foreach ($map as $header => $attr) {
            if ($filled($header)) {
                $value = $data[$header];
                if (in_array($attr, ['purchase_price', 'sale_price', 'mrp', 'gst_rate', 'stock_qty', 'min_stock'], true)) {
                    $value = str_replace([',', '₹', ' '], '', (string) $value);
                    if (! is_numeric($value)) {
                        throw new \RuntimeException("\"{$data[$header]}\" in column {$header} is not a number");
                    }
                }
                $product->{$attr} = $value;
            }
        }
        if ($filled('active')) {
            $product->is_active = in_array(mb_strtolower((string) $data['active']), ['yes', 'y', '1', 'true', 'active'], true);
        }
        if ($filled('name') && ! $product->auto_name) {
            $product->name = $data['name'];
        }

        $specs = $product->specs ?? [];
        foreach ($category->fields as $field) {
            $header = $filled(mb_strtolower($field->label)) ? mb_strtolower($field->label) : mb_strtolower($field->key);
            if ($filled($header)) {
                $specs[$field->key] = self::matchOption($field, (string) $data[$header], $result);
            }
        }
        $product->specs = $specs;

        $product->priceChangeNote = 'Excel import';
        $result[$product->exists ? 'updated' : 'created']++;
        $product->save();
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
