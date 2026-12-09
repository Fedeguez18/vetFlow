<?php

namespace App\Livewire\Pos;

use App\Exceptions\CashSessionException;
use App\Exceptions\CreditLimitException;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Producer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\CashSessionService;
use App\Services\CheckoutService;
use App\Services\PosTerminalService;
use App\Services\VoucherBlockService;
use App\Support\Pricing;
use App\Support\Quantity;
use Exception;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts::pos')]
#[Title('Mostrador POS')]
class PosDesk extends Component
{
    /**
     * Ways a sale can be paid at the mostrador. There is no posnet: everything that isn't cash or on account goes
     * through Mercado Pago. Sales with the older "qr" and "tarjeta" keep their label in CashAuditService::METHODS.
     */
    public const PAYMENT_METHODS = [
        'efectivo' => 'Efectivo',
        'mercado_pago' => 'Mercado Pago',
        'cuenta_corriente' => 'Cuenta Corriente (A Remito)',
    ];

    /**
     * Products shown in the catalog grid at once.
     */
    public const CATALOG_LIMIT = 60;

    public string $search = '';

    public ?int $categoryId = null;

    /**
     * Cart lines keyed by product id. Lines "by_weight" hold grams and a price per kg, plus the "amount" the
     * cashier typed when the customer asks for a sum of money instead of a weight ($1000 of loose food).
     *
     * @var array<int, array{product_id: int, name: string, barcode: ?string, price: string, stock: int, quantity: int, by_weight?: bool, amount?: ?string}>
     */
    public array $cart = [];

    /**
     * Honorarios lines of the ticket: the work described at the mostrador and its price, without stock.
     *
     * @var list<array{description: string, price: string}>
     */
    public array $fees = [];

    public bool $showFeeModal = false;

    public string $feeDescription = '';

    public string $feePrice = '';

    public ?int $producerId = null;

    public string $paymentMethod = 'efectivo';

    public string $received = '';

    public ?int $lastSaleId = null;

    public ?string $lastPaymentMethod = null;

    public ?string $alert = null;

    public string $alertType = 'error';

    /**
     * Set when the remito exceeds the producer's credit limit: the cashier has to confirm it.
     */
    public ?string $creditLimitWarning = null;

    /**
     * Bumped on every notification so the view can restart the auto-hide timer.
     */
    public int $alertId = 0;

    /**
     * Cash sale confirmed without the amount received: a window asks for it before charging.
     */
    public bool $showCashModal = false;

    public bool $showCloseModal = false;

    /**
     * Cash counted by the user when closing the caja (they don't see what is expected).
     */
    public string $declaredCash = '';

    /**
     * Without a caja unlocked in this browser the terminal stays locked asking for a code.
     */
    public function mount(CashSessionService $cashSessions)
    {
        if (! $this->cashSession) {
            return $this->redirectRoute('pos.lock');
        }

        $cashSessions->recordActivity($this->cashSession);
    }

    /**
     * Every interaction with the mostrador counts as activity of the caja. If it closed for being
     * idle (or someone closed it from another browser), the mostrador goes back to the lock.
     */
    public function hydrate(CashSessionService $cashSessions): void
    {
        if (! $this->cashSession) {
            $this->redirectRoute('pos.lock');

            return;
        }

        $cashSessions->recordActivity($this->cashSession);
    }

    #[On('close-cash-register')]
    public function openCloseModal(): void
    {
        $this->reset('declaredCash');
        $this->resetValidation();
        $this->showCloseModal = true;
    }

    public function closeCloseModal(): void
    {
        $this->showCloseModal = false;
    }

