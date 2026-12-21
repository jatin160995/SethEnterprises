<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // owner: sees and edits everything; staff: sale prices only, read-only.
            $table->string('role')->default('staff')->after('email');
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            // e.g. "{category} {construction} {tc_type} {length} {sheath} {diameter} - {brand}"
            $table->string('name_template')->nullable();
            $table->string('default_hsn')->nullable();
            $table->decimal('default_gst_rate', 5, 2)->nullable();
            $table->string('default_unit')->default('pcs');
            $table->timestamps();
        });

        // The parameters a category needs (Thermocouple has many, Meter has few).
        Schema::create('category_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->string('label');
            $table->string('key');
            $table->string('type')->default('select'); // select | text | number
            $table->json('options')->nullable();       // dropdown choices for "select"
            $table->string('unit')->nullable();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_filterable')->default(true);
            $table->boolean('show_in_name')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['category_id', 'key']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('model_no')->nullable();
            $table->string('name');
            $table->boolean('auto_name')->default(true);
            $table->text('description')->nullable();
            $table->string('hsn_code')->nullable();
            $table->decimal('gst_rate', 5, 2)->nullable();
            $table->string('unit')->default('pcs');
            $table->decimal('purchase_price', 12, 2)->nullable();
            $table->decimal('sale_price', 12, 2)->nullable();
            $table->decimal('mrp', 12, 2)->nullable();
            $table->decimal('stock_qty', 12, 2)->default(0);
            $table->decimal('min_stock', 12, 2)->default(0);
            $table->string('rack_location')->nullable();
            $table->json('specs')->nullable();       // category-specific values
            $table->text('search_text')->nullable(); // normalised, built on save
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['category_id', 'brand_id']);
        });

        Schema::create('price_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('old_purchase_price', 12, 2)->nullable();
            $table->decimal('new_purchase_price', 12, 2)->nullable();
            $table->decimal('old_sale_price', 12, 2)->nullable();
            $table->decimal('new_sale_price', 12, 2)->nullable();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_histories');
        Schema::dropIfExists('products');
        Schema::dropIfExists('category_fields');
        Schema::dropIfExists('categories');
        Schema::dropIfExists('brands');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('role'));
    }
};
