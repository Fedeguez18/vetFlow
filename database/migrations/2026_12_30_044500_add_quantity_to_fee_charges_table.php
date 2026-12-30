<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How many times the work was done (120 heads): "price" is the price of each one.
     */
    public function up(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->default(1)->after('description');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });
    }
};
