<?php

namespace Tests\Feature;

use App\Exceptions\PaymentException;
use App\Livewire\Erp\AccountsReceivable;
use App\Models\CreditNote;
use App\Models\Producer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AccountStatementService;
use App\Services\CheckoutService;
use App\Services\PaymentAllocationService;
use App\Services\PaymentService;
use App\Services\RemitoRepricingService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CreditNoteReturnTest extends TestCase
{
    use RefreshDatabase;

    protected Producer $producer;

    protected Product $vaccine;

    protected Product $syringe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->admin()->create());
        $this->producer = Producer::factory()->create(['name' => 'Estancia La Josefina']);
        $this->vaccine = Product::factory()->create(['tracks_expiry' => false, 'stock' => 50, 'price' => 200]);
        $this->syringe = Product::factory()->create(['tracks_expiry' => false, 'stock' => 50, 'price' => 100]);
    }

    /**
     * @param  array<int, int>  $quantities  by product id
     * @param  array<string, mixed>  $options
     */
    protected function remito(array $quantities, array $options = []): Sale
    {
        return app(CheckoutService::class)->execute(
            collect($quantities)->map(fn (int $quantity, int $productId) => ['product_id' => $productId, 'quantity' => $quantity])->values()->all(),
            ['type' => 'remito', 'producer_id' => $this->producer->id, ...$options],
        );
    }

    /**
     * @param  array<int, int>  $quantities  by product id
     */
    protected function giveBack(Sale $sale, array $quantities, ?string $reason = null): CreditNote
    {
        $items = $sale->saleItems()->get()->keyBy('product_id');

        return app(PaymentService::class)->registerReturn(
            $this->producer->id,
            $sale->id,
            collect($quantities)->mapWithKeys(fn (int $quantity, int $productId) => [$items[$productId]->id => $quantity])->all(),
            $reason,
        );
    }

    protected function assertReplayMatchesStoredPayments(): void
    {
        $paid = app(PaymentAllocationService::class)->paidCentsBySale($this->producer->fresh());

        foreach ($this->producer->sales()->where('type', 'remito')->get() as $sale) {
            $this->assertSame((int) round((float) $sale->paid * 100), $paid[$sale->id] ?? 0, "Imputación de {$sale->voucher_number}");
        }
    }

    public function test_returning_a_whole_remito_cancels_it_and_puts_the_goods_back_in_stock(): void
    {
        $sale = $this->remito([$this->vaccine->id => 5, $this->syringe->id => 4]);

        $note = $this->giveBack($sale, [$this->vaccine->id => 5, $this->syringe->id => 4]);

        $this->assertSame(['1400.00', 'Devolución de mercadería', $sale->id], [$note->amount, $note->reason, $note->sale_id]);
        $this->assertSame(['pagada', '1400.00'], [$sale->fresh()->status, $sale->fresh()->paid]);
        $this->assertSame('0.00', $this->producer->fresh()->balance);
        $this->assertSame([50, 50], [$this->vaccine->fresh()->stock, $this->syringe->fresh()->stock]);
        $this->assertTrue($sale->fresh()->load('saleItems')->isFullyReturned());
        $this->assertSame([5, 4], $note->items->pluck('restocked_quantity')->all());

        $movement = StockMovement::query()->where('product_id', $this->vaccine->id)->where('type', 'ingreso')->sole();
        $this->assertSame([5, $sale->id], [$movement->quantity, $movement->sale_id]);
        $this->assertStringContainsString($note->voucher_number, $movement->reason);
        $this->assertReplayMatchesStoredPayments();
    }

    public function test_a_partial_return_credits_the_share_of_the_goods_and_settles_that_remito_before_older_ones(): void
    {
        $older = $this->remito([$this->syringe->id => 10]);
        $older->forceFill(['created_at' => now()->subDays(10)])->save();
        $sale = $this->remito([$this->vaccine->id => 5, $this->syringe->id => 4]);

        $note = $this->giveBack($sale, [$this->vaccine->id => 2], 'Frascos rotos al llegar');

        $this->assertSame('400.00', $note->amount);
        $this->assertSame(['parcial', '400.00'], [$sale->fresh()->status, $sale->fresh()->paid]);
        $this->assertSame(['pendiente', '0.00'], [$older->fresh()->status, $older->fresh()->paid]);
        $this->assertSame('2000.00', $this->producer->fresh()->balance);
        $this->assertSame(47, $this->vaccine->fresh()->stock);
        $this->assertSame(2, $sale->saleItems()->where('product_id', $this->vaccine->id)->value('returned_quantity'));
        $this->assertReplayMatchesStoredPayments();

        $row = app(AccountStatementService::class)->statement($this->producer->fresh())['rows']->firstWhere('kind', 'nota_credito');
        $this->assertSame("Devolución {$sale->voucher_number}: 2× {$this->vaccine->name} · Frascos rotos al llegar", $row['detail']);
    }

    public function test_the_rest_of_a_remito_returned_later_credits_exactly_what_is_left(): void
    {
        $sale = $this->remito([$this->vaccine->id => 3]);

        $first = $this->giveBack($sale, [$this->vaccine->id => 1]);
        $second = $this->giveBack($sale, [$this->vaccine->id => 2]);

        $this->assertSame(['200.00', '400.00'], [$first->amount, $second->amount]);
        $this->assertSame(['pagada', '600.00'], [$sale->fresh()->status, $sale->fresh()->paid]);
        $this->assertSame('0.00', $this->producer->fresh()->balance);
    }

    public function test_more_than_what_is_left_to_give_back_is_refused(): void
    {
        $sale = $this->remito([$this->vaccine->id => 3]);
        $this->giveBack($sale, [$this->vaccine->id => 2]);

        try {
            $this->giveBack($sale, [$this->vaccine->id => 2]);
            $this->fail('Se devolvió más de lo vendido.');
        } catch (PaymentException $e) {
            $this->assertStringContainsString('quedan 1 sin devolver', $e->getMessage());
        }

        $this->assertSame(1, CreditNote::query()->count());
        $this->assertSame(49, $this->vaccine->fresh()->stock);
    }

    public function test_a_remito_of_another_account_cannot_be_returned(): void
    {
        $other = Producer::factory()->create();
        $sale = app(CheckoutService::class)->execute([['product_id' => $this->vaccine->id, 'quantity' => 1]], ['type' => 'remito', 'producer_id' => $other->id]);

        $this->expectException(PaymentException::class);

        app(PaymentService::class)->registerReturn($this->producer->id, $sale->id, [$sale->saleItems->first()->id => 1]);
    }

    public function test_returning_goods_of_a_paid_remito_leaves_a_credit_balance(): void
    {
        $sale = $this->remito([$this->vaccine->id => 5]);
        app(PaymentService::class)->register($this->producer->id, 1000, 'efectivo');

        $this->giveBack($sale, [$this->vaccine->id => 2]);

        $this->assertSame('-400.00', $this->producer->fresh()->balance);
        $this->assertSame(['pagada', '1000.00'], [$sale->fresh()->status, $sale->fresh()->paid]);
        $this->assertSame(47, $this->vaccine->fresh()->stock);
    }

    public function test_returned_units_go_back_to_the_lots_they_left_from(): void
    {
        $product = Product::factory()->tracksExpiry()->create(['price' => 300]);
        $stock = app(StockService::class);
        $stock->restock($product, 3, 'A1', today()->addDays(30)->toDateString());
        $stock->restock($product, 10, 'B2', today()->addDays(200)->toDateString());

        $sale = $this->remito([$product->id => 5]);
        $this->assertSame([0, 8], [$product->lots()->where('lot_number', 'A1')->value('quantity'), $product->lots()->where('lot_number', 'B2')->value('quantity')]);

        $this->giveBack($sale, [$product->id => 4]);

        $this->assertSame([2, 10], [$product->lots()->where('lot_number', 'A1')->value('quantity'), $product->lots()->where('lot_number', 'B2')->value('quantity')]);
        $this->assertSame(12, $product->fresh()->stock);
        $this->assertSame(2, StockMovement::query()->where('product_id', $product->id)->where('type', 'ingreso')->whereNotNull('sale_id')->count());
    }

    public function test_honorarios_are_credited_without_moving_stock(): void
    {
        $sale = $this->remito([$this->vaccine->id => 1], ['fees' => [['description' => 'Vacunación aftosa 30 cabezas', 'amount' => 9000]]]);
        $fee = $sale->saleItems->firstWhere('product_id', null);

        $note = app(PaymentService::class)->registerReturn($this->producer->id, $sale->id, [$fee->id => 1], 'Trabajo no realizado');

        $this->assertSame(['9000.00', 0], [$note->amount, $note->items->first()->restocked_quantity]);
        $this->assertSame(49, $this->vaccine->fresh()->stock);
        $this->assertSame('200.00', $this->producer->fresh()->balance);
    }

    public function test_returned_goods_no_longer_follow_price_increases(): void
    {
        $sale = $this->remito([$this->vaccine->id => 5, $this->syringe->id => 5]);
        $this->giveBack($sale, [$this->syringe->id => 5]);

        $this->syringe->update(['price' => 150]);
        $this->assertSame(0, app(RemitoRepricingService::class)->syncProduct($this->syringe->id));

        $this->vaccine->update(['price' => 240]);
        app(RemitoRepricingService::class)->syncProduct($this->vaccine->id);

        $this->assertSame(['1700.00', '500.00'], [$sale->fresh()->total, $sale->fresh()->paid]);
        $this->assertSame('1200.00', $this->producer->fresh()->balance);
        $this->assertReplayMatchesStoredPayments();
    }

    public function test_the_whole_remito_is_returned_from_the_accounts_screen(): void
    {
        $sale = $this->remito([$this->vaccine->id => 5, $this->syringe->id => 4]);
        $vaccineLine = $sale->saleItems->firstWhere('product_id', $this->vaccine->id);

        Livewire::test(AccountsReceivable::class)
            ->set('producerId', $this->producer->id)
            ->call('openCreditNoteModal', $sale->id)
            ->assertSet('returnSaleId', $sale->id)
            ->call('returnWholeRemito')
            ->assertSet("returnQuantities.{$vaccineLine->id}", '5')
            ->assertSee('1.400,00')
            ->call('registerCreditNote')
            ->assertHasNoErrors()
            ->assertSet('showCreditNoteModal', false)
            ->assertSee('volvió al stock');

        $this->assertSame(['pagada', 50], [$sale->fresh()->status, $this->vaccine->fresh()->stock]);
    }

    public function test_kilos_of_a_weight_item_are_given_back_from_the_accounts_screen(): void
    {
        $food = Product::factory()->create(['tracks_expiry' => false, 'sold_by_weight' => true, 'stock' => 10000, 'price' => 8000]);
        $sale = $this->remito([$food->id => 2500]);
        $line = $sale->saleItems->first();

        Livewire::test(AccountsReceivable::class)
            ->set('producerId', $this->producer->id)
            ->call('openCreditNoteModal', $sale->id)
            ->set("returnQuantities.{$line->id}", '3')
            ->call('registerCreditNote')
            ->assertHasErrors("returnQuantities.{$line->id}")
            ->set("returnQuantities.{$line->id}", '1,5')
            ->call('registerCreditNote')
            ->assertHasNoErrors();

        $this->assertSame('12000.00', CreditNote::query()->sole()->amount);
        $this->assertSame(9000, $food->fresh()->stock);
        $this->assertSame('8000.00', $this->producer->fresh()->balance);
    }

    public function test_goods_returned_without_going_back_to_stock_still_lower_the_debt(): void
    {
        $sale = $this->remito([$this->vaccine->id => 5]);
        $line = $sale->saleItems->sole();

        $note = app(PaymentService::class)->registerReturn($this->producer->id, $sale->id, [$line->id => 2], 'Frascos rotos', null, false);

        $this->assertSame(['400.00', 0], [$note->amount, $note->items->sole()->restocked_quantity]);
        $this->assertSame(45, $this->vaccine->fresh()->stock);
        $this->assertSame(0, StockMovement::query()->where('type', 'ingreso')->count());
        $this->assertSame('600.00', $this->producer->fresh()->balance);
        $this->assertSame(2, $line->fresh()->returned_quantity);
    }

    public function test_the_return_to_stock_check_can_be_unticked_from_the_accounts_screen(): void
    {
        $sale = $this->remito([$this->vaccine->id => 5]);
        $line = $sale->saleItems->sole();

        Livewire::test(AccountsReceivable::class)
            ->set('producerId', $this->producer->id)
            ->call('openCreditNoteModal', $sale->id)
            ->assertSet('returnToStock', true)
            ->set("returnQuantities.{$line->id}", '5')
            ->set('returnToStock', false)
            ->assertSee('No vuelve al stock')
            ->call('registerCreditNote')
            ->assertHasNoErrors()
            ->assertSee('La mercadería no volvió al stock.')
            ->assertSet('returnToStock', true);

        $this->assertSame(['pagada', 45], [$sale->fresh()->status, $this->vaccine->fresh()->stock]);
    }
}
