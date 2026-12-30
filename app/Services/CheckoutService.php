<?php

namespace App\Services;

use App\Exceptions\CreditLimitException;
use App\Models\PosTerminal;
use App\Models\Producer;
use App\Models\Product;
use App\Models\Sale;
use App\Support\Pricing;
use App\Support\Quantity;
use Exception;
use Illuminate\Support\Facades\DB;

class CheckoutService
{
    public function __construct(
        protected StockService $stock,
        protected VoucherBlockService $vouchers,
    ) {}

    /**
     * Process a checkout: lock each product, validate stock, create the sale with its items,
     * discount stock (FEFO by lot) recording a "venta" movement and, for remitos, charge the
     * total to the producer's balance (any saldo a favor pays the remito right away). A remito
     * above the producer's credit limit needs "allow_over_limit". A sale from a POS terminal takes its number from the
     * terminal's own block (see VoucherBlockService).
     *
     * Quantities are units, or grams for products sold by weight (their price is per kg).
     * "fees" are honorarios lines: the work described at the mostrador and its price, without product nor stock.
     * From the honorarios module they also bring the catalog honorario they come from (fee_id, catalog_price)
     * and the date of the work (performed_on), and the remito takes the date chosen there ("sold_at").
     * A weight line may bring the "amount" the cashier typed ($1000 of loose food): it becomes the subtotal when
     * it matches the grams, so the ticket says exactly what the customer asked for.
     *
     * @param  array<int, array{product_id: int, quantity: int, amount?: float|int|string|null}>  $cartItems
     * @param  array{type: string, producer_id?: int|null, payment_method?: string|null, voucher_number?: string|null, pos_terminal?: PosTerminal|null, user_id?: int|null, cash_session_id?: int|null, allow_over_limit?: bool, sold_at?: \DateTimeInterface|null, fees?: list<array{description: string, amount: float|int|string, fee_id?: int|null, catalog_price?: float|int|string|null, performed_on?: string|null}>}  $checkoutData
     *
     * @throws CreditLimitException
     * @throws Exception
     */
    public function execute(array $cartItems, array $checkoutData): Sale
    {
        $type = $checkoutData['type'] ?? 'contado';
        $producerId = $checkoutData['producer_id'] ?? null;

        if (! in_array($type, ['contado', 'remito'], true)) {
            throw new Exception("Tipo de venta inválido: {$type}.");
        }

        if ($type === 'remito' && ! $producerId) {
            throw new Exception('Un remito requiere un productor.');
        }

        $quantities = $this->groupQuantities($cartItems);
        $amounts = $this->typedAmounts($cartItems);
        $fees = $this->feeItems($checkoutData['fees'] ?? []);

        if ($quantities === [] && $fees === []) {
            throw new Exception('El carrito está vacío.');
        }

        return DB::transaction(function () use ($quantities, $amounts, $fees, $type, $producerId, $checkoutData) {
            $producer = $type === 'remito'
                ? Producer::query()->lockForUpdate()->findOrFail($producerId)
                : null;

            if ($producer && ! $producer->is_active) {
                throw new Exception("La cuenta de {$producer->name} está dada de baja.");
            }

            $products = [];
            $items = [];
            $total = 0.0;

            foreach ($quantities as $productId => $qty) {
                $product = Product::query()->lockForUpdate()->find($productId);

                if (! $product || ! $product->is_active) {
                    throw new Exception("El producto #{$productId} no existe o está inactivo.");
                }

                $available = $product->sellableStock();

                if ($available < $qty) {
                    $expired = $product->expiredStock();

                    throw new Exception("Stock insuficiente para {$product->name}: disponible {$product->formatQuantity($available)}, solicitado {$product->formatQuantity($qty)}."
                        .($expired > 0 ? " Hay {$product->formatQuantity($expired)}".($product->sold_by_weight ? '' : ' unidades').' vencidas que no se pueden vender.' : ''));
                }

                $products[$productId] = $product;

                $subtotal = $this->lineSubtotal($product, $qty, $amounts[$productId] ?? null);
                $total += $subtotal;

                $items[] = [
                    'product_id' => $product->id,
                    'quantity' => $qty,
                    'sold_by_weight' => $product->sold_by_weight,
                    'unit_price' => $product->price,
                    'subtotal' => $subtotal,
                ];
            }

            foreach ($fees as $fee) {
                $total += $fee['subtotal'];
                $items[] = $fee;
            }

            $total = round($total, 2);

            if ($producer && $producer->exceedsCreditLimit($total) && ! ($checkoutData['allow_over_limit'] ?? false)) {
                throw new CreditLimitException('El remito de '.Pricing::moneyWithCents($total)." supera el límite de crédito de {$producer->name}: "
                    .'límite '.Pricing::moneyWithCents($producer->credit_limit).', '
                    .($producer->hasCreditBalance() ? 'saldo a favor '.Pricing::moneyWithCents(-$producer->balance) : 'saldo actual '.Pricing::moneyWithCents($producer->balance)).'.');
            }

            $paid = $type === 'contado' ? $total : $this->creditToApply($producer, $total);

            $sale = new Sale([
                'voucher_number' => $checkoutData['voucher_number'] ?? (isset($checkoutData['pos_terminal'])
                    ? $this->vouchers->take($checkoutData['pos_terminal'], $type)
                    : $this->reserveVoucherNumber($type)),
                'type' => $type,
                'payment_method' => $type === 'remito' ? 'cuenta_corriente' : ($checkoutData['payment_method'] ?? null),
                'producer_id' => $producerId,
                'total' => $total,
                'paid' => $paid,
                'user_id' => $checkoutData['user_id'] ?? null,
                'cash_session_id' => $checkoutData['cash_session_id'] ?? null,
                'status' => match (true) {
                    $paid >= $total => 'pagada',
                    $paid > 0 => 'parcial',
                    default => 'pendiente',
                },
            ]);

            if (isset($checkoutData['sold_at'])) {
                $sale->created_at = $checkoutData['sold_at'];
                $sale->updated_at = $checkoutData['sold_at'];
            }

            $sale->save();
            $sale->saleItems()->createMany($items);

            foreach ($products as $productId => $product) {
                $this->stock->consumeForSale($product, $quantities[$productId], $sale, $checkoutData['user_id'] ?? null);
            }

            $producer?->increment('balance', $total);

            return $sale->load('saleItems');
        });
    }

