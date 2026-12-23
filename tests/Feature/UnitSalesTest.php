<?php

namespace Tests\Feature;

use App\Exceptions\StockException;
use App\Livewire\Erp\InventoryCatalog;
use App\Livewire\Pos\PosDesk;
use App\Livewire\ProductEditor;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class UnitSalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_selling_loose_units_opens_a_closed_box_and_charges_by_unit(): void
    {
        $loose = $this->looseTablets(price: 1500);
        $box = $this->boxOf($loose, boxes: 3, units: 20);

        $this->assertSame(60, $loose->sellableStock());

        $sale = $this->sell([$loose->id => 4]);

        $this->assertSame('6000.00', $sale->total);
        $this->assertFalse($sale->saleItems->sole()->sold_by_weight);
        $this->assertSame('4', $sale->saleItems->sole()->formattedQuantity());
        $this->assertSame(2, $box->fresh()->stock);
        $this->assertSame(16, $loose->fresh()->stock);
        $this->assertSame('Caja abierta: pasó a Comprimido suelto', $box->stockMovements()->sole()->reason);

        $this->sell([$loose->id => 16]);

        $this->assertSame(2, $box->fresh()->stock, 'The open box still covers it: no new box is opened.');
        $this->assertSame(0, $loose->fresh()->stock);
    }

    public function test_a_sale_bigger_than_the_open_box_opens_as_many_boxes_as_needed(): void
    {
        $loose = $this->looseTablets(stock: 5);
        $box = $this->boxOf($loose, boxes: 3, units: 20);

        $this->sell([$loose->id => 30]);

        $this->assertSame(1, $box->fresh()->stock);
        $this->assertSame(15, $loose->fresh()->stock);
    }

    public function test_the_last_units_of_an_open_box_are_never_written_off_when_another_is_opened(): void
    {
        $loose = $this->looseTablets(stock: 1);
        $this->boxOf($loose, boxes: 2, units: 100);

        $this->sell([$loose->id => 3]);

        $this->assertSame(98, $loose->fresh()->stock);
        $this->assertSame(0, $loose->stockMovements()->where('type', 'egreso')->count());
    }

    public function test_loose_units_beyond_the_boxes_cannot_be_sold(): void
    {
        $loose = $this->looseTablets(stock: 2);
        $this->boxOf($loose, boxes: 1, units: 20);

        $this->expectExceptionMessage('disponible 22, solicitado 23');

        $this->sell([$loose->id => 23]);
    }

    public function test_a_box_that_tracks_expiry_is_opened_from_the_lot_that_expires_first(): void
    {
        $loose = $this->looseTablets();
        $box = $this->boxOf($loose, boxes: 0, units: 10, attributes: ['tracks_expiry' => true]);
        app(StockService::class)->restock($box, 2, 'TARDE', now()->addYear()->toDateString());
        app(StockService::class)->restock($box, 2, 'PRONTO', now()->addMonths(3)->toDateString());
        app(StockService::class)->restock($box, 5, 'VENCIDO', now()->subDay()->toDateString());

        $this->assertSame(40, $loose->fresh()->sellableStock());

        $this->sell([$loose->id => 1]);

        $this->assertSame(['PRONTO' => 1, 'TARDE' => 2, 'VENCIDO' => 5], $box->lots()->orderBy('lot_number')->pluck('quantity', 'lot_number')->all());
    }

    public function test_the_last_box_cannot_be_sold_closed_and_opened_in_the_same_ticket(): void
    {
        $loose = $this->looseTablets();
        $box = $this->boxOf($loose, boxes: 1, units: 20);

        try {
            $this->sell([$loose->id => 1, $box->id => 1]);
            $this->fail('The ticket needed two boxes and there was one.');
        } catch (StockException $e) {
            $this->assertStringContainsString('parte se abrió para vender suelto', $e->getMessage());
        }

        $this->assertSame(1, $box->fresh()->stock);
        $this->assertSame(0, $loose->fresh()->stock);
        $this->assertSame(0, Sale::count());
    }

    public function test_the_pos_adds_loose_units_one_at_a_time(): void
    {
        $this->openCashRegister();
        $loose = $this->looseTablets(price: 1500);
        $box = $this->boxOf($loose, boxes: 1, units: 20);

        Livewire::test(PosDesk::class)
            ->call('addProduct', $loose->id)
            ->call('addProduct', $loose->id)
            ->assertSet("cart.{$loose->id}.quantity", 2)
            ->assertSet("cart.{$loose->id}.by_weight", false)
            ->set('paymentMethod', 'efectivo')
            ->call('confirmExactCash');

        $this->assertSame('3000.00', Sale::sole()->total);
        $this->assertSame(0, $box->fresh()->stock);
        $this->assertSame(18, $loose->fresh()->stock);
    }

    public function test_an_offline_sale_of_loose_units_also_opens_the_box(): void
    {
        $this->withCredentials();
        $cashSession = $this->openCashRegister();
        $loose = $this->looseTablets(price: 1500);
        $box = $this->boxOf($loose, boxes: 2, units: 20);

        $this->getJson(route('pos.offline.snapshot'))->assertOk()->assertJsonFragment(['id' => $loose->id, 'stock' => 40, 'sold_by_weight' => false]);

        $this->postJson(route('pos.offline.sync'), [
            'uuid' => (string) Str::uuid(),
            'sold_at' => now()->subMinutes(5)->toIso8601String(),
            'cash_session_id' => $cashSession->id,
            'type' => 'contado',
            'payment_method' => 'efectivo',
            'producer_id' => null,
            'voucher_number' => null,
            'provisional_number' => null,
            'items' => [['product_id' => $loose->id, 'quantity' => 3, 'unit_price' => 1500]],
        ])->assertOk()->assertDontSee('Faltó stock');

        $this->assertSame('4500.00', Sale::sole()->total);
        $this->assertSame(1, $box->fresh()->stock);
        $this->assertSame(17, $loose->fresh()->stock);
    }

    public function test_the_inventory_opens_and_finishes_a_box(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $loose = $this->looseTablets();
        $box = $this->boxOf($loose, boxes: 2, units: 20);

        Livewire::test(InventoryCatalog::class)
            ->assertSee('Abrir caja')
            ->assertSee('se suman 20 u. al suelto')
            ->call('openBag', $box->id)
            ->assertSee('Abierta: 20 u.')
            ->assertSee('Terminar caja')
            ->call('finishOpenBag', $loose->id)
            ->assertDontSee('Terminar caja');

        $this->assertSame(1, $box->fresh()->stock);
        $this->assertSame(0, $loose->fresh()->stock);
        $this->assertSame('Merma de caja: se terminó con 20 u. sin vender', $loose->stockMovements()->where('type', 'egreso')->sole()->reason);
    }

    public function test_the_editor_creates_the_loose_product_and_links_its_box(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $category = Category::factory()->create();

        Livewire::test(ProductEditor::class)
            ->call('create')
            ->set('form.sku', 'COMP-SUE')
            ->set('form.name', 'Comprimido suelto')
            ->set('form.category_id', $category->id)
            ->set('form.sold_by_weight', true)
            ->set('form.sold_by_unit', true)
            ->assertSet('form.sold_by_weight', false)
            ->set('form.cost_price', '1000')
            ->set('form.markup_percent', '40')
            ->set('form.initial_stock', '12')
            ->call('save')
            ->assertHasNoErrors();

        $loose = Product::sole();
        $this->assertTrue($loose->sold_by_unit);
        $this->assertSame(0, $loose->stock);

        $box = Product::factory()->for($category)->create(['stock' => 4]);

        Livewire::test(ProductEditor::class)
            ->call('edit', $box->id)
            ->set('form.bulk_product_id', $loose->id)
            ->assertSee('Unidades por caja')
            ->assertDontSee('Kilos por bolsa')
            ->call('save')
            ->assertHasErrors(['form.units_per_box' => 'required'])
            ->set('form.units_per_box', '20')
            ->call('save')
            ->assertHasNoErrors();

        $box->refresh();
        $this->assertSame([$loose->id, 20, null, 4], [$box->bulk_product_id, $box->units_per_box, $box->bag_weight_grams, $box->stock]);
    }

    public function test_unit_selling_cannot_be_switched_with_stock_loaded(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $product = Product::factory()->for(Category::factory())->create(['stock' => 4]);

        Livewire::test(ProductEditor::class)
            ->call('edit', $product->id)
            ->set('form.sold_by_unit', true)
            ->call('save')
            ->assertHasErrors('form.tracks_expiry');

        $this->assertFalse($product->fresh()->sold_by_unit);
    }

    /**
     * @param  array<int, int>  $quantities  units by product id
     */
    protected function sell(array $quantities): Sale
    {
        return app(CheckoutService::class)->execute(
            collect($quantities)->map(fn (int $quantity, int $productId) => ['product_id' => $productId, 'quantity' => $quantity])->values()->all(),
            ['type' => 'contado', 'payment_method' => 'efectivo'],
        );
    }

    protected function looseTablets(int $stock = 0, float $price = 1000): Product
    {
        return Product::factory()->for(Category::factory())->create([
            'name' => 'Comprimido suelto',
            'sold_by_unit' => true,
            'stock' => $stock,
            'min_stock' => 0,
            'price' => $price,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function boxOf(Product $loose, int $boxes, int $units, array $attributes = []): Product
    {
        return Product::factory()->for(Category::factory())->create([
            'name' => "Comprimidos caja x {$units}",
            'stock' => $boxes,
            'bulk_product_id' => $loose->id,
            'units_per_box' => $units,
            ...$attributes,
        ]);
    }
}
