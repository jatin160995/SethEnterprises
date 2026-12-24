<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Support\ProductSpreadsheet;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class SpreadsheetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /** @return array<string, list<list<mixed>>> sheet name => rows (first row = headers) */
    private function read(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();

        return $sheets;
    }

    private function write(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'test').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;
        foreach ($sheets as $name => $rows) {
            ($first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent())->setName($name);
            $first = false;
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
        }
        $writer->close();

        return $path;
    }

    private function set(array &$sheets, string $sheet, int $id, string $column, mixed $value): void
    {
        $col = array_search($column, $sheets[$sheet][0], true);
        $idCol = array_search('ID', $sheets[$sheet][0], true);
        foreach ($sheets[$sheet] as $i => $row) {
            if ($i > 0 && (int) $row[$idCol] === $id) {
                $sheets[$sheet][$i][$col] = $value;
            }
        }
    }

    public function test_first_sheet_lists_every_product(): void
    {
        $sheets = $this->read(ProductSpreadsheet::export(Product::all(), full: false));

        $this->assertSame('All products', array_key_first($sheets));
        $this->assertCount(Product::count() + 1, $sheets['All products']);
        $this->assertContains('Thermocouple', array_keys($sheets));
        $this->assertNotContains('Purchase Price', $sheets['All products'][0]);
        $this->assertNotContains('ID', $sheets['All products'][0]);
        $this->assertContains('Parameters', $sheets['All products'][0]);
    }

    public function test_sale_and_wholesale_prices_come_right_after_the_parameters(): void
    {
        $fields = Category::where('name', 'Thermocouple')->first()->fields->pluck('label')->all();

        foreach ([false, true] as $full) {
            $sheets = $this->read(ProductSpreadsheet::export(Product::all(), full: $full));

            $all = $sheets['All products'][0];
            $this->assertSame(['Sale Price', 'Wholesale Price'], array_slice($all, array_search('Parameters', $all, true) + 1, 2));

            $headers = $sheets['Thermocouple'][0];
            $start = array_search($fields[0], $headers, true);
            $this->assertSame([...$fields, 'Sale Price', 'Wholesale Price'], array_slice($headers, $start, count($fields) + 2));

            // The values moved together with their headers.
            $price = array_search('Sale Price', $headers, true);
            $name = array_search('Name', $headers, true);
            foreach (array_slice($sheets['Thermocouple'], 1) as $row) {
                $this->assertEquals(Product::where('name', $row[$name])->first()->sale_price, $row[$price]);
            }

            $this->assertSame($full, in_array('Purchase Price', $headers, true));
        }
    }

    public function test_price_edits_on_either_sheet_are_applied(): void
    {
        $a = Product::where('name', 'like', '%36"%')->first();
        $b = Product::where('name', 'like', '%24"%')->first();
        $sheets = $this->read(ProductSpreadsheet::export(Product::all(), full: true));

        $this->set($sheets, 'All products', $a->id, 'Sale Price', 2500);   // edited on the summary sheet
        $this->set($sheets, 'Thermocouple', $b->id, 'Sale Price', 1800);   // edited on the category sheet
        $this->set($sheets, 'Thermocouple', $b->id, 'Sheath material', 'ss 316');

        $result = ProductSpreadsheet::import($this->write($sheets));

        $this->assertSame([], $result['errors']);
        $this->assertSame(2, $result['updated']);
        $this->assertSame(Product::count() - 2, $result['unchanged']);
        $this->assertEquals(2500, $a->fresh()->sale_price);
        $this->assertEquals(1800, $b->fresh()->sale_price);
        $this->assertSame('SS316', $b->fresh()->specs['sheath']);
        $this->assertEquals(1450, $a->fresh()->purchase_price);
    }

    public function test_new_rows_are_added_from_category_sheets_only(): void
    {
        $sheets = $this->read(ProductSpreadsheet::export(Product::all(), full: true));
        $count = Product::count();

        $row = array_fill_keys($sheets['Thermocouple'][0], null);
        $row = array_merge($row, ['Category' => 'Thermocouple', 'Brand' => 'Thermotech', 'Sensor type' => 'k type', 'Sale Price' => '1,200']);
        $sheets['Thermocouple'][] = array_values($row);
        $summary = array_fill_keys($sheets['All products'][0], null);
        $sheets['All products'][] = array_values(array_merge($summary, ['Category' => 'Thermocouple', 'Name' => 'New']));

        $result = ProductSpreadsheet::import($this->write($sheets));

        $this->assertSame(1, $result['created']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('All products', $result['errors'][0]);
        $this->assertSame($count + 1, Product::count());
        $this->assertSame('K-Type', Product::latest('id')->first()->specs['tc_type']);
    }

    public function test_importing_a_sale_price_list_creates_nothing(): void
    {
        $count = Product::count();
        $result = ProductSpreadsheet::import(ProductSpreadsheet::export(Product::all(), full: false));

        $this->assertSame(0, $result['created'] + $result['updated']);
        $this->assertNotEmpty($result['errors']);
        $this->assertSame($count, Product::count());
    }

    public function test_wholesale_price_is_exported_and_imported(): void
    {
        [$a, $b] = Product::orderBy('id')->take(2)->get();
        $a->update(['wholesale_price' => 900]);

        $sheets = $this->read(ProductSpreadsheet::export(Product::all(), full: true));
        $this->set($sheets, 'All products', $b->id, 'Wholesale Price', '1,150');
        $result = ProductSpreadsheet::import($this->write($sheets));

        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['updated']);
        $this->assertEquals(900, $a->fresh()->wholesale_price);
        $this->assertEquals(1150, $b->fresh()->wholesale_price);
        $this->assertEquals($b->sale_price, $b->fresh()->sale_price);
    }

    public function test_older_exports_without_a_wholesale_column_keep_wholesale_prices(): void
    {
        $product = Product::first();
        $product->update(['wholesale_price' => 900]);

        $sheets = $this->read(ProductSpreadsheet::export(Product::all(), full: true));
        foreach ($sheets as $name => $rows) {
            $col = array_search('Wholesale Price', $rows[0], true);
            foreach ($rows as $i => $row) {
                array_splice($sheets[$name][$i], $col, 1);
            }
        }
        $this->set($sheets, 'All products', $product->id, 'Sale Price', 4321);
        $result = ProductSpreadsheet::import($this->write($sheets));

        $this->assertSame([], $result['errors']);
        $this->assertEquals(4321, $product->fresh()->sale_price);
        $this->assertEquals(900, $product->fresh()->wholesale_price);
    }
}