    /**
     * Close the caja with the counted cash: it goes to administración and the terminal locks.
     */
    public function closeCashRegister(CashSessionService $cashSessions, PosTerminalService $terminals)
    {
        $cashSession = $this->cashSession;

        if (! $cashSession) {
            return $this->redirectRoute('pos.lock');
        }

        $amount = Pricing::parse($this->declaredCash);

        if ($amount === null) {
            $this->addError('declaredCash', 'Ingresá el efectivo que contaste (0 si no hay).');

            return null;
        }

        try {
            $cashSessions->close($cashSession, $amount);
        } catch (CashSessionException $e) {
            $this->addError('declaredCash', $e->getMessage());

            return null;
        }

        $terminals->lock();
        session()->flash('status', "Caja de {$cashSession->user->name} cerrada y enviada a administración.");

        return $this->redirectRoute('pos.lock');
    }

    /**
     * Handle the Enter key from the search input or the USB barcode scanner.
     */
    public function addByCode(string $code): void
    {
        $code = trim($code);

        if ($code === '') {
            return;
        }

        $product = Product::query()
            ->with('category')
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('barcode', $code)->orWhere('sku', strtoupper($code)))
            ->first();

        if (! $product && mb_strlen($code) >= 4 && str_starts_with(mb_strtolower(SaleItem::FEE_NAME), mb_strtolower($code))) {
            $this->search = '';
            $this->openFeeModal();

            return;
        }

        if (! $product) {
            $matches = $this->searchQuery($code)->with('category')->limit(2)->get();

            if ($matches->count() !== 1) {
                $this->search = $code;
                $this->categoryId = null;
                $this->dispatch('scan-restore', code: $code);
                $this->notify($matches->isEmpty()
                    ? "No se encontró ningún producto para «{$code}»."
                    : 'Hay varias coincidencias: elegí el producto en la grilla.');

                return;
            }

            $product = $matches->first();
        }

