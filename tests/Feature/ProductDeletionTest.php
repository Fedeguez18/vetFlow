<?php

namespace Tests\Feature;

use App\Livewire\Erp\InventoryCatalog;
use App\Models\Lot;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProductDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->admin()->create());
    }

    public function test_a_product_never_sold_is_deleted_with_its_stock_history_after_confirming(): void
    {
        $product = Product::factory()->tracksExpiry()->create(['name' => 'Vacuna vieja']);
        app(StockService::class)->restock($product, 5, 'L1', today()->addYear()->toDateString());

        Livewire::test(InventoryCatalog::class)
            ->call('confirmDelete', $product->id)
            ->assertSee('Eliminar «Vacuna vieja»')
            ->assertSee('Esta acción no se puede deshacer.')
            ->assertSee('Confirmar')
            ->call('deleteProduct')
            ->assertSet('deletingProductId', null)
            ->assertDispatched('toast', message: 'Se eliminó Vacuna vieja.');

        $this->assertModelMissing($product);
        $this->assertSame(0, Lot::where('product_id', $product->id)->count());
        $this->assertSame(0, StockMovement::where('product_id', $product->id)->count());
    }

    public function test_a_sold_product_gets_a_baja_and_keeps_its_sales(): void
    {
        $product = Product::factory()->create(['name' => 'Ivermectina 1%']);
        $item = SaleItem::factory()->create(['product_id' => $product->id]);

        Livewire::test(InventoryCatalog::class)
            ->call('confirmDelete', $product->id)
            ->assertSee('Dar de baja «Ivermectina 1%»')
            ->assertSee('Este artículo figura en ventas')
            ->call('deleteProduct')
            ->assertDispatched('toast', message: 'Ivermectina 1% figura en ventas: se dio de baja para conservar el historial y ya no aparece en el POS.');

        $this->assertFalse($product->fresh()->is_active);
        $this->assertModelExists($item);
    }

    public function test_cancelling_leaves_the_product_alone(): void
    {
        $product = Product::factory()->create();

        Livewire::test(InventoryCatalog::class)
            ->call('confirmDelete', $product->id)
            ->call('cancelDelete')
            ->assertSet('deletingProductId', null)
            ->assertDontSee('Confirmar');

        $this->assertModelExists($product);
    }

    public function test_a_sold_product_that_already_has_a_baja_offers_no_delete(): void
    {
        $sold = Product::factory()->inactive()->create(['name' => 'Producto vendido']);
        SaleItem::factory()->create(['product_id' => $sold->id]);

        Livewire::test(InventoryCatalog::class)
            ->assertDontSeeHtml("confirmDelete({$sold->id})")
            ->call('confirmDelete', $sold->id)
            ->call('deleteProduct')
            ->assertDispatched('toast', type: 'error');

        $this->assertModelExists($sold);
    }

    public function test_deleting_a_loose_product_unlinks_its_bags(): void
    {
        $loose = Product::factory()->create(['sold_by_weight' => true, 'stock' => 0]);
        $bag = Product::factory()->create(['bulk_product_id' => $loose->id, 'bag_weight_grams' => 15000]);

        Livewire::test(InventoryCatalog::class)
            ->call('confirmDelete', $loose->id)
            ->assertSee('van a quedar sin suelto vinculado')
            ->call('deleteProduct');

        $this->assertModelMissing($loose);
        $this->assertNull($bag->fresh()->bulk_product_id);
    }
}
