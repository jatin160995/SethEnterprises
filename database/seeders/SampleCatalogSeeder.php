<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Seeder;

/**
 * Sample categories and products based on the first discussion notes.
 * With SEED_SAMPLE_CATALOG=categories only the categories (with their parameters) and brands are created.
 * Prices are made up, and HSN codes are left empty on purpose: fill in the real ones.
 */
class SampleCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $brands = collect(['Thermotech', 'Multispan', 'Selec', 'Generic'])
            ->mapWithKeys(fn ($name) => [$name => Brand::firstOrCreate(['name' => $name])]);

        $thermocouple = $this->category('Thermocouple', 'pcs', [
            ['Construction', 'construction', ['Head type', 'Wired']],
            ['Sensor type', 'tc_type', ['K-Type', 'J-Type', 'R-Type', 'RTD (PT100)']],
            ['Length', 'length', ['6"', '9"', '12"', '18"', '24"', '36"']],
            ['Sheath material', 'sheath', ['SS304', 'SS310', 'SS316', 'SS446', 'Inconel']],
            ['Diameter', 'diameter', ['6 mm', '8 mm', '10 mm', '12 mm', '22 mm']],
            ['Cable length', 'cable_length', ['1 mtr', '2 mtr', '3 mtr', '5 mtr']],
        ]);

        $controller = $this->category('Temperature Controller', 'pcs', [
            ['Size', 'size', ['48x48', '72x72', '96x96']],
            ['Input', 'input', ['J/K', 'PT100', 'Universal']],
            ['Output', 'output', ['Relay', 'SSR', '4-20 mA']],
            ['Supply', 'supply', ['230V AC', '24V DC'], false],
        ]);

        $wire = $this->category('Compensating Wire', 'mtr', [
            ['Sensor type', 'tc_type', ['K-Type', 'J-Type']],
            ['Insulation', 'insulation', ['PVC', 'Fiberglass', 'Teflon']],
            ['Conductor', 'conductor', ['14/36', '7/36', '1/0.7']],
        ]);

        $meter = $this->category('Panel Meter', 'pcs', [
            ['Meter type', 'meter_type', ['Voltmeter', 'Ammeter', 'Multifunction']],
            ['Size', 'size', ['48x96', '96x96']],
            ['Supply', 'supply', ['230V AC', '24V DC'], false],
        ]);

        // SEED_SAMPLE_CATALOG=categories: set up categories and brands only, no made-up products.
        if (env('SEED_SAMPLE_CATALOG') === 'categories') {
            return;
        }

        $tc = fn (array $specs, ?string $model, float $buy, float $sell, int $stock) => $this->product(
            $thermocouple, $brands['Thermotech'], $model, $specs, $buy, $sell, $stock
        );
        $tc(['construction' => 'Head type', 'tc_type' => 'K-Type', 'length' => '36"', 'sheath' => 'SS310', 'diameter' => '22 mm'], null, 1450, 1950, 6);
        $tc(['construction' => 'Head type', 'tc_type' => 'K-Type', 'length' => '24"', 'sheath' => 'SS310', 'diameter' => '22 mm'], null, 1250, 1700, 4);
        $tc(['construction' => 'Head type', 'tc_type' => 'J-Type', 'length' => '12"', 'sheath' => 'SS304', 'diameter' => '12 mm'], null, 650, 900, 10);
        $tc(['construction' => 'Head type', 'tc_type' => 'R-Type', 'length' => '18"', 'sheath' => 'Inconel', 'diameter' => '22 mm'], null, 5200, 6800, 1);
        $tc(['construction' => 'Wired', 'tc_type' => 'J-Type', 'cable_length' => '2 mtr', 'diameter' => '6 mm'], 'M-6', 180, 260, 25);
        $tc(['construction' => 'Wired', 'tc_type' => 'J-Type', 'cable_length' => '3 mtr', 'diameter' => '6 mm'], 'M-6', 210, 300, 18);
        $tc(['construction' => 'Wired', 'tc_type' => 'K-Type', 'cable_length' => '2 mtr', 'diameter' => '6 mm'], 'M-6', 190, 275, 2);
        $tc(['construction' => 'Wired', 'tc_type' => 'RTD (PT100)', 'cable_length' => '2 mtr', 'diameter' => '6 mm'], 'M-6', 320, 450, 8);

        $this->product($controller, $brands['Multispan'], 'TC-19', ['size' => '48x48', 'input' => 'J/K', 'output' => 'Relay', 'supply' => '230V AC'], 780, 1050, 12);
        $this->product($controller, $brands['Multispan'], 'TC-19', ['size' => '96x96', 'input' => 'Universal', 'output' => 'SSR', 'supply' => '230V AC'], 1450, 1950, 3);
        $this->product($controller, $brands['Selec'], 'TC544A', ['size' => '48x48', 'input' => 'Universal', 'output' => 'Relay', 'supply' => '230V AC'], 1150, 1550, 5);

        $this->product($wire, $brands['Generic'], null, ['tc_type' => 'K-Type', 'insulation' => 'Fiberglass', 'conductor' => '14/36'], 28, 40, 300);
        $this->product($wire, $brands['Generic'], null, ['tc_type' => 'J-Type', 'insulation' => 'PVC', 'conductor' => '14/36'], 18, 26, 450);

        $this->product($meter, $brands['Selec'], 'MV15', ['meter_type' => 'Voltmeter', 'size' => '48x96', 'supply' => '230V AC'], 520, 720, 7);
        $this->product($meter, $brands['Multispan'], 'MFM-13', ['meter_type' => 'Multifunction', 'size' => '96x96', 'supply' => '230V AC'], 2100, 2800, 0);
    }

    private function category(string $name, string $unit, array $fields): Category
    {
        $category = Category::firstOrCreate(['name' => $name], ['default_unit' => $unit, 'default_gst_rate' => 18]);

        foreach ($fields as $i => [$label, $key, $options]) {
            $category->fields()->updateOrCreate(['key' => $key], [
                'label' => $label,
                'type' => 'select',
                'options' => $options,
                'show_in_name' => $fields[$i][3] ?? true,
                'is_filterable' => true,
                'sort_order' => $i + 1,
            ]);
        }

        return $category->load('fields');
    }

    private function product(Category $category, Brand $brand, ?string $model, array $specs, float $buy, float $sell, int $stock): Product
    {
        $product = new Product([
            'model_no' => $model,
            'specs' => $specs,
            'purchase_price' => $buy,
            'sale_price' => $sell,
            'stock_qty' => $stock,
            'min_stock' => 2,
            'unit' => $category->default_unit,
            'gst_rate' => $category->default_gst_rate,
            'auto_name' => true,
        ]);
        $product->category()->associate($category);
        $product->brand()->associate($brand);
        $product->save();

        return $product;
    }
}
