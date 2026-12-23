<?php

namespace App\Livewire\Erp;

use App\Exceptions\CatalogException;
use App\Exceptions\StockException;
use App\Livewire\Concerns\RequiresAdmin;
use App\Models\Category;
use App\Models\Lot;
use App\Models\Product;
use App\Models\Sale;
use App\Services\ProductService;
use App\Services\StockService;
use App\Support\Pricing;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts::erp')]
#[Title('Inventario & Lotes')]
class InventoryCatalog extends Component
{
    use RequiresAdmin, WithPagination;

    public const PER_PAGE = 10;

    /**
     * Price percentages editable inline from the table.
     */
    public const INLINE_PERCENTS = [
        'markup_percent' => '% Remarque',
        'vat_percent' => '% IVA',
    ];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'rubro', except: null)]
    public ?int $categoryId = null;

    #[Url(as: 'orden', except: 'name')]
    public string $sort = 'name';

    public ?int $deletingProductId = null;

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'categoryId', 'sort'], true)) {
            $this->resetPage();
        }
    }

    public function setCategory(?int $categoryId): void
    {
        $this->categoryId = $categoryId;
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        $this->sort = array_key_exists($sort, Product::SORTS) ? $sort : 'name';
        $this->resetPage();
    }

    /**
     * Refresh after a product is created/edited or its stock changes in a child modal.
     */
    #[On('product-saved')]
    #[On('stock-updated')]
    public function refreshCatalog(): void
    {
        unset($this->kpis, $this->products, $this->categories);
    }

    /**
     * @return array{total: int, critical_stock: int, expiring_lots: int, critical_lots: int, cash_today: float}
     */
    #[Computed]
    public function kpis(): array
    {
        $activeLots = fn () => Lot::query()
            ->where('quantity', '>', 0)
            ->whereHas('product', fn (Builder $query) => $query->where('is_active', true));

        return [
            'total' => Product::where('is_active', true)->count(),
            'critical_stock' => Product::where('is_active', true)->where('sold_by_weight', false)->where('sold_by_unit', false)->where('stock', '<=', Product::CRITICAL_STOCK)->count(),
            'expiring_lots' => $activeLots()->whereBetween('expiration_date', [today(), today()->addDays(60)])->count(),
            'critical_lots' => $activeLots()->whereBetween('expiration_date', [today(), today()->addDays(29)])->count(),
            'cash_today' => round((float) Sale::query()
                ->where('type', 'contado')
                ->whereBetween('created_at', [today(), today()->endOfDay()])
                ->sum('total'), 2),
        ];
    }

    /**
     * Open a closed bag or box: one out, its kilos or units into the loose product.
     */
    public function openBag(int $productId, StockService $stock): void
    {
        $bag = Product::findOrFail($productId);

        try {
            ['bulk' => $movement] = $stock->openBag($bag, auth()->id());
        } catch (StockException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');

            return;
        }

        unset($this->products, $this->kpis);
        $this->dispatch('toast', message: "Se abrió una {$movement->product->containerName()} de {$bag->name}: +{$movement->product->formatLooseQuantity($movement->quantity)} en {$movement->product->name}.");
    }

    /**
     * The open bag or box of a loose product is empty: what the system still shows goes out as waste.
     */
    public function finishOpenBag(int $productId, StockService $stock): void
    {
        $loose = Product::findOrFail($productId);

        try {
            $movement = $stock->finishOpenBag($loose, auth()->id());
        } catch (StockException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');

            return;
        }

        unset($this->products);
        $this->dispatch('toast', message: ucfirst($loose->containerName())." de {$loose->name} terminada: {$loose->formatLooseQuantity(-$movement->quantity)} pasaron a merma.");
    }

    /**
     * Open the confirmation to delete a product.
     */
    public function confirmDelete(int $productId): void
    {
        $this->deletingProductId = $productId;
        unset($this->deletingProduct);
    }

    public function cancelDelete(): void
    {
        $this->deletingProductId = null;
    }

    /**
     * Depurar the catalog: a product never sold is deleted; one with sales gets a baja to keep the history.
     */
    public function deleteProduct(ProductService $products): void
    {
        $product = $this->deletingProduct;
        $this->deletingProductId = null;

        if (! $product) {
            return;
        }

        try {
            $deleted = $products->delete($product);
        } catch (CatalogException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');

            return;
        }

        unset($this->products, $this->kpis);
        $this->dispatch('toast', message: $deleted
            ? "Se eliminó {$product->name}."
            : "{$product->name} figura en ventas: se dio de baja para conservar el historial y ya no aparece en el POS.");
    }

    /**
     * The product waiting for the delete confirmation, with what is about to go away.
     */
    #[Computed]
    public function deletingProduct(): ?Product
    {
        return $this->deletingProductId
            ? Product::query()->withCount('lots')->withExists('saleItems')->find($this->deletingProductId)
            : null;
    }

    /**
     * Inline edit of the markup or VAT % from the table: keeps the cost, recalculates the final price
     * and records the price history. Returns the value to show in the input, or null when rejected.
     */
    public function updatePercent(int $productId, string $field, string $value, ProductService $products): ?string
    {
        if (! array_key_exists($field, self::INLINE_PERCENTS)) {
            return null;
        }

        $product = Product::findOrFail($productId);
        $percent = Pricing::parse($value);

        if ($percent === null || $percent < ($field === 'markup_percent' ? -100 : 0)) {
            $this->dispatch('toast', message: $field === 'markup_percent'
                ? 'El remarque tiene que ser un número mayor o igual a -100.'
                : 'El IVA tiene que ser un número mayor o igual a cero.', type: 'error');

            return null;
        }

        $percent = round($percent, 2);

        if ($percent === round((float) $product->{$field}, 2)) {
            return Pricing::percent($percent);
        }

        $markup = $field === 'markup_percent' ? $percent : (float) $product->markup_percent;
        $vat = $field === 'vat_percent' ? $percent : (float) $product->vat_percent;
        $price = Pricing::finalPrice((float) $product->cost_price, $markup, $vat);

        if ($price <= 0) {
            $this->dispatch('toast', message: 'El precio final tiene que ser mayor a cero.', type: 'error');

            return null;
        }

        $products->update($product, ['markup_percent' => $markup, 'vat_percent' => $vat, 'price' => $price], auth()->id());

        unset($this->products);
        $this->dispatch('toast', message: 'Se actualizó '.$product->name.': precio final '.Pricing::money($price).'.');

        return Pricing::percent($percent);
    }

    /**
     * Inline edit of the cost from the table (double click): keeps the markup and VAT, recalculates the
     * final price and records the price history. Returns the cost to show, or null when rejected.
     */
    public function updateCost(int $productId, string $value, ProductService $products): ?string
    {
        $product = Product::findOrFail($productId);
        $cost = Pricing::parse($value);

        if ($cost === null || $cost < 0) {
            $this->dispatch('toast', message: 'El costo tiene que ser un número mayor o igual a cero.', type: 'error');

            return null;
        }

        $cost = round($cost, 2);

        if ($cost === round((float) $product->cost_price, 2)) {
            return Pricing::money($cost);
        }

        $price = Pricing::finalPrice($cost, (float) $product->markup_percent, (float) $product->vat_percent);

        if ($price <= 0) {
            $this->dispatch('toast', message: 'El precio final tiene que ser mayor a cero.', type: 'error');

            return null;
        }

        $products->update($product, ['cost_price' => $cost, 'price' => $price], auth()->id());

        unset($this->products);
        $this->dispatch('toast', message: 'Se actualizó '.$product->name.': costo '.Pricing::money($cost).', precio final '.Pricing::money($price).'.');

        return Pricing::money($cost);
    }

    #[Computed]
    public function categories(): Collection
    {
        return Category::orderBy('id')->get();
    }

    #[Computed]
    public function products(): LengthAwarePaginator
    {
        $sort = array_key_exists($this->sort, Product::SORTS) ? $this->sort : 'name';

        return Product::query()
            ->with(['category', 'nextLot', 'bulkProduct:id,stock,sold_by_weight,sold_by_unit', 'bags'])
            ->withExists('saleItems')
            ->inventory($this->search, $this->categoryId, $sort)
            ->paginate(self::PER_PAGE);
    }

    public function render()
    {
        return view('livewire.erp.inventory-catalog');
    }
}
