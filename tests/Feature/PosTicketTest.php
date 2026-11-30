<?php

namespace Tests\Feature;

use App\Livewire\Pos\PosDesk;
use App\Models\Producer;
use App\Models\Product;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PosTicketTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_printable_ticket_shows_the_last_remito(): void
    {
        $this->openCashRegister();
        $product = Product::factory()->create(['name' => 'Ivermectina 1% x 50 ml', 'is_active' => true, 'tracks_expiry' => false, 'stock' => 10, 'price' => 1500]);
        $producer = Producer::factory()->create(['name' => 'Estancia La Josefina', 'cuit' => '30-71234567-1']);

        $html = Livewire::test(PosDesk::class)
            ->assertDontSee('Firma y aclaración')
            ->call('addProduct', $product->id)
            ->call('setQuantity', $product->id, 2)
            ->call('selectProducer', $producer->id)
            ->set('paymentMethod', 'cuenta_corriente')
            ->call('confirm')
            ->assertDispatched('print-ticket')
            ->html();

        $ticket = $this->textOf(substr($html, strpos($html, 'x-ref="ticket"')));

        $this->assertStringContainsString('REMITO R-00000001 Fecha '.now()->format('d/m/Y'), $ticket);
        $this->assertStringContainsString('Productor Estancia La Josefina CUIT 30-71234567-1 Cobro Cuenta Corriente (A Remito)', $ticket);
        $this->assertStringContainsString('Ivermectina 1% x 50 ml 2 x $1.500 $3.000 TOTAL $3.000', $ticket);
        $this->assertStringContainsString('Firma y aclaración Comprobante no válido como factura', $ticket);
    }

    /**
     * Visible text of an HTML fragment, one space between elements.
     */
    protected function textOf(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<(div|span|hr|h1|br)/', ' <$1', $html))));
    }

    public function test_the_customer_picker_lists_producers_with_their_debt(): void
    {
        $this->openCashRegister();
        Producer::factory()->create(['name' => 'Estancia La Josefina', 'business_name' => 'La Josefina S.A.', 'balance' => 12500]);

        Livewire::test(PosDesk::class)
            ->assertSee('Consumidor Final')
            ->assertSee('Estancia La Josefina')
            ->assertSee('La Josefina S.A.')
            ->assertSee('$12.500');
    }

    public function test_a_cash_sale_without_the_amount_received_asks_for_it_before_charging(): void
    {
        $this->openCashRegister();
        $product = Product::factory()->create(['is_active' => true, 'tracks_expiry' => false, 'stock' => 10, 'price' => 1500]);

        $pos = Livewire::test(PosDesk::class)
            ->call('addProduct', $product->id)
            ->set('paymentMethod', 'efectivo')
            ->call('confirm')
            ->assertSet('showCashModal', true)
            ->assertSee('Cobro en efectivo')
            ->assertNotDispatched('print-ticket');

        $this->assertSame(0, Sale::count());

        $pos->set('received', '1000')
            ->call('confirm')
            ->assertSet('showCashModal', true)
            ->assertSee('Faltan $500.')
            ->assertNotDispatched('print-ticket');

        $pos->set('received', '2000')
            ->assertSee('$500')
            ->call('confirm')
            ->assertSet('showCashModal', false)
            ->assertSet('alert', 'Venta C-00000001 registrada. Cambio: $500.')
            ->assertDispatched('print-ticket');

        $this->assertSame(1, Sale::count());
    }

    public function test_the_cash_window_charges_the_exact_amount_or_closes_without_selling(): void
    {
        $this->openCashRegister();
        $product = Product::factory()->create(['is_active' => true, 'tracks_expiry' => false, 'stock' => 10, 'price' => 1500.5]);

        $pos = Livewire::test(PosDesk::class)
            ->call('addProduct', $product->id)
            ->call('confirm')
            ->call('closeCashModal')
            ->assertSet('showCashModal', false);

        $this->assertSame(0, Sale::count());

        $pos->call('confirm')
            ->call('confirmExactCash')
            ->assertSet('showCashModal', false)
            ->assertSet('alert', 'Venta C-00000001 registrada.')
            ->assertDispatched('print-ticket');

        $this->assertSame('1500.50', Sale::sole()->total);
    }
}