    /**
     * Saldo a favor of the producer that covers the new remito (paid in advance).
     */
    public function creditToApply(Producer $producer, float $total): float
    {
        $creditCents = max(0, -(int) round((float) $producer->balance * 100));

        return min((int) round($total * 100), $creditCents) / 100;
    }

    /**
     * Merge repeated products and validate quantities, sorted by product id so
     * concurrent checkouts acquire locks in the same order.
     *
     * @param  array<int, array{product_id: int, quantity: int}>  $cartItems
     * @return array<int, int>
     *
     * @throws Exception
     */
    protected function groupQuantities(array $cartItems): array
    {
        $quantities = [];

        foreach ($cartItems as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $qty = (int) ($item['quantity'] ?? 0);

            if ($productId <= 0 || $qty <= 0) {
                throw new Exception('Renglón de carrito inválido.');
            }

            $quantities[$productId] = ($quantities[$productId] ?? 0) + $qty;
        }

        ksort($quantities);

        return $quantities;
    }

    /**
     * Amounts typed for weight lines, by product. A product repeated in several lines keeps a typed amount
     * only when every one of its lines brings one.
     *
     * @param  array<int, array{product_id: int, quantity: int, amount?: float|int|string|null}>  $cartItems
     * @return array<int, float>
     */
    protected function typedAmounts(array $cartItems): array
    {
        $amounts = [];

        foreach ($cartItems as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $amount = isset($item['amount']) && is_numeric($item['amount']) ? round((float) $item['amount'], 2) : null;

            $amounts[$productId] = $amount === null || (array_key_exists($productId, $amounts) && $amounts[$productId] === null)
                ? null
                : ($amounts[$productId] ?? 0) + $amount;
        }

        return array_filter($amounts, fn (?float $amount) => $amount !== null);
    }

