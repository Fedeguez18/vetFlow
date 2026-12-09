<?php

namespace Tests\Feature;

use App\Livewire\Erp\DailyAudit;
use App\Livewire\Pos\AccountPayment;
use App\Livewire\Pos\PosDesk;
use App\Models\Payment;
use App\Models\Producer;
use App\Models\Sale;
use App\Models\User;
use App\Services\CashSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PosAccountPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected Producer $producer;

    protected Sale $older;

    protected Sale $newer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->producer = Producer::factory()->create(['name' => 'Estancia La Josefina', 'balance' => 3000]);
        $this->older = Sale::factory()->remito()->for($this->producer)->create(['total' => 1000, 'created_at' => now()->subDays(5)]);
        $this->newer = Sale::factory()->remito()->for($this->producer)->create(['total' => 2000, 'created_at' => now()->subDay()]);
    }

    public function test_the_desk_offers_the_payment_window_once_a_producer_is_chosen(): void
    {
        $this->openCashRegister();

        Livewire::test(PosDesk::class)
            ->assertDontSee('Registrar pago / entrega a cuenta')
            ->call('selectProducer', $this->producer->id)
            ->assertSee('Registrar pago / entrega a cuenta');
    }

    public function test_f8_opens_the_payment_window_for_the_chosen_producer(): void
    {
        $this->openCashRegister();

        Livewire::test(PosDesk::class)
            ->call('openAccountPayment')
            ->assertNotDispatched('open-account-payment')
            ->assertSet('alert', 'Elegí el productor / estancia para registrar el pago.')
            ->call('selectProducer', $this->producer->id)
            ->assertSeeHtml('x-on:keydown.f8.window.prevent')
            ->call('openAccountPayment')
            ->assertDispatched('open-account-payment', producerId: $this->producer->id);
    }

    public function test_a_payment_at_the_mostrador_settles_the_account_and_belongs_to_the_caja(): void
    {
        $seller = User::factory()->create(['name' => 'Agustin']);
        $cashSession = $this->openCashRegister($seller, 500);

        Livewire::test(AccountPayment::class)
            ->dispatch('open-account-payment', producerId: $this->producer->id)
            ->assertSet('showPaymentModal', true)
            ->assertSee('Registrar pago / entrega a cuenta')
            ->set('paymentAmount', '1.500,00')
            ->assertSet('balanceAfterPayment', 1500.0)
            ->set('paymentNotes', 'Entrega en mostrador')
            ->call('registerPayment')
            ->assertHasNoErrors()
            ->assertSet('showPaymentModal', false)
            ->assertSet('paymentSuccess.amount', 1500.0)
            ->assertSet('paymentSuccess.balance', 1500.0)
            ->assertDispatched('account-payment-registered')
            ->assertSee(route('pos.payment-receipt-pdf', Payment::sole()));

        $payment = Payment::sole();
        $this->assertSame(['1500.00', 'efectivo', 'Entrega en mostrador', $seller->id, $cashSession->id], [$payment->amount, $payment->payment_method, $payment->notes, $payment->user_id, $payment->cash_session_id]);
        $this->assertSame('1500.00', $this->producer->fresh()->balance);
        $this->assertSame(['pagada', 'parcial'], [$this->older->fresh()->status, $this->newer->fresh()->status]);
        $this->assertSame(2000.0, app(CashSessionService::class)->expectedCash($cashSession));
    }

    public function test_only_cash_payments_count_in_the_arqueo(): void
    {
        $cashSession = $this->openCashRegister(null, 500);

        Livewire::test(AccountPayment::class)
            ->dispatch('open-account-payment', producerId: $this->producer->id)
            ->set('paymentAmount', '800')
            ->set('paymentMethod', 'transferencia')
            ->call('registerPayment')
            ->assertHasNoErrors();

        $this->assertSame(500.0, app(CashSessionService::class)->expectedCash($cashSession));

        $this->actingAs(User::factory()->admin()->create());
        $row = Livewire::test(DailyAudit::class)->instance()->cashSessions->firstWhere(fn ($row) => $row['session']->is($cashSession));
        $this->assertSame(['transferencia' => 800.0], $row['payments']);
    }

    public function test_the_desk_refreshes_the_balance_after_a_payment(): void
    {
        $this->openCashRegister();

        $desk = Livewire::test(PosDesk::class)->call('selectProducer', $this->producer->id)->assertSee('$3.000');

        $this->producer->update(['balance' => 1000]);

        $desk->dispatch('account-payment-registered')->assertSee('$1.000');
    }

    public function test_without_an_unlocked_caja_the_window_takes_no_payment(): void
    {
        Livewire::test(AccountPayment::class)
            ->dispatch('open-account-payment', producerId: $this->producer->id)
            ->assertSet('showPaymentModal', false)
            ->set('producerId', $this->producer->id)
            ->set('paymentAmount', '1000')
            ->call('registerPayment')
            ->assertHasErrors('paymentAmount');

        $this->assertSame(0, Payment::count());
        $this->assertSame('3000.00', $this->producer->fresh()->balance);
    }

    public function test_the_mostrador_prints_only_the_receipts_of_its_own_caja(): void
    {
        $this->withoutVite();
        $cashSession = $this->openCashRegister();
        $own = Payment::factory()->for($this->producer)->create(['cash_session_id' => $cashSession->id]);
        $other = Payment::factory()->for($this->producer)->create(['cash_session_id' => null]);

        $this->get(route('pos.payment-receipt-pdf', $own))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('pos.payment-receipt-pdf', $other))->assertNotFound();
    }

    public function test_an_inactive_account_cannot_be_paid_at_the_mostrador(): void
    {
        $this->openCashRegister();
        $this->producer->update(['is_active' => false]);

        Livewire::test(AccountPayment::class)
            ->dispatch('open-account-payment', producerId: $this->producer->id)
            ->assertSet('showPaymentModal', false);
    }
}
