<?php

namespace Tests\Feature;

use App\Models\Producer;
use App\Models\Product;
use App\Models\RemitoPriceUpdate;
use App\Models\Sale;
use App\Services\AccountDocumentService;
use App\Services\AccountStatementService;
use App\Services\CashAuditService;
use App\Services\CheckoutService;
use App\Services\PaymentAllocationService;
use App\Services\PaymentService;
use App\Services\ProductService;
use App\Services\RemitoRepricingService;
use App\Services\StockService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RemitoRepricingTest extends TestCase
{
    use RefreshDatabase;

    protected Producer $producer;

    protected Product $vaccine;

    protected Product $wormer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 11, 2)->setTime(10, 0));
        $this->producer = Producer::factory()->create(['balance' => 0, 'credit_limit' => null]);
        $this->vaccine = Product::factory()->create(['sku' => 'VAC', 'is_active' => true, 'tracks_expiry' => false, 'sold_by_weight' => false, 'stock' => 100, 'price' => 100, 'vat_percent' => 0]);
        $this->wormer = Product::factory()->create(['sku' => 'ANT', 'is_active' => true, 'tracks_expiry' => false, 'sold_by_weight' => false, 'stock' => 100, 'price' => 50, 'vat_percent' => 0]);
    }

    /**
     * @param  array<int, int>  $quantities  product id => units
     */
    protected function remito(array $quantities): Sale
    {
        $items = collect($quantities)->map(fn (int $quantity, int $productId) => ['product_id' => $productId, 'quantity' => $quantity])->values()->all();

        return app(CheckoutService::class)->execute($items, ['type' => 'remito', 'producer_id' => $this->producer->id]);
    }

    protected function changePrice(Product $product, float $price): void
    {
        app(ProductService::class)->update($product->fresh(), ['price' => $price]);
    }

    public function test_a_price_change_updates_the_unpaid_remito_and_the_balance(): void
    {
        $sale = $this->remito([$this->vaccine->id => 10, $this->wormer->id => 2]);

        $this->travel(3)->days();
        $this->changePrice($this->vaccine, 120);

        $sale->refresh();
        $this->assertSame(['1300.00', '0.00', 'pendiente'], [$sale->total, $sale->paid, $sale->status]);
        $this->assertSame(1100.0, $sale->originalTotal());
        $this->assertSame('1300.00', $this->producer->fresh()->balance);

        $update = RemitoPriceUpdate::sole();
        $this->assertSame(['100.00', '120.00', '200.00'], [$update->previous_price, $update->new_price, $update->amount]);
    }

    public function test_only_the_unpaid_part_of_a_partial_remito_is_revalued(): void
    {
        $sale = $this->remito([$this->vaccine->id => 10]);
        app(PaymentService::class)->register($this->producer->id, 500, 'efectivo');

        $this->changePrice($this->vaccine, 200);

        $sale->refresh();
        $this->assertSame(['1500.00', '500.00', 'parcial'], [$sale->total, $sale->paid, $sale->status]);
        $this->assertSame('1000.00', $this->producer->fresh()->balance);
    }

    public function test_paid_remitos_and_cash_sales_keep_their_price(): void
    {
        $paid = $this->remito([$this->vaccine->id => 1]);
        app(PaymentService::class)->register($this->producer->id, 100, 'efectivo');
        $cash = app(CheckoutService::class)->execute([['product_id' => $this->vaccine->id, 'quantity' => 1]], ['type' => 'contado', 'payment_method' => 'efectivo']);

        $this->changePrice($this->vaccine, 300);

        $this->assertSame('100.00', $paid->fresh()->total);
        $this->assertSame('100.00', $cash->fresh()->total);
        $this->assertSame('0.00', $this->producer->fresh()->balance);
        $this->assertSame(0, RemitoPriceUpdate::count());
    }

    public function test_a_price_drop_leaves_the_remito_as_it_was(): void
    {
        $sale = $this->remito([$this->vaccine->id => 4]);

        $this->changePrice($this->vaccine, 75);

        $this->assertSame('400.00', $sale->fresh()->total);
        $this->assertSame('400.00', $this->producer->fresh()->balance);
        $this->assertSame(0, RemitoPriceUpdate::count());
    }

    public function test_after_a_drop_a_rise_applies_only_above_the_price_already_charged(): void
    {
        $sale = $this->remito([$this->vaccine->id => 2]);

        $this->changePrice($this->vaccine, 80);
        $this->changePrice($this->vaccine, 90);
        $this->assertSame('200.00', $sale->fresh()->total);

        $this->changePrice($this->vaccine, 110);

        $this->assertSame('220.00', $sale->fresh()->total);
        $this->assertSame('220.00', $this->producer->fresh()->balance);
        $this->assertSame(['100.00', '110.00'], [RemitoPriceUpdate::sole()->previous_price, RemitoPriceUpdate::sole()->new_price]);
    }

    public function test_successive_rises_chain_and_a_repeated_sync_changes_nothing(): void
    {
        $sale = $this->remito([$this->vaccine->id => 2]);

        $this->changePrice($this->vaccine, 150);
        $this->changePrice($this->vaccine, 130);
        $this->changePrice($this->vaccine, 170);
        app(RemitoRepricingService::class)->syncProduct($this->vaccine->id);

        $this->assertSame('340.00', $sale->fresh()->total);
        $this->assertSame('340.00', $this->producer->fresh()->balance);
        $this->assertSame([['100.00', '150.00'], ['150.00', '170.00']], RemitoPriceUpdate::orderBy('id')->get()->map(fn ($update) => [$update->previous_price, $update->new_price])->all());
    }

    public function test_a_new_cost_on_restock_also_updates_the_remitos(): void
    {
        $this->vaccine->update(['cost_price' => 50, 'markup_percent' => 100, 'vat_percent' => 0]);
        $sale = $this->remito([$this->vaccine->id => 1]);

        app(StockService::class)->restock($this->vaccine, 10, newCost: 60);

        $this->assertSame('120.00', $sale->fresh()->total);
    }

    public function test_the_remito_pdf_lists_the_update_and_adds_up_to_the_current_total(): void
    {
        $sale = $this->remito([$this->vaccine->id => 10]);
        $this->travel(5)->days();
        $this->changePrice($this->vaccine, 130);

        $document = app(AccountDocumentService::class)->remito($sale->fresh());

        $this->assertCount(2, $document['lines']);
        $this->assertSame(1300.0, $document['totals']['total']);
        $this->assertSame('07/11/2026', $document['lines']->last()['date']);
        $this->assertStringContainsString('Act. precio', view('pdf.remito', $document)->render());
    }

    public function test_the_statement_shows_the_remito_at_its_original_total_and_the_update_below_it(): void
    {
        $sale = $this->remito([$this->vaccine->id => 10]);
        $this->travel(5)->days();
        $this->changePrice($this->vaccine, 130);
        $this->travel(1)->days();
        app(PaymentService::class)->register($this->producer->id, 1300, 'transferencia');

        $statement = app(AccountStatementService::class)->statement($this->producer->fresh());

        $this->assertSame(['remito', 'actualizacion', 'pago'], $statement['rows']->pluck('kind')->all());
        $this->assertSame([1000.0, 300.0, 0.0], $statement['rows']->pluck('debit')->all());
        $this->assertSame(0.0, $statement['closing']);
        $this->assertSame('pagada', $sale->fresh()->status);

        $html = view('pdf.account-statement', app(AccountDocumentService::class)->statement($this->producer->fresh()))->render();
        $this->assertStringContainsString('Act. precio remito', $html);
    }

    public function test_the_opening_balance_counts_each_update_on_its_own_date(): void
    {
        $this->remito([$this->vaccine->id => 10]);
        $this->travel(10)->days();
        $this->changePrice($this->vaccine, 130);

        $before = app(AccountStatementService::class)->statement($this->producer->fresh(), CarbonImmutable::parse('2026-11-05'));
        $after = app(AccountStatementService::class)->statement($this->producer->fresh(), CarbonImmutable::parse('2026-11-20'));

        $this->assertSame([1000.0, 1300.0], [$before['opening'], $before['closing']]);
        $this->assertSame([1300.0, 1300.0], [$after['opening'], $after['closing']]);
    }

    public function test_a_receipt_shows_the_remito_at_what_it_was_worth_when_paid(): void
    {
        $this->remito([$this->vaccine->id => 10]);
        $first = app(PaymentService::class)->register($this->producer->id, 400, 'efectivo');
        $this->travel(1)->days();
        $this->changePrice($this->vaccine, 150);

        $allocation = app(PaymentAllocationService::class)->forPayment($first)['allocations']->sole();
        $this->assertSame([1000.0, 400.0, 600.0], [$allocation['total'], $allocation['applied'], $allocation['pending']]);

        $this->travel(1)->days();
        $second = app(PaymentService::class)->register($this->producer->id, 900, 'efectivo');
        $receipt = app(PaymentAllocationService::class)->forPayment($second);

        $this->assertSame([1300.0, 900.0, 0.0], [$receipt['allocations']->sole()['total'], $receipt['allocations']->sole()['applied'], $receipt['allocations']->sole()['pending']]);
        $this->assertSame([900.0, 0.0], [$receipt['balance_before'], $receipt['balance_after']]);
    }

    public function test_the_cash_audit_keeps_the_amount_of_the_day_of_the_sale(): void
    {
        $sale = $this->remito([$this->vaccine->id => 10]);
        $this->travel(2)->days();
        $this->changePrice($this->vaccine, 130);

        $entry = app(CashAuditService::class)->entries(CarbonImmutable::parse('2026-11-02'))->firstWhere('key', "sale-{$sale->id}");

        $this->assertSame(1000.0, $entry['amount']);
    }
}
