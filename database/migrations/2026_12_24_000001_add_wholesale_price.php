<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Only adds empty columns: existing products and price history stay exactly as they are. */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('wholesale_price', 12, 2)->nullable()->after('sale_price');
        });

        Schema::table('price_histories', function (Blueprint $table) {
            $table->decimal('old_wholesale_price', 12, 2)->nullable()->after('new_sale_price');
            $table->decimal('new_wholesale_price', 12, 2)->nullable()->after('old_wholesale_price');
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('wholesale_price'));
        Schema::table('price_histories', fn (Blueprint $table) => $table->dropColumn(['old_wholesale_price', 'new_wholesale_price']));
    }
};