    /**
     * Subtotal of a product line: the typed amount of a weight line when it matches the grams, otherwise the
     * grams (or units) at the product price.
     *
     * @throws Exception
     */
    protected function lineSubtotal(Product $product, int $quantity, ?float $typedAmount): float
    {
        if ($typedAmount === null || ! $product->sold_by_weight) {
            return $product->lineTotal($quantity);
        }

        if ($typedAmount <= 0 || ! Quantity::amountMatchesGrams($typedAmount, (float) $product->price, $quantity)) {
            throw new Exception("El importe de {$product->name} no corresponde a {$product->formatQuantity($quantity)} a "
                .Pricing::money($product->price).' el kg. Volvé a cargar el peso o el importe.');
        }

        return $typedAmount;
    }

    /**
     * Validate the honorarios lines and turn them into sale items without product. The amount is the price
     * of each unit; without a quantity the line is one.
     *
     * @param  list<array{description?: mixed, amount?: mixed, quantity?: int, fee_id?: int|null, catalog_price?: mixed, performed_on?: string|null}>  $fees
     * @return list<array{product_id: null, description: string, fee_id: int|null, catalog_price: float|null, performed_on: string|null, quantity: int, sold_by_weight: bool, unit_price: float, subtotal: float}>
     *
     * @throws Exception
     */
    protected function feeItems(array $fees): array
    {
        return array_map(function (array $fee) {
            $description = trim((string) ($fee['description'] ?? ''));
            $amount = round((float) ($fee['amount'] ?? 0), 2);
            $quantity = (int) ($fee['quantity'] ?? 1);

            if ($description === '' || mb_strlen($description) > 255) {
                throw new Exception('Los honorarios necesitan una descripción (hasta 255 caracteres).');
            }

            if ($amount <= 0) {
                throw new Exception("El importe de los honorarios «{$description}» tiene que ser mayor a cero.");
            }

            if ($quantity < 1) {
                throw new Exception("La cantidad de los honorarios «{$description}» tiene que ser mayor a cero.");
            }

            return [
                'product_id' => null,
                'description' => $description,
                'fee_id' => $fee['fee_id'] ?? null,
                'catalog_price' => isset($fee['catalog_price']) ? round((float) $fee['catalog_price'], 2) : null,
                'performed_on' => $fee['performed_on'] ?? null,
                'quantity' => $quantity,
                'sold_by_weight' => false,
                'unit_price' => $amount,
                'subtotal' => round($quantity * $amount, 2),
            ];
        }, array_values($fees));
    }

    /**
     * Preview of the voucher number the next sale of the given type will get (C-00000001 / R-00000001).
     * Nothing is reserved: the number is assigned for real by reserveVoucherNumber() on checkout.
     */
    public function nextVoucherNumber(string $type): string
    {
        $prefix = $this->voucherPrefix($type);
        $last = (int) DB::table('voucher_sequences')->where('prefix', $prefix)->value('last_number');

        return $this->formatVoucher($prefix, $last + 1);
    }

    /**
     * Take the next correlative number of the type's own counter. It must run inside the checkout
     * transaction: the row lock serializes concurrent sales and a failed sale rolls the counter
     * back, so numbers never repeat nor skip. SaleFactory uses it too, so test data never takes a
     * number that a later checkout would assign again.
     */
    public function reserveVoucherNumber(string $type): string
    {
        $prefix = $this->voucherPrefix($type);

        DB::table('voucher_sequences')->insertOrIgnore(['prefix' => $prefix, 'last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $next = (int) DB::table('voucher_sequences')->where('prefix', $prefix)->lockForUpdate()->value('last_number') + 1;

        DB::table('voucher_sequences')->where('prefix', $prefix)->update(['last_number' => $next, 'updated_at' => now()]);

        return $this->formatVoucher($prefix, $next);
    }

    protected function voucherPrefix(string $type): string
    {
        return $type === 'remito' ? 'R' : 'C';
    }

    protected function formatVoucher(string $prefix, int $number): string
    {
        return sprintf('%s-%08d', $prefix, $number);
    }
}
