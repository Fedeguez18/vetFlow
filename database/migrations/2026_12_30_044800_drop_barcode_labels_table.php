<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The label sheet module was removed: its pending list goes with it.
     */
    public function up(): void
    {
        Schema::dropIfExists('barcode_labels');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('barcode_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('copies')->default(1);
            $table->timestamps();
        });
    }
};
