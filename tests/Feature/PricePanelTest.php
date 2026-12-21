<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PricePanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function owner(): User
    {
        return User::where('role', 'owner')->first();
    }

    private function staff(): User
    {
        return User::where('role', 'staff')->first();
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/products')->assertRedirect('/login');
    }

    public function test_search_matches_spelling_variants(): void
    {
        $names = fn (string $q) => Product::search($q)->pluck('name')->all();

        $this->assertSame(['Thermocouple Head type K-Type 36" SS310 22 mm - Thermotech'], $names('k 36 ss310'));
        $this->assertSame($names('ss 310 k-type 36'), $names('SS310 ktype 36'));
        $this->assertSame(['Thermocouple M-6 Wired K-Type 6 mm 2 mtr - Thermotech'], $names('ktype m6'));
        $this->assertCount(0, $names('ktype m6 inconel'));
    }

    public function test_staff_see_sale_prices_but_never_purchase_prices(): void
    {
        $this->actingAs($this->staff())
            ->get('/products')
            ->assertOk()
            ->assertSee('1,950.00')    // sale price of the 36" K-type
            ->assertDontSee('1,450.00') // its purchase price
            ->assertDontSeeText('Purchase'); // no column header (the hidden column's settings still name it)
    }

    public function test_owner_sees_purchase_prices(): void
    {
        $this->actingAs($this->owner())->get('/products')->assertOk()->assertSee('1,450.00');
    }

    public function test_staff_cannot_open_setup_or_edit_screens(): void
    {
        $staff = $this->actingAs($this->staff());
        foreach (['/categories', '/brands', '/users', '/products/create', '/products/1/edit'] as $url) {
            $staff->get($url)->assertForbidden();
        }
    }

    public function test_price_changes_are_logged(): void
    {
        $product = Product::first();
        $product->update(['sale_price' => 9999]);

        $this->assertEquals(9999, $product->priceHistories()->first()->new_sale_price);
        $this->assertArrayNotHasKey('purchase_price', $product->toArray());
    }
}
