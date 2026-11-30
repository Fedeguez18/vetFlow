<?php

namespace Tests\Feature;

use App\Livewire\Erp\DailyAudit;
use App\Livewire\Pos\PosDesk;
use App\Models\Producer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AccountDocumentService;
use App\Services\CheckoutService;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PosFeesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_pos_charges_honorarios_with_the_described_work_and_without_stock(): void
    {
        $this->openCashRegister();
        $product = Product::factory()->create(['name' => 'Ivermectina 1%', 'is_active' => true, 'tracks_expiry' => false, 'stock' => 10, 'price' => 1500]);

        $html = Livewire::test(PosDesk::class)
            ->assertSee('Honorarios')
            ->call('openFeeModal')
            ->set('feeDescription', '  Vacunación aftosa 30 cabezas  ')
            ->set('feePrice', '45.000')
            ->call('addFee')
            ->assertHasNoErrors()
            ->assertSet('showFeeModal', false)
            ->assertSet('fees', [['description' => 'Vacunación aftosa 30 cabezas', 'price' => '45000']])
            ->call('addProduct', $product->id)
            ->assertSet('total', 46500.0)
            ->call('confirmExactCash')
            ->assertSet('fees', [])
            ->assertDispatched('print-ticket')
            ->html();

        $sale = Sale::sole();
        $fee = $sale->saleItems->firstWhere('product_id', null);

        $this->assertSame('46500.00', $sale->total);
        $this->assertSame('Vacunación aftosa 30 cabezas', $fee->description);
        $this->assertSame('45000.00', $fee->subtotal);
        $this->assertSame('Vacunación aftosa 30 cabezas', $fee->name());
        $this->assertSame(9, $product->fresh()->stock);
        $this->assertSame(1, StockMovement::count(), 'Los honorarios no mueven stock.');

        $ticket = substr($html, strpos($html, 'x-ref="ticket"'));
        $this->assertStringContainsString('Vacunación aftosa 30 cabezas', $ticket);
        $this->assertStringNotContainsString('Honorarios', $ticket);
    }

    public function test_a_ticket_with_only_honorarios_goes_to_the_producer_account(): void
    {
        $this->openCashRegister();
        $producer = Producer::factory()->create();

        Livewire::test(PosDesk::class)
            ->call('openFeeModal')
            ->set('feeDescription', 'Revisión de 12 vaquillonas')
            ->set('feePrice', '30000')
            ->call('addFee')
            ->call('openFeeModal')
            ->set('feeDescription', 'Visita al campo')
            ->set('feePrice', '15000')
            ->call('addFee')
            ->call('removeFee', 0)
            ->assertSet('fees', [['description' => 'Visita al campo', 'price' => '15000']])
            ->call('selectProducer', $producer->id)
            ->set('paymentMethod', 'cuenta_corriente')
            ->call('confirm')
            ->assertDispatched('print-ticket');

        $sale = Sale::sole();

        $this->assertSame('remito', $sale->type);
        $this->assertSame('15000.00', $producer->fresh()->balance);

        $remito = app(AccountDocumentService::class)->remito($sale);
        $this->assertSame(['HON', 'Visita al campo'], [$remito['lines'][0]['code'], $remito['lines'][0]['detail']]);
    }

    public function test_honorarios_need_a_description_and_a_price(): void
    {
        $this->openCashRegister();

        Livewire::test(PosDesk::class)
            ->call('openFeeModal')
            ->set('feeDescription', '   ')
            ->set('feePrice', '1000')
            ->call('addFee')
            ->assertHasErrors('feeDescription')
            ->set('feeDescription', 'Castración')
            ->set('feePrice', '0')
            ->call('addFee')
            ->assertHasErrors('feePrice')
            ->assertSet('showFeeModal', true)
            ->assertSet('fees', []);

        try {
            app(CheckoutService::class)->execute([], ['type' => 'contado', 'payment_method' => 'efectivo', 'fees' => [['description' => 'Castración', 'amount' => -5]]]);
            $this->fail('Unos honorarios sin importe tendrían que fallar.');
        } catch (Exception $e) {
            $this->assertSame('El importe de los honorarios «Castración» tiene que ser mayor a cero.', $e->getMessage());
        }

        $this->assertSame(0, Sale::count());
    }

    public function test_typing_honorarios_in_the_scanner_opens_the_window(): void
    {
        $this->openCashRegister();

        Livewire::test(PosDesk::class)
            ->call('addByCode', 'honor')
            ->assertSet('showFeeModal', true);
    }

    public function test_the_audit_lists_the_described_work(): void
    {
        $sale = app(CheckoutService::class)->execute([], ['type' => 'contado', 'payment_method' => 'efectivo', 'fees' => [['description' => 'Tacto 40 vacas', 'amount' => 80000]]]);
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(DailyAudit::class)
            ->assertSee($sale->voucher_number)
            ->assertSee('Tacto 40 vacas')
            ->assertDontSee('Honorarios')
            ->assertDontSee('1 × Tacto');
    }
}
