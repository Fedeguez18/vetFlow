<?php

namespace App\Livewire\Pos;

use App\Livewire\Concerns\RegistersAccountPayments;
use App\Models\CashSession;
use App\Models\Payment;
use App\Models\Producer;
use App\Services\PaymentAllocationService;
use App\Services\PaymentService;
use App\Services\PosTerminalService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * "Registrar pago / entrega a cuenta" at the mostrador: the same window as in administración. The payment
 * goes to the producer's account (it settles their remitos and shows in Cuentas corrientes) and belongs to
 * the caja open here, in the name of its user: a cash payment is money in this caja's drawer.
 */
class AccountPayment extends Component
{
    use RegistersAccountPayments {
        registerPayment as protected registerAccountPayment;
    }

    public ?int $producerId = null;

    #[On('open-account-payment')]
    public function open(int $producerId): void
    {
        if (! $this->cashSession) {
            return;
        }

        $this->producerId = $producerId;
        $this->paymentSuccess = null;
        unset($this->selectedProducer);

        $this->openPaymentModal();
    }

    /**
     * Only with a caja unlocked in this browser: a locked or closed mostrador takes no money.
     */
    public function registerPayment(PaymentService $payments, PaymentAllocationService $allocations): void
    {
        if (! $this->cashSession) {
            $this->addError('paymentAmount', 'La caja está cerrada: abrila para registrar el pago.');

            return;
        }

        $this->registerAccountPayment($payments, $allocations);
    }

    /**
     * Back to the scanner once the windows close.
     */
    public function closePaymentModal(): void
    {
        $this->showPaymentModal = false;
        $this->resetValidation();
        $this->dispatch('focus-scan');
    }

    public function closePaymentSuccess(): void
    {
        $this->paymentSuccess = null;
        $this->dispatch('focus-scan');
    }

    #[Computed]
    public function selectedProducer(): ?Producer
    {
        return $this->producerId
            ? Producer::query()->where('name', '!=', Producer::WALK_IN)->find($this->producerId)
            : null;
    }

    #[Computed]
    public function cashSession(): ?CashSession
    {
        return app(PosTerminalService::class)->unlockedCashSession();
    }

    public function render()
    {
        return view('livewire.pos.account-payment', [
            'methods' => Payment::METHODS,
        ]);
    }

    protected function afterPaymentRegistered(): void
    {
        unset($this->selectedProducer);
        $this->dispatch('account-payment-registered');
    }

    protected function paymentUserId(): ?int
    {
        return $this->cashSession?->user_id;
    }

    protected function paymentCashSessionId(): ?int
    {
        return $this->cashSession?->id;
    }
}
