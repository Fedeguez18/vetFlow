@use('App\Support\Pricing')

@php
    $money = fn ($amount) => Pricing::moneyWithCents($amount);
    $producer = $this->selectedProducer;
@endphp

{{-- data-pos-modal: while a window is open the mostrador's scanner focus and F-keys stay out of the way. --}}
<div
    @if ($showPaymentModal || $paymentSuccess) data-pos-modal @endif
    x-on:keydown.escape.window="$wire.showPaymentModal ? $wire.closePaymentModal() : ($wire.paymentSuccess && $wire.closePaymentSuccess())"
>
    @include('livewire.partials.account-payment-success', ['receiptRoute' => 'pos.payment-receipt-pdf'])

    @include('livewire.partials.account-payment-modal')
</div>
