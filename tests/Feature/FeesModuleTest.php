<?php

namespace Tests\Feature;

use App\Exceptions\FeeException;
use App\Livewire\Erp\DailyAudit;
use App\Livewire\Erp\Fees;
use App\Models\Fee;
use App\Models\FeeCharge;
use App\Models\Producer;
use App\Models\RemitoPriceUpdate;
use App\Models\Sale;
use App\Models\User;
use App\Services\AccountDocumentService;
use App\Services\FeeService;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FeesModuleTest extends TestCase
{
    use RefreshDatabase;

    protected Producer $producer;

    protected Fee $visit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 11, 20)->setTime(10, 0));
        $this->producer = Producer::factory()->create(['name' => 'Estancia La Josefina', 'balance' => 0, 'credit_limit' => null]);
        $this->visit = Fee::factory()->create(['name' => 'Visita a campo', 'price' => 10000]);
    }

    protected function fees(): FeeService
    {
        return app(FeeService::class);
    }

    public function test_each_day_of_work_goes_in_its_own_remito_dated_that_day(): void
    {
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo', 10000, CarbonImmutable::parse('2026-11-10'));
        $this->fees()->addCharge($this->producer->id, null, 'Tacto rectal 120 vacas', 36000, CarbonImmutable::parse('2026-11-10'));
        $this->fees()->addCharge($this->producer->id, null, 'Castración 30 terneros', 15000, CarbonImmutable::parse('2026-11-12'));

        $sale = $this->fees()->remit($this->producer->id, CarbonImmutable::parse('2026-11-10'));

        $this->assertSame(['remito', '46000.00', 'pendiente'], [$sale->type, $sale->total, $sale->status]);
        $this->assertSame('2026-11-10 23:59:59', $sale->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('46000.00', $this->producer->fresh()->balance);
        $this->assertSame(['Castración 30 terneros'], FeeCharge::pluck('description')->all());

        $lines = app(AccountDocumentService::class)->remito($sale->fresh())['lines'];
        $this->assertSame(['10/11/2026', '10/11/2026'], $lines->pluck('date')->all());
        $this->assertSame(['HON', 'HON'], $lines->pluck('code')->all());
        $this->assertSame('10000.00', $sale->saleItems()->where('fee_id', $this->visit->id)->sole()->catalog_price);

        $second = $this->fees()->remit($this->producer->id, CarbonImmutable::parse('2026-11-12'));

        $this->assertNotSame($sale->voucher_number, $second->voucher_number);
        $this->assertSame(['15000.00', '2026-11-12'], [$second->total, $second->created_at->toDateString()]);
        $this->assertSame(0, FeeCharge::count());
    }

    public function test_a_day_without_pending_honorarios_has_no_remito(): void
    {
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo', 10000, CarbonImmutable::parse('2026-11-10'));

        $this->expectExceptionMessage('No hay honorarios pendientes del 11/11/2026');
        $this->fees()->remit($this->producer->id, CarbonImmutable::parse('2026-11-11'));
    }

    public function test_a_remito_dated_today_takes_the_current_time(): void
    {
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo', 10000, CarbonImmutable::today());

        $sale = $this->fees()->remit($this->producer->id, CarbonImmutable::today());

        $this->assertSame('2026-11-20 10:00:00', $sale->created_at->format('Y-m-d H:i:s'));
    }

    public function test_the_remito_date_cannot_be_in_the_future(): void
    {
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo', 10000, CarbonImmutable::today());

        $this->expectException(FeeException::class);
        $this->fees()->remit($this->producer->id, CarbonImmutable::tomorrow());
    }

    public function test_a_remito_dated_before_a_payment_takes_its_share_of_it(): void
    {
        // The payment of the 14th left saldo a favor, which paid the remito of the 18th.
        $this->travelTo(CarbonImmutable::parse('2026-11-14 09:00'));
        app(PaymentService::class)->register($this->producer->id, 10000, 'efectivo');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00'));
        $this->fees()->addCharge($this->producer->id, null, 'Revisación de toros', 10000, CarbonImmutable::parse('2026-11-18'));
        $later = $this->fees()->remit($this->producer->id, CarbonImmutable::parse('2026-11-18'));
        $this->assertSame('pagada', $later->status);

        // Work of the 10th, remitted now: the payment of the 14th goes to it first, oldest first.
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo', 10000, CarbonImmutable::parse('2026-11-10'));
        $earlier = $this->fees()->remit($this->producer->id, CarbonImmutable::parse('2026-11-10'));

        $this->assertSame(['10000.00', 'pagada'], [$earlier->paid, $earlier->status]);
        $this->assertSame(['0.00', 'pendiente'], [$later->fresh()->paid, $later->fresh()->status]);
        $this->assertSame('10000.00', $this->producer->fresh()->balance);
    }

    public function test_a_charge_needs_a_price_above_zero(): void
    {
        $this->expectException(FeeException::class);
        $this->fees()->addCharge($this->producer->id, null, 'Visita', 0, CarbonImmutable::today());
    }

    public function test_a_catalog_price_change_updates_pending_honorarios_and_unpaid_remitos(): void
    {
        // A charge at the catalog price, and one charged 50% more (a farther estancia).
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo', 10000, CarbonImmutable::parse('2026-11-10'));
        $remito = $this->fees()->remit($this->producer->id, CarbonImmutable::parse('2026-11-10'));
        $pending = $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo lejana', 15000, CarbonImmutable::parse('2026-11-18'));

        $updated = $this->fees()->updateFee($this->visit, 'Visita a campo', 12000);

        $this->assertSame(1, $updated);
        $this->assertSame(['18000.00', '12000.00'], [$pending->fresh()->price, $pending->fresh()->catalog_price]);
        $this->assertSame('12000.00', $remito->fresh()->total);
        $this->assertSame('12000.00', $this->producer->fresh()->balance);
        $this->assertSame(['10000.00', '12000.00'], [RemitoPriceUpdate::sole()->previous_price, RemitoPriceUpdate::sole()->new_price]);
    }

    public function test_a_hand_priced_line_keeps_its_proportion_in_the_remito(): void
    {
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo lejana', 15000, CarbonImmutable::parse('2026-11-10'));
        $remito = $this->fees()->remit($this->producer->id, CarbonImmutable::parse('2026-11-10'));

        $this->fees()->updateFee($this->visit, 'Visita a campo', 12000);

        $this->assertSame('18000.00', $remito->fresh()->total);
    }

    public function test_paid_remitos_and_free_text_honorarios_keep_their_price(): void
    {
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo', 10000, CarbonImmutable::parse('2026-11-10'));
        $paid = $this->fees()->remit($this->producer->id, CarbonImmutable::parse('2026-11-10'));
        app(PaymentService::class)->register($this->producer->id, 10000, 'efectivo');
        $free = $this->fees()->addCharge($this->producer->id, null, 'Urgencia nocturna', 20000, CarbonImmutable::parse('2026-11-19'));

        $this->assertSame(0, $this->fees()->updateFee($this->visit, 'Visita a campo', 12000));
        $this->assertSame('10000.00', $paid->fresh()->total);
        $this->assertSame('20000.00', $free->fresh()->price);
    }

    public function test_a_catalog_honorario_in_use_gets_a_baja_instead_of_being_deleted(): void
    {
        $unused = Fee::factory()->create();
        FeeCharge::factory()->for($this->producer)->create(['fee_id' => $this->visit->id]);

        $this->assertTrue($this->fees()->deleteFee($unused));
        $this->assertFalse($this->fees()->deleteFee($this->visit));
        $this->assertModelMissing($unused);
        $this->assertFalse($this->visit->fresh()->is_active);
    }

    public function test_the_screen_loads_edits_and_remits_honorarios_by_date(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $component = Livewire::test(Fees::class)
            ->set('producerId', $this->producer->id)
            ->set('feeId', $this->visit->id)
            ->assertSet('description', 'Visita a campo')
            ->assertSet('price', '10000')
            ->set('performedOn', '2026-11-16')
            ->call('addCharge')
            ->assertHasNoErrors()
            ->set('producerId', $this->producer->id)
            ->set('description', 'Urgencia parto')
            ->set('price', '20000')
            ->set('performedOn', '2026-11-18')
            ->call('addCharge')
            ->assertHasNoErrors()
            ->assertSee('Remito del 16/11/2026')
            ->assertSee('Remito del 18/11/2026');

        $visit = FeeCharge::where('fee_id', $this->visit->id)->sole();

        // Moving the visit to another day takes it to that day's remito.
        $component->call('editCharge', $visit->id)
            ->set('editPrice', '12.500')
            ->set('editPerformedOn', '2026-11-17')
            ->call('saveCharge')
            ->assertHasNoErrors()
            ->assertDontSee('Remito del 16/11/2026')
            ->assertSee('Remito del 17/11/2026')
            ->call('remit', $this->producer->id, '2026-11-17')
            ->assertSee('Ver remito PDF')
            ->assertSee('Remito del 18/11/2026');

        $sale = Sale::sole();
        $this->assertSame(['12500.00', '2026-11-17'], [$sale->total, $sale->created_at->toDateString()]);
        $this->assertSame('2026-11-17', $sale->saleItems->sole()->performed_on->toDateString());
        $this->assertSame(['Urgencia parto'], FeeCharge::pluck('description')->all());
    }

    public function test_the_screen_asks_before_going_over_the_credit_limit(): void
    {
        $this->producer->update(['credit_limit' => 5000]);
        $this->actingAs(User::factory()->admin()->create());
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo', 10000, CarbonImmutable::today());

        Livewire::test(Fees::class)
            ->call('remit', $this->producer->id, today()->toDateString())
            ->assertSee('supera el límite de crédito')
            ->call('remitOverLimit', $this->producer->id, today()->toDateString());

        $this->assertSame('10000.00', Sale::sole()->total);
    }

    public function test_the_remito_is_reviewed_with_the_resulting_balance_before_generating_it(): void
    {
        $this->producer->update(['balance' => 4000]);
        $this->actingAs(User::factory()->admin()->create());
        $this->fees()->addCharge($this->producer->id, $this->visit->id, 'Visita a campo', 10000, CarbonImmutable::today());

        $component = Livewire::test(Fees::class)
            ->call('reviewRemito', $this->producer->id, today()->toDateString())
            ->assertSee('Saldo con este remito')
            ->assertSee('$ 14.000,00');

        $this->assertSame(0, Sale::count());

        $component->call('remit', $this->producer->id, today()->toDateString())
            ->assertDontSee('Saldo con este remito')
            ->assertSee('Remito generado')
            ->call('closeRemito')
            ->assertDontSee('Remito generado');

        $this->assertSame('10000.00', Sale::sole()->total);
    }

    public function test_the_quantity_multiplies_the_unit_price_up_to_the_remito(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $palpation = Fee::factory()->create(['name' => 'Tacto rectal', 'price' => 300]);

        $component = Livewire::test(Fees::class)
            ->set('producerId', $this->producer->id)
            ->set('feeId', $palpation->id)
            ->set('quantity', '100')
            ->call('addCharge')
            ->assertHasNoErrors()
            ->assertSet('quantity', '1')
            ->assertSee('$ 30.000,00')
            ->call('editCharge', FeeCharge::sole()->id)
            ->assertSet('editQuantity', '100')
            ->set('editQuantity', '120')
            ->call('saveCharge')
            ->assertHasNoErrors()
            ->assertSee('120 × $ 300,00')
            ->assertSee('$ 36.000,00');

        // The new catalog price is the one of each head, pending or already in an unpaid remito.
        $this->fees()->updateFee($palpation, 'Tacto rectal', 400);
        $this->assertSame(['400.00', 48000.0], [FeeCharge::sole()->price, FeeCharge::sole()->subtotal()]);

        $component->call('remit', $this->producer->id, today()->toDateString());

        $sale = Sale::sole();
        $item = $sale->saleItems->sole();
        $this->assertSame([120, '400.00', '48000.00'], [$item->quantity, $item->unit_price, $item->subtotal]);
        $this->assertSame(['48000.00', '48000.00'], [$sale->total, $this->producer->fresh()->balance]);

        $line = app(AccountDocumentService::class)->remito($sale)['lines'][0];
        $this->assertEquals([120, 400, 48000], [$line['quantity'], $line['price'], $line['subtotal']]);

        $this->fees()->updateFee($palpation, 'Tacto rectal', 500);
        $this->assertSame('60000.00', $sale->fresh()->total);
        Livewire::test(DailyAudit::class)->assertSee('120 × Tacto rectal');
    }

    public function test_the_quantity_must_be_a_whole_number_from_one(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach (['', '0', '2,5', '-3'] as $quantity) {
            Livewire::test(Fees::class)
                ->set('producerId', $this->producer->id)
                ->set('feeId', $this->visit->id)
                ->set('quantity', $quantity)
                ->call('addCharge')
                ->assertHasErrors('quantity');
        }

        $this->assertSame(0, FeeCharge::count());
    }

    public function test_the_account_and_date_stay_to_load_the_next_honorario(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Fees::class)
            ->set('producerId', $this->producer->id)
            ->set('performedOn', '2026-11-16')
            ->set('feeId', $this->visit->id)
            ->call('unlinkFee')
            ->assertSet('description', 'Visita a campo')
            ->call('addCharge')
            ->assertHasNoErrors()
            ->assertDispatched('charge-added')
            ->assertSet('producerId', $this->producer->id)
            ->assertSet('performedOn', '2026-11-16')
            ->assertSet('description', '');

        $this->assertNull(FeeCharge::sole()->fee_id);
    }

    public function test_pending_honorarios_are_searched_by_account_ignoring_accents(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $other = Producer::factory()->create(['name' => 'El Ombú', 'business_name' => null]);
        $this->fees()->addCharge($this->producer->id, null, 'Castración 30 terneros', 15000, CarbonImmutable::today());
        $this->fees()->addCharge($other->id, null, 'Cesárea de urgencia', 90000, CarbonImmutable::today());

        Livewire::test(Fees::class)
            ->set('search', 'ombu')
            ->assertSee('Cesárea de urgencia')
            ->assertDontSee('Castración 30 terneros')
            ->set('search', 'nadie')
            ->assertSee('Ninguna cuenta con pendientes coincide');
    }

    public function test_the_catalog_is_edited_from_the_screen(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Fees::class)
            ->set('catalogName', 'Tacto rectal')
            ->set('catalogPrice', '300')
            ->call('saveCatalogFee')
            ->assertHasNoErrors()
            ->call('editCatalogFee', $this->visit->id)
            ->set('catalogPrice', '11.000')
            ->call('saveCatalogFee')
            ->assertHasNoErrors();

        $this->assertSame('300.00', Fee::where('name', 'Tacto rectal')->sole()->price);
        $this->assertSame('11000.00', $this->visit->fresh()->price);
    }
}
