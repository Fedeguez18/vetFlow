<?php

namespace App\Livewire\Concerns;

use App\Exceptions\PaymentException;
use App\Models\Payment;
use App\Models\Producer;
use App\Services\PaymentAllocationService;
use App\Services\PaymentService;
use App\Support\Pricing;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

/**
 * The "Registrar pago / entrega a cuenta" window, the same in administración and at the mostrador: the amount,
 * the method and a note go through PaymentService, so the payment settles the producer's remitos and shows in
 * the account like any other. The component gives the producer ($producerId and selectedProducer) and may
 * tie the payment to its caja and user.
 */
trait RegistersAccountPayments
{
    public bool $showPaymentModal = false;

    public string $paymentAmount = '';

    public string $paymentMethod = 'efectivo';

    public string $paymentNotes = '';

    /**
     * Payment just registered, shown in the success modal with its receipt.
     *
     * @var array{id: int, voucher: string, amount: float, method: string, balance: float, allocations: array<int, array{voucher: string, applied: float, pending: float}>, unapplied: float}|null
     */
    public ?array $paymentSuccess = null;

    public function openPaymentModal(): void
    {
        if (! $this->selectedProducer?->is_active) {
            return;
        }

        $this->beforeOpeningPayment();
        $this->reset('paymentAmount', 'paymentMethod', 'paymentNotes');
        $this->resetValidation();
        $this->showPaymentModal = true;
    }

    public function closePaymentModal(): void
    {
        $this->showPaymentModal = false;
        $this->resetValidation();
    }

    public function fillFullBalance(): void
    {
        $this->paymentAmount = number_format(max(0, (float) $this->selectedProducer?->balance), 2, '.', '');
    }

    public function registerPayment(PaymentService $payments, PaymentAllocationService $allocations): void
    {
        if (! $this->producerId) {
            return;
        }

        $amount = Pricing::parse($this->paymentAmount);
        $this->paymentAmount = $amount === null ? trim($this->paymentAmount) : (string) $amount;

        $this->validate([
            'paymentAmount' => ['required', 'numeric', 'min:0.01'],
            'paymentMethod' => ['required', Rule::in(array_keys(Payment::METHODS))],
            'paymentNotes' => ['nullable', 'string', 'max:500'],
        ], [
            'paymentAmount.required' => 'Ingresá el monto.',
            'paymentAmount.numeric' => 'El monto tiene que ser un número.',
            'paymentAmount.min' => 'El monto tiene que ser mayor a cero.',
            'paymentMethod.*' => 'Elegí un medio de pago válido.',
            'paymentNotes.max' => 'La nota no puede superar los 500 caracteres.',
        ]);

        try {
            $payment = $payments->register(
                $this->producerId,
                (float) $this->paymentAmount,
                $this->paymentMethod,
                $this->paymentNotes,
                $this->paymentUserId(),
                $this->paymentCashSessionId(),
            );
        } catch (PaymentException $e) {
            $this->addError('paymentAmount', $e->getMessage());

            return;
        }

        $this->showPaymentModal = false;
        $this->reset('paymentAmount', 'paymentMethod', 'paymentNotes');
        $this->afterPaymentRegistered();

        $receipt = $allocations->forPayment($payment);

        $this->paymentSuccess = [
            'id' => $payment->id,
            'voucher' => $payment->voucher_number,
            'amount' => (float) $payment->amount,
            'method' => Payment::methodLabel($payment->payment_method),
            'balance' => (float) $this->selectedProducer->balance,
            'allocations' => $receipt['allocations']->map(fn (array $allocation) => [
                'voucher' => $allocation['sale']->voucher_number,
                'applied' => $allocation['applied'],
                'pending' => $allocation['pending'],
            ])->all(),
            'unapplied' => $receipt['unapplied'],
        ];
    }

    public function closePaymentSuccess(): void
    {
        $this->paymentSuccess = null;
    }

    /**
     * Balance preview shown in the payment modal while the amount is typed (negative = saldo a favor).
     */
    #[Computed]
    public function balanceAfterPayment(): ?float
    {
        $amount = Pricing::parse($this->paymentAmount);

        if (! $this->selectedProducer || $amount === null) {
            return null;
        }

        return round((float) $this->selectedProducer->balance - $amount, 2);
    }

    /**
     * Close whatever else the component has open before the payment window shows.
     */
    protected function beforeOpeningPayment(): void {}

    /**
     * Refresh what the component shows of the account (balance, remitos) once the payment is in.
     */
    protected function afterPaymentRegistered(): void {}

    protected function paymentUserId(): ?int
    {
        return auth()->id();
    }

    /**
     * The caja the payment is taken in, when there is one.
     */
    protected function paymentCashSessionId(): ?int
    {
        return null;
    }

    /**
     * @return Producer|null the account being paid
     */
    abstract public function selectedProducer(): ?Producer;
}