        if ($this->addToCart($product)) {
            $this->search = '';
            $this->notify("Escaneado: {$code} — {$product->name} añadido al ticket.", 'success');
        }
    }

    /**
     * Add a product picked from the catalog grid.
     */
    public function addProduct(int $productId): void
    {
        $product = Product::query()->with('category')->where('is_active', true)->find($productId);

        if (! $product) {
            $this->notify('El producto no existe o está inactivo.');

            return;
        }

        if ($this->addToCart($product)) {
            $this->notify("{$product->name} añadido al ticket.", 'success');
        }
    }

    public function setQuantity(int $productId, mixed $quantity): void
    {
        if (! isset($this->cart[$productId])) {
            return;
        }

        $quantity = max(1, (int) $quantity);
        $stock = $this->cart[$productId]['stock'];

        if ($quantity > $stock) {
            $quantity = max(1, $stock);
            $this->notify("Stock insuficiente de {$this->cart[$productId]['name']}: disponible "
                .Quantity::format($stock, $this->cart[$productId]['by_weight'] ?? false).'.');
        }

        $this->cart[$productId]['quantity'] = $quantity;
        $this->cart[$productId]['amount'] = null;
        $this->creditLimitWarning = null;
    }

    /**
     * Weight of a loose food line typed in kg off the scale: "1,250" (or "1.250") is 1250 g.
     */
    public function setWeight(int $productId, mixed $kilos): void
    {
        if (! isset($this->cart[$productId])) {
            return;
        }

        $grams = Quantity::gramsFromWeighedKilos($kilos);

        if ($grams === null || $grams <= 0) {
            $this->notify('Ingresá el peso en kg, por ejemplo 1,250.');

            return;
        }

        $this->setQuantity($productId, $grams);
    }

    /**
     * Final price of a loose food line: the customer asks for "$1000 de alimento" and the grams follow from
     * the price per kg. An empty field goes back to charging the weight.
     */
    public function setAmount(int $productId, mixed $amount): void
    {
        $line = $this->cart[$productId] ?? null;

        if (! $line || ! ($line['by_weight'] ?? false)) {
            return;
        }

        if (trim((string) $amount) === '') {
            $this->cart[$productId]['amount'] = null;

            return;
        }

        $value = Pricing::parse($amount);
        $value = $value === null ? null : round($value, 2);
        $grams = $value === null ? 0 : Quantity::gramsForAmount($value, (float) $line['price']);

        if ($value === null || $value <= 0 || $grams <= 0) {
            $this->notify('Ingresá un importe mayor a cero.');

            return;
        }

        if ($grams > $line['stock']) {
            $this->notify("Stock insuficiente de {$line['name']}: ".Pricing::money($value).' son '
                .Quantity::format($grams, true).' y hay '.Quantity::format($line['stock'], true).'.');

            return;
        }

        $this->cart[$productId]['quantity'] = $grams;
        $this->cart[$productId]['amount'] = (string) $value;
        $this->creditLimitWarning = null;
    }

    public function removeItem(int $productId): void
    {
        unset($this->cart[$productId]);
        $this->creditLimitWarning = null;
    }

    public function openFeeModal(): void
    {
        $this->reset('feeDescription', 'feePrice');
        $this->resetValidation();
        $this->showFeeModal = true;
    }

    public function closeFeeModal(): void
    {
        $this->showFeeModal = false;
        $this->dispatch('focus-scan');
    }

    /**
     * Add a honorarios line with the work described ("Vacunación aftosa 30 cabezas") and its price.
     */
    public function addFee(): void
    {
        $this->feeDescription = trim($this->feeDescription);
        $price = Pricing::parse($this->feePrice);

        $this->validate([
            'feeDescription' => ['required', 'string', 'max:255'],
        ], [
            'feeDescription.required' => 'Describí el trabajo (por ejemplo: «Vacunación aftosa 30 cabezas»).',
            'feeDescription.max' => 'La descripción no puede superar los 255 caracteres.',
        ]);

        if ($price === null || $price <= 0) {
            $this->addError('feePrice', 'Ingresá un importe mayor a cero.');

            return;
        }

        $this->fees[] = ['description' => $this->feeDescription, 'price' => (string) round($price, 2)];
        $this->showFeeModal = false;
        $this->creditLimitWarning = null;
        $this->notify(SaleItem::FEE_NAME.' añadidos al ticket.', 'success');
        $this->dispatch('focus-scan');
    }

    public function removeFee(int $index): void
    {
        unset($this->fees[$index]);
        $this->fees = array_values($this->fees);
        $this->creditLimitWarning = null;
    }

    /**
     * "Registrar pago / entrega a cuenta" (F8) for the producer chosen in the ticket.
     */
    public function openAccountPayment(): void
    {
        if (! $this->selectedProducer) {
            $this->notify('Elegí el productor / estancia para registrar el pago.');

            return;
        }

        $this->dispatch('open-account-payment', producerId: $this->selectedProducer->id);
    }

    /**
     * A payment was registered in the "Registrar pago" window: the balances shown are refreshed.
     */
    #[On('account-payment-registered')]
    public function refreshBalances(): void
    {
        unset($this->producers, $this->selectedProducer);
    }

    public function selectProducer(?int $producerId): void
    {
        $this->producerId = $producerId;
        $this->creditLimitWarning = null;
        $this->dispatch('focus-scan');
    }

    public function updatedPaymentMethod(): void
    {
        $this->creditLimitWarning = null;
        $this->showCashModal = false;
    }

    public function closeCashModal(): void
    {
        $this->showCashModal = false;
        $this->dispatch('focus-scan');
    }

    /**
     * "Monto justo" in the cash window: the customer paid exactly the total, no change.
     */
    public function confirmExactCash(CheckoutService $checkout): void
    {
        $this->received = number_format($this->total, 2, ',', '.');
        $this->confirm($checkout);
    }

    public function clearCart(): void
    {
        $this->reset('cart', 'fees', 'producerId', 'paymentMethod', 'received', 'search', 'alert', 'creditLimitWarning', 'showCashModal');
        $this->dispatch('focus-scan');
    }

    /**
     * Confirm the sale through the checkout service and trigger the ticket print. A remito above
     * the credit limit first shows the warning and goes through only with $overLimit confirmed.
     */
    public function confirm(CheckoutService $checkout, bool $overLimit = false): void
    {
        $cashSession = $this->cashSession;

        if (! $cashSession) {
            $this->redirectRoute('pos.lock');

            return;
        }

        if ($this->cart === [] && $this->fees === []) {
            $this->notify('El ticket está vacío.');

            return;
        }

        if (! array_key_exists($this->paymentMethod, self::PAYMENT_METHODS)) {
            $this->notify('Elegí un medio de cobro.');

            return;
        }

        $onAccount = $this->paymentMethod === 'cuenta_corriente';

        if ($onAccount && ! $this->producerId) {
            $this->notify('Para vender a remito tenés que elegir el productor / estancia.');

            return;
        }

        $change = null;

        if ($this->paymentMethod === 'efectivo') {
            if (trim($this->received) === '') {
                $this->showCashModal = true;

                return;
            }

            if ($this->receivedAmount === null || $this->receivedAmount < $this->total) {
                $this->notify('El monto recibido es menor al total.');

                return;
            }

            $change = $this->change;
        }

        $cartItems = array_values(array_map(fn (array $line) => [
            'product_id' => $line['product_id'],
            'quantity' => $line['quantity'],
            'amount' => $line['amount'] ?? null,
        ], $this->cart));

        try {
            $sale = $checkout->execute($cartItems, [
                'type' => $onAccount ? 'remito' : 'contado',
                'producer_id' => $this->producerId,
                'payment_method' => $this->paymentMethod,
                'pos_terminal' => $cashSession->posTerminal,
                'user_id' => $cashSession->user_id,
                'cash_session_id' => $cashSession->id,
                'allow_over_limit' => $overLimit && $this->creditLimitWarning !== null,
                'fees' => array_map(fn (array $fee) => ['description' => $fee['description'], 'amount' => (float) $fee['price']], $this->fees),
            ]);
        } catch (CreditLimitException $e) {
            $this->creditLimitWarning = $e->getMessage();
            unset($this->producers);

            return;
        } catch (Exception $e) {
            $this->notify($e->getMessage());

            return;
        }

        $this->lastSaleId = $sale->id;
        $this->lastPaymentMethod = $this->paymentMethod;
        $this->reset('cart', 'fees', 'producerId', 'paymentMethod', 'received', 'search', 'creditLimitWarning', 'showCashModal');
        unset($this->lastSale, $this->producers, $this->catalog, $this->nextVoucher);

        $this->notify("Venta {$sale->voucher_number} registrada.".($change ? ' Cambio: '.Pricing::money($change).'.' : ''), 'success');
        $this->dispatch('print-ticket', voucher: $sale->voucher_number);
        // The browser's copy for working without internet learns the number is used and refreshes the stock.
        $this->dispatch('pos-sale-registered', voucher: $sale->voucher_number);
    }

    /**
     * Categories with active products, for the filter chips.
     *
     * @return Collection<int, Category>
     */
    #[Computed]
    public function categories(): Collection
    {
        return Category::query()
            ->whereHas('products', fn ($query) => $query->where('is_active', true))
            ->orderBy('id')
            ->get(['id', 'name']);
    }

    #[Computed]
    public function catalog(): Collection
    {
        return $this->catalogQuery()->with(['category', 'nextLot'])->withSellableStock()->orderBy('name')->limit(self::CATALOG_LIMIT)->get();
    }

    #[Computed]
    public function catalogCount(): int
    {
        return $this->catalogQuery()->count();
    }

    #[Computed]
    public function producers(): Collection
    {
        return Producer::query()
            ->active()
            ->where('name', '!=', Producer::WALK_IN)
            ->orderBy('name')
            ->get(['id', 'name', 'business_name', 'cuit', 'balance', 'credit_limit']);
    }

    /**
     * The remito being built would take the selected producer above their credit limit.
     */
    #[Computed]
    public function exceedsCreditLimit(): bool
    {
        return $this->paymentMethod === 'cuenta_corriente'
            && $this->selectedProducer?->exceedsCreditLimit($this->total) === true;
    }

    #[Computed]
    public function selectedProducer(): ?Producer
    {
        return $this->producerId ? $this->producers->firstWhere('id', $this->producerId) : null;
    }

    /**
     * Voucher number the next sale will get (preview, assigned for real on checkout).
     */
    #[Computed]
    public function nextVoucher(): string
    {
        $type = $this->paymentMethod === 'cuenta_corriente' ? 'remito' : 'contado';
        $terminal = $this->cashSession?->posTerminal;

        return $terminal
            ? app(VoucherBlockService::class)->peek($terminal, $type)
            : app(CheckoutService::class)->nextVoucherNumber($type);
    }

    #[Computed]
    public function total(): float
    {
        return round(array_sum(array_map(
            fn (array $line) => isset($line['amount'])
                ? (float) $line['amount']
                : Quantity::lineTotal((float) $line['price'], $line['quantity'], $line['by_weight'] ?? false),
            $this->cart,
        )) + array_sum(array_map(fn (array $fee) => (float) $fee['price'], $this->fees)), 2);
    }

    /**
     * Cash handed over by the customer, accepting "1500.50", "1.500,50" and "25.000".
     */
    #[Computed]
    public function receivedAmount(): ?float
    {
        $amount = Pricing::parse($this->received);

        return $amount === null ? null : round($amount, 2);
    }

    #[Computed]
    public function change(): ?float
    {
        $received = $this->receivedAmount;

        return $received !== null && $received >= $this->total ? round($received - $this->total, 2) : null;
    }

    /**
     * The caja open on this terminal and unlocked in this browser: its user is the one selling.
     */
    #[Computed]
    public function cashSession(): ?CashSession
    {
        return app(PosTerminalService::class)->unlockedCashSession();
    }

    #[Computed]
    public function lastSale(): ?Sale
    {
        return $this->lastSaleId
            ? Sale::with(['saleItems.product', 'producer'])->find($this->lastSaleId)
            : null;
    }

    public function render()
    {
        return view('livewire.pos.pos-desk', [
            'methods' => self::PAYMENT_METHODS,
        ]);
    }

    /**
     * Units add one at a time. Products sold by weight enter once, with 1 kg (or what is left), and the
     * grams field gets the focus so the cashier types the weight.
     */
    protected function addToCart(Product $product): bool
    {
        $current = $this->cart[$product->id]['quantity'] ?? 0;
        $available = $product->sellableStock();
        $byWeight = $product->sold_by_weight;

        if ($byWeight && $current > 0) {
            $this->dispatch('focus-weight', productId: $product->id);

            return true;
        }

        if ($current + 1 > $available) {
            $expired = $product->expiredStock();

            $this->notify($available === 0 && $expired > 0
                ? "No se puede vender {$product->name}: las {$expired} unidades en stock están vencidas."
                : "Sin stock suficiente de {$product->name} (disponible {$product->formatQuantity($available)}).");

            return false;
        }

        $this->cart[$product->id] = [
            'product_id' => $product->id,
            'name' => $product->name,
            'barcode' => $product->barcode,
            'price' => (string) $product->price,
            'stock' => $available,
            'quantity' => $byWeight ? min(Quantity::GRAMS_PER_KG, $available) : $current + 1,
            'by_weight' => $byWeight,
            'amount' => null,
        ];

        $this->creditLimitWarning = null;
        $this->dispatch($byWeight ? 'focus-weight' : 'focus-scan', productId: $product->id);

        return true;
    }

    protected function catalogQuery()
    {
        return $this->searchQuery(trim($this->search))
            ->when($this->categoryId, fn ($query) => $query->where('category_id', $this->categoryId));
    }

    protected function searchQuery(string $term)
    {
        return Product::query()
            ->where('is_active', true)
            ->when($term !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('name', "%{$term}%")
                ->orWhereLike('barcode', "{$term}%")
                ->orWhereLike('sku', "{$term}%")));
    }

    protected function notify(string $message, string $type = 'error'): void
    {
        $this->alert = $message;
        $this->alertType = $type;
        $this->alertId++;
    }
}
