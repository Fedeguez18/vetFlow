<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A credit note can be a return of goods from one remito: it keeps the remito, the lines and quantities
     * given back (and how many of them went back to stock), and each remito line keeps how much was returned.
     */
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->foreignId('sale_id')->nullable()->after('producer_id')->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->after('reason')->constrained()->nullOnDelete();
        });

        Schema::create('credit_note_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credit_note_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('restocked_quantity')->default(0);
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->index('sale_item_id');
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->unsignedInteger('returned_quantity')->default(0)->after('quantity');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn('returned_quantity');
        });

        Schema::dropIfExists('credit_note_items');

        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sale_id');
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
