<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One titular (CUIT) can have several current accounts, e.g. one per estancia,
     * so the CUIT stops being unique. It keeps a plain index for the search.
     */
    public function up(): void
    {
        Schema::table('producers', function (Blueprint $table) {
            $table->dropUnique(['cuit']);
            $table->index('cuit');
        });
    }

    /**
     * Reverse the migrations.
     *
     * Fails if there are already accounts sharing a CUIT.
     */
    public function down(): void
    {
        Schema::table('producers', function (Blueprint $table) {
            $table->dropIndex(['cuit']);
            $table->unique('cuit');
        });
    }
};
