<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Unpaid remitos follow the price of the day: each time a product changes price, the pending part of
     * every unpaid remito that carries it is revalued and the difference is recorded here, line by line.
     * The sale keeps its original items; sales.total already includes these amounts.
     */
    public function up(): void
    {
        Schema::create('remito_price_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('producer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained()->cascadeOnDelete();
            $table->decimal('previous_price', 12, 2);
            $table->decimal('new_price', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['producer_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('remito_price_updates');
    }
};
