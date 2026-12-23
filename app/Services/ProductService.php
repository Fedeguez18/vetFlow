<?php

namespace App\Services;

use App\Exceptions\CatalogException;
use App\Exceptions\StockException;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

class ProductService
{
    public function __construct(protected StockService $stock) {}

    /**
     * Create a product, record its first price and load the initial stock (as lots when it tracks expiry).
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array{lot_number: string, quantity: int, expiration_date: string}>  $lots
     */
    public function create(array $attributes, array $lots = [], int $initialStock = 0, ?int $userId = null): Product
    {
        return DB::transaction(function () use ($attributes, $lots, $initialStock, $userId) {
            $product = Product::create(['stock' => 0] + $attributes);

            $this->stock->recordPrice($product, $userId);

            if ($product->tracks_expiry) {
                foreach ($lots as $lot) {
                    $this->stock->restock(
                        $product,
                        (int) $lot['quantity'],
                        $lot['lot_number'],
                        $lot['expiration_date'],
                        $product->supplier_id,
                        'Stock inicial',
                        $userId,
                    );
                }
            } elseif ($initialStock > 0) {
                $this->stock->restock($product, $initialStock, supplierId: $product->supplier_id, reason: 'Stock inicial', userId: $userId);
            }

            return $product->fresh();
        });
    }

    /**
     * Update the product data (never the stock) and keep the price history when any price field changes.
     * Expiry tracking can only be switched while the product has no stock: the units already loaded
     * would otherwise stop being sellable (no lots) or lose their expiry control (lots ignored).
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws StockException
     */
    public function update(Product $product, array $attributes, ?int $userId = null): Product
    {
        unset($attributes['stock']);

        return DB::transaction(function () use ($product, $attributes, $userId) {
            if (array_key_exists('sold_by_weight', $attributes) && (bool) $attributes['sold_by_weight'] !== (bool) $product->sold_by_weight) {
                $stock = (int) Product::query()->whereKey($product->id)->lockForUpdate()->value('stock');

                if ($stock > 0) {
                    throw new StockException("No se puede cambiar la venta por peso de {$product->name} con stock cargado: "
                        .'el stock pasaría de unidades a gramos. Ajustá el stock a 0, cambiá la opción y volvé a ingresarlo.');
                }
            }

            if (array_key_exists('sold_by_unit', $attributes) && (bool) $attributes['sold_by_unit'] !== (bool) $product->sold_by_unit) {
                $stock = (int) Product::query()->whereKey($product->id)->lockForUpdate()->value('stock');

                if ($stock > 0) {
                    throw new StockException("No se puede cambiar la venta por unidad suelta de {$product->name} con stock cargado: "
                        .'el stock del suelto sale de las cajas cerradas. Ajustá el stock a 0 y cambiá la opción.');
                }
            }

            if (array_key_exists('tracks_expiry', $attributes) && (bool) $attributes['tracks_expiry'] !== (bool) $product->tracks_expiry) {
                $stock = (int) Product::query()->whereKey($product->id)->lockForUpdate()->value('stock');

                if ($stock > 0) {
                    throw new StockException("No se puede cambiar el control de vencimientos de {$product->name} con {$stock} unidades en stock. "
                        .'Ajustá el stock a 0, cambiá la opción y volvé a ingresar las unidades.');
                }
            }

            $product->fill($attributes);
            $priceChanged = $product->isDirty(['cost_price', 'markup_percent', 'vat_percent', 'price']);
            $product->save();

            if ($priceChanged) {
                $this->stock->recordPrice($product, $userId);
            }

            return $product;
        });
    }

    /**
     * Remove a product from the catalog. One that was never sold is deleted with its lots, movements,
     * price history and label; one that appears in sales gets a baja lógica instead, so remitos, tickets
     * and the cash audit keep pointing to it.
     *
     * @return bool true when the product was deleted, false when it was given a baja.
     *
     * @throws CatalogException when the product already has a baja and was sold, so there is nothing left to do.
     */
    public function delete(Product $product): bool
    {
        return DB::transaction(function () use ($product) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);

            if (! $product->saleItems()->exists()) {
                $product->delete();

                return true;
            }

            if (! $product->is_active) {
                throw new CatalogException("«{$product->name}» ya está dado de baja y figura en ventas, así que no se puede eliminar.");
            }

            $product->update(['is_active' => false]);

            return false;
        });
    }
}
