<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Products sold loose by unit (tablets, pipettes): price per unit, sold out of closed boxes.
     * A closed box points to its loose product with bulk_product_id, like the bags do.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('sold_by_unit')->default(false)->after('sold_by_weight');
            $table->unsignedInteger('units_per_box')->nullable()->after('bag_weight_grams');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['sold_by_unit', 'units_per_box']);
        });
    }
};
