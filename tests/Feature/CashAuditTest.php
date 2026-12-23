<?php

namespace Tests\Feature;

use App\Livewire\Erp\AccountsReceivable;
use App\Livewire\Erp\DailyAudit;
use App\Livewire\Pos\PosDesk;
use App\Models\Payment;
use App\Models\Producer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\CashAuditService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CashAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 10, 20)->setTime(12, 0));
    }

    public function test_the_summary_splits_the_day_by_method(): void
    {
        $producer = Producer::factory()->create(['name' => 'Estancia La Josefina', 'balance' => 9000]);

        $at = fn (int $hour) => today()->setTime($hour, 0);

        Sale::factory()->create(['payment_method' => 'efectivo', 'total' => 1000, 'created_at' => $at(9)]);
        Sale::factory()->create(['payment_method' => 'qr', 'total' => 2500.50, 'created_at' => $at(10)]);
        Sale::factory()->create(['payment_method' => 'tarjeta', 'total' => 499.50, 'created_at' => $at(11)]);
        Sale::factory()->remito()->for($producer)->create(['total' => 9000, 'created_at' => $at(12)]);
        Sale::factory()->create(['payment_method' => 'efectivo', 'total' => 7777, 'created_at' => now()->subDay()]);
        $payment = Payment::factory()->for($producer)->create(['amount' => 300, 'payment_method' => 'transferencia', 'created_at' => $at(13)]);

        $audit = app(CashAuditService::class);
        $entries = $audit->entries(CarbonImmutable::today());
        $summary = $audit->summary($entries);

        $this->assertSame(['C-00000001', 'C-00000002', 'C-00000003', 'R-00000001', $payment->voucher_number], $entries->pluck('voucher')->all());
        $this->assertSame(4300.0, $summary['collected']);
        $this->assertSame(1000.0, $summary['cash']);
        $this->assertSame(2800.5, $summary['bank']);
        $this->assertSame([4, 3, 1, 9000.0, 1, 300.0], [$summary['vouchers'], $summary['tickets'], $summary['remitos'], $summary['remitos_amount'], $summary['payments'], $summary['payments_amount']]);
        $this->assertSame(['qr' => 2500.5, 'efectivo' => 1000.0, 'tarjeta' => 499.5, 'transferencia' => 300.0], $summary['by_method']);
    }

    public function test_the_sales_total_adds_what_was_left_on_account_without_counting_its_payments_twice(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->admin()->create());
        $producer = Producer::factory()->create(['balance' => 9000]);

        Sale::factory()->create(['payment_method' => 'efectivo', 'total' => 1000]);
        Sale::factory()->create(['payment_method' => 'mercado_pago', 'total' => 2500.50]);
        Sale::factory()->create(['payment_method' => 'tarjeta', 'total' => 499.50]);
        Sale::factory()->remito()->for($producer)->create(['total' => 9000]);
        Payment::factory()->for($producer)->create(['amount' => 300, 'payment_method' => 'efectivo']);

        $component = Livewire::test(DailyAudit::class);
        $summary = $component->instance()->summary;

        $this->assertSame(
            [499.5, 4000.0, 9000.0, 13000.0],
            [$summary['sales_other'], $summary['sales_charged'], $summary['remitos_amount'], $summary['sales_total']],
        );
        // The drawer: the cash sale and the cash payment, never the debt.
        $this->assertSame(1300.0, $summary['cash']);

        $component->assertSeeInOrder([
            'Transacciones del día',
            'Ventas en Mercado Pago, efectivo y otros medios', '4.000,00',
            'Deudas de cuentas corrientes', '9.000,00',
            'Total', '13.000,00',
            'Cobros de cuentas corrientes', '300,00',
        ]);
    }

    public function test_the_pos_charges_through_mercado_pago_and_no_longer_takes_qr_or_cards(): void
    {
        $this->withoutVite();
        $product = Product::factory()->create(['is_active' => true, 'tracks_expiry' => false, 'stock' => 10, 'price' => 1500]);
        $this->openCashRegister();

        Livewire::test(PosDesk::class)
            ->assertSee('Mercado Pago')
            ->assertDontSee('QR / Transf.')
            ->assertDontSee('Tarjetas')
            ->call('addProduct', $product->id)
            ->set('paymentMethod', 'tarjeta')
            ->call('confirm')
            ->assertSet('alert', 'Elegí un medio de cobro.')
            ->set('paymentMethod', 'qr')
            ->call('confirm')
            ->assertSet('alert', 'Elegí un medio de cobro.')
            ->set('paymentMethod', 'mercado_pago')
            ->call('confirm');

        $this->assertSame('mercado_pago', Sale::sole()->payment_method);

        $summary = app(CashAuditService::class)->summary(app(CashAuditService::class)->entries(CarbonImmutable::today()));
        $this->assertSame(0.0, $summary['cash']);
        $this->assertSame(1500.0, $summary['bank']);
        $this->assertSame(['mercado_pago' => 1500.0], $summary['by_method']);

        $this->actingAs(User::factory()->admin()->create());
        $this->get('/erp/auditoria')->assertOk()->assertSee('Mercado Pago / Transferencia');
    }

    public function test_each_movement_shows_the_user_who_made_it(): void
    {
        $this->withoutVite();
        $seller = User::factory()->create(['name' => 'Laura']);
        $admin = User::factory()->admin()->create(['name' => 'Diego']);
        $product = Product::factory()->create(['is_active' => true, 'tracks_expiry' => false, 'stock' => 10, 'price' => 1500]);
        $producer = Producer::factory()->create(['name' => 'Estancia La Josefina']);

        $this->openCashRegister($seller);
        Livewire::test(PosDesk::class)
            ->call('addProduct', $product->id)
            ->call('selectProducer', $producer->id)
            ->set('paymentMethod', 'cuenta_corriente')
            ->call('confirm');

        $this->travel(1)->minutes();
        $this->actingAs($admin);
        Livewire::test(AccountsReceivable::class)
            ->call('selectProducer', $producer->id)
            ->call('openPaymentModal')
            ->set('paymentAmount', '500')
            ->call('registerPayment');

        $this->travel(1)->minutes();
        Sale::factory()->create(['payment_method' => 'efectivo', 'total' => 100]);
        $payment = Payment::sole();

        $entries = app(CashAuditService::class)->entries(CarbonImmutable::today());

        $this->assertSame([
            'R-00000001' => ['Laura', User::ROLE_SELLER],
            $payment->voucher_number => ['Diego', User::ROLE_ADMIN],
            'C-00000001' => [null, null],
        ], $entries->mapWithKeys(fn (array $entry) => [$entry['voucher'] => [$entry['user'], $entry['user_role']]])->all());

        $this->get('/erp/auditoria')->assertOk()
            ->assertSeeInOrder(['R-00000001', 'Laura', 'Vendedor', $payment->voucher_number, 'Diego', 'Administrador', 'C-00000001', 'Sin registrar']);
    }

    public function test_the_day_exports_to_csv_with_the_balance_and_the_movements(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $producer = Producer::factory()->create(['name' => 'Estancia La Josefina']);
        $day = today()->subDays(2);
        $at = fn (int $hour) => $day->copy()->setTime($hour, 0);

        Sale::factory()->create(['payment_method' => 'efectivo', 'total' => 1000, 'created_at' => $at(9)]);
        Sale::factory()->create(['payment_method' => 'qr', 'total' => 2500.50, 'created_at' => $at(10)]);
        Sale::factory()->remito()->for($producer)->create(['total' => 9000, 'created_at' => $at(11)]);
        $payment = Payment::factory()->for($producer)->create(['amount' => 300, 'payment_method' => 'transferencia', 'created_at' => $at(12)]);
        Sale::factory()->create(['payment_method' => 'efectivo', 'total' => 7777, 'created_at' => today()]);

        $response = $this->get(route('erp.audit.export', ['date' => $day->toDateString()]))->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('arqueo-'.$day->toDateString().'.csv', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("\"Total cobrado\";3800,50\n", $csv);
        $this->assertStringContainsString("\"Dinero en efectivo\";1000,00\n", $csv);
        $this->assertStringContainsString("\"Mercado Pago / Transferencia\";2800,50\n", $csv);
        $this->assertStringContainsString("\"Tickets contado\";3500,50;2\n", $csv);
        $this->assertStringContainsString('R-00000001;Remito;"Estancia La Josefina";"Cuenta Corriente";"Sin registrar";;9000,00;0,00', $csv);
        $this->assertStringContainsString($payment->voucher_number.';"Cobro Cta. Cte."', $csv);
        $this->assertStringNotContainsString('7777', $csv);

        $this->withoutVite()->get('/erp/auditoria?date='.$day->toDateString())
            ->assertSee(route('erp.audit.export', ['date' => $day->toDateString()]), false);
    }

    public function test_the_transaction_log_can_span_the_week_or_the_month(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->admin()->create());
        $this->travelTo(CarbonImmutable::parse('2026-11-11 15:00'));

        Sale::factory()->create(['payment_method' => 'efectivo', 'total' => 100, 'created_at' => '2026-11-11 09:00']);
        Sale::factory()->create(['payment_method' => 'efectivo', 'total' => 200, 'created_at' => '2026-11-09 09:00']);
        Sale::factory()->create(['payment_method' => 'qr', 'total' => 400, 'created_at' => '2026-11-02 09:00']);
        Sale::factory()->create(['payment_method' => 'qr', 'total' => 800, 'created_at' => '2026-10-31 09:00']);

        $component = Livewire::test(DailyAudit::class);
        $collected = fn () => [$component->instance()->transactions->count(), $component->instance()->transactionsSummary['collected']];

        $this->assertSame([1, 100.0], $collected());

        $component->call('$set', 'period', 'semana')->assertSee('Transacciones de la semana del 09/11 al 15/11/2026');
        $this->assertSame([2, 300.0], $collected());

        $component->call('$set', 'period', 'mes')->assertSee('Transacciones de noviembre de 2026');
        $this->assertSame([3, 700.0], $collected());
        $component->assertSeeInOrder(['Ventas en Mercado Pago y efectivo', '700,00', 'Deudas de cuentas corrientes', '0,00', 'Total', '700,00']);
        $this->assertSame(100.0, $component->instance()->summary['collected']);

        $component->set('period', 'cualquiera');
        $this->assertSame('dia', $component->get('period'));
    }

    public function test_the_screen_ignores_future_and_invalid_dates(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->assertTrue(Livewire::test(DailyAudit::class)->set('date', now()->addDay()->toDateString())->instance()->day->isToday());
        $this->assertTrue(Livewire::test(DailyAudit::class)->set('date', 'no-es-fecha')->instance()->day->isToday());
        $this->assertSame(now()->subDays(2)->toDateString(), Livewire::test(DailyAudit::class)->set('date', now()->subDays(2)->toDateString())->instance()->day->toDateString());
    }

    public function test_each_sale_lists_the_products_it_sold(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $sale = Sale::factory()->create(['payment_method' => 'efectivo', 'total' => 3800, 'created_at' => today()->setTime(9, 0)]);
        $sale->saleItems()->create(['product_id' => Product::factory()->create(['name' => 'Ivermectina 1%'])->id, 'quantity' => 2, 'unit_price' => 1500, 'subtotal' => 3000]);
        $sale->saleItems()->create(['product_id' => Product::factory()->create(['name' => 'Dog Chow suelto'])->id, 'quantity' => 250, 'sold_by_weight' => true, 'unit_price' => 3200, 'subtotal' => 800]);
        Payment::factory()->for(Producer::factory())->create(['amount' => 5000, 'notes' => null, 'created_at' => today()->setTime(10, 0)]);

        Livewire::test(DailyAudit::class)
            ->assertSee('Detalle')
            ->assertSee('2 × Ivermectina 1%')
            ->assertSee('250 g × Dog Chow suelto')
            ->assertSee('Cobro de cuenta corriente');
    }

    public function test_clicking_a_voucher_prints_its_ticket_and_a_payment_opens_its_receipt(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $sale = Sale::factory()->create(['voucher_number' => 'C-00000007', 'payment_method' => 'mercado_pago', 'total' => 3000, 'created_at' => today()->setTime(9, 0)]);
        $sale->saleItems()->create(['product_id' => Product::factory()->create(['name' => 'Ivermectina 1%'])->id, 'quantity' => 2, 'unit_price' => 1500, 'subtotal' => 3000]);
        $payment = Payment::factory()->for(Producer::factory())->create(['amount' => 5000, 'created_at' => today()->setTime(10, 0)]);

        $html = Livewire::test(DailyAudit::class)
            ->assertSeeHtml(route('erp.payments.receipt-pdf', $payment))
            ->call('printTicket', $sale->id)
            ->assertDispatched('print-sale-ticket')
            ->html();

        $ticket = preg_replace('/\s+/', ' ', strip_tags(substr($html, strpos($html, 'x-ref="ticket"'))));

        $this->assertStringContainsString('C-00000007', $ticket);
        $this->assertStringContainsString('Mercado Pago', $ticket);
        $this->assertStringContainsString('Ivermectina 1%', $ticket);
    }
}
