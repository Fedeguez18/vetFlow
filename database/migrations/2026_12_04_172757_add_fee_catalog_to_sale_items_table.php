<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A honorarios line can come from the catalog: it keeps the fee and the catalog price it was based on,
     * so unpaid remitos follow later catalog price changes, and the date the work was done.
     */
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('fee_id')->nullable()->after('description')->constrained()->nullOnDelete();
            $table->decimal('catalog_price', 12, 2)->nullable()->after('fee_id');
            $table->date('performed_on')->nullable()->after('catalog_price');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fee_id');
            $table->dropColumn(['catalog_price', 'performed_on']);
        });
    }
};
