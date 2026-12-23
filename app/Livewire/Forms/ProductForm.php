<?php

namespace App\Livewire\Forms;

use App\Models\Product;
use App\Support\Pricing;
use App\Support\Quantity;
use Illuminate\Validation\Rule;
use Livewire\Form;

/**
 * Product create/edit form: validation rules (the Livewire counterpart of a Form Request) and the
 * bidirectional price calculation.
 */
class ProductForm extends Form
{
    public ?Product $product = null;

    public string $barcode = '';

    public string $sku = '';

    public string $name = '';

    public string $description = '';

    public ?int $category_id = null;

    public ?int $supplier_id = null;

    public string $cost_price = '';

    public string $markup_percent = '';

    public string $vat_percent = '21';

    public string $price = '';

    public bool $round = false;

    public int $round_to = 10;

    public bool $tracks_expiry = false;

    /**
     * Loose product: price per kg, the POS asks for grams, and it is sold from its closed bags (no stock of its own).
     */
    public bool $sold_by_weight = false;

    /**
     * Loose product sold by unit: price per unit, sold from its closed boxes (no stock of its own).
     */
    public bool $sold_by_unit = false;

    /**
     * Closed bag or box: the loose product it goes into when opened, and its net kilos or its units.
     */
    public ?int $bulk_product_id = null;

    public string $bag_weight = '';

    public string $units_per_box = '';

    public string $initial_stock = '0';

    public string $min_stock = '0';

    public bool $is_active = true;

    /**
     * Initial lots when creating a product that tracks expiry.
     *
     * @var array<int, array{lot_number: string, quantity: string, expiration_date: string}>
     */
    public array $lots = [];

    public function setProduct(Product $product): void
    {
        $this->product = $product;
        $this->barcode = (string) $product->barcode;
        $this->sku = (string) $product->sku;
        $this->name = $product->name;
        $this->description = (string) $product->description;
        $this->category_id = $product->category_id;
        $this->supplier_id = $product->supplier_id;
        $this->cost_price = self::plain($product->cost_price);
        $this->markup_percent = self::plain($product->markup_percent);
        $this->vat_percent = self::plain($product->vat_percent);
        $this->price = self::plain($product->price);
        $this->tracks_expiry = $product->tracks_expiry;
        $this->sold_by_weight = $product->sold_by_weight;
        $this->sold_by_unit = $product->sold_by_unit;
        $this->bulk_product_id = $product->bulk_product_id;
        $this->bag_weight = $product->bag_weight_grams ? Quantity::kilos($product->bag_weight_grams) : '';
        $this->units_per_box = (string) $product->units_per_box;
        $this->min_stock = (string) $product->min_stock;
        $this->is_active = $product->is_active;
        $this->lots = [];
    }

    public function isEditing(): bool
    {
        return $this->product !== null;
    }

    public function isLoose(): bool
    {
        return $this->sold_by_weight || $this->sold_by_unit;
    }

    /**
     * Loose products have no stock, lots nor closed bag or box of their own.
     */
    public function clearContainerFields(): void
    {
        $this->tracks_expiry = false;
        $this->bulk_product_id = null;
        $this->bag_weight = '';
        $this->units_per_box = '';
    }

    /**
     * The chosen loose product is sold by unit, so this is a closed box (and not a bag).
     */
    protected function opensByUnit(): bool
    {
        return ! $this->isLoose() && $this->bulk_product_id !== null
            && Product::query()->whereKey($this->bulk_product_id)->where('sold_by_unit', true)->exists();
    }

    /**
     * final = cost × (1 + markup/100) × (1 + vat/100), with the optional rounding.
     */
    public function recalculatePrice(): void
    {
        $cost = Pricing::parse($this->cost_price);
        $markup = Pricing::parse($this->markup_percent);
        $vat = Pricing::parse($this->vat_percent);

        if ($cost === null || $markup === null || $vat === null) {
            return;
        }

        $final = Pricing::finalPrice($cost, $markup, $vat, $this->round ? $this->round_to : 0);
        $this->price = self::plain($final);

        if ($this->round) {
            $this->recalculateMarkup();
        }
    }

    /**
     * The final price was typed by hand: keep cost and VAT, derive the markup.
     */
    public function recalculateMarkup(): void
    {
        $cost = Pricing::parse($this->cost_price);
        $vat = Pricing::parse($this->vat_percent);
        $final = Pricing::parse($this->price);

        if ($cost === null || $vat === null || $final === null) {
            return;
        }

        $markup = Pricing::markupFromFinal($cost, $vat, $final);

        if ($markup !== null) {
            $this->markup_percent = self::plain($markup);
        }
    }

    public function addLot(): void
    {
        $this->lots[] = ['lot_number' => '', 'quantity' => '', 'expiration_date' => ''];
    }

    public function removeLot(int $index): void
    {
        unset($this->lots[$index]);
        $this->lots = array_values($this->lots);
    }

    public function lotsTotal(): int
    {
        return array_sum(array_map(fn ($lot) => max(0, (int) $lot['quantity']), $this->lots));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = ! $this->isEditing();
        $opensByUnit = $this->opensByUnit();

        return [
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('products', 'barcode')->ignore($this->product?->id)],
            'sku' => ['required', 'string', 'max:40', Rule::unique('products', 'sku')->ignore($this->product?->id)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            // Suppliers given a baja can't be assigned, but a product can keep the one it already has.
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where(fn ($query) => $query
                ->where('is_active', true)
                ->when($this->product?->supplier_id, fn ($query, $current) => $query->orWhere('id', $current)))],
            'cost_price' => ['required', 'numeric', 'min:0'],
            // A negative markup is allowed: the final price below cost only triggers a warning.
            'markup_percent' => ['required', 'numeric', 'min:-100'],
            'vat_percent' => ['required', 'numeric', 'min:0'],
            'price' => ['required', 'numeric', 'gt:0'],
            // Loose products come out of opened bags or boxes: they have no lots of their own.
            'tracks_expiry' => ['boolean', $this->isLoose() ? 'declined' : 'nullable'],
            'sold_by_weight' => ['boolean'],
            'sold_by_unit' => ['boolean', $this->sold_by_weight ? 'declined' : 'nullable'],
            'bulk_product_id' => $this->isLoose() ? ['nullable'] : ['nullable', 'integer', Rule::exists('products', 'id')
                ->where(fn ($query) => $query->where('sold_by_weight', true)->orWhere('sold_by_unit', true))
                ->whereNot('id', $this->product?->id)],
            'units_per_box' => $opensByUnit ? ['required', 'integer', 'min:1', 'max:100000'] : ['nullable'],
            'bag_weight' => ! $this->isLoose() && $this->bulk_product_id && ! $opensByUnit ? ['required', 'numeric', 'gt:0', 'max:1000'] : ['nullable'],
            'min_stock' => $this->isLoose() ? ['nullable'] : ['required', 'integer', 'min:0'],
            'is_active' => ['boolean'],
            'initial_stock' => $creating && ! $this->tracks_expiry && ! $this->isLoose() ? ['required', 'integer', 'min:0'] : ['nullable'],
            'lots' => ['array'],
            'lots.*.lot_number' => $creating && $this->tracks_expiry ? ['required', 'string', 'max:60', 'distinct:ignore_case'] : ['nullable'],
            'lots.*.quantity' => $creating && $this->tracks_expiry ? ['required', 'integer', 'min:1'] : ['nullable'],
            'lots.*.expiration_date' => $creating && $this->tracks_expiry ? ['required', 'date'] : ['nullable'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'barcode.unique' => 'Ya existe un artículo con ese código de barras.',
            'sku.unique' => 'Ya existe un artículo con ese código.',
            'sku.required' => 'El código es obligatorio.',
            'category_id.required' => 'Elegí el rubro.',
            'supplier_id.exists' => 'Ese proveedor está dado de baja.',
            'tracks_expiry.declined' => 'Un artículo suelto no maneja lotes: los lotes van en la bolsa o caja cerrada.',
            'bulk_product_id.exists' => 'Elegí un artículo que se venda suelto.',
            'sold_by_unit.declined' => 'Elegí una sola forma de venta suelta: por peso o por unidad.',
            'units_per_box.required' => 'Indicá cuántas unidades trae la caja.',
            'units_per_box.min' => 'Tiene que ser mayor a cero.',
            'units_per_box.max' => 'No puede superar las 100.000 unidades.',
            'bag_weight.required' => 'Indicá cuántos kilos trae la bolsa.',
            'bag_weight.gt' => 'Tiene que ser mayor a cero.',
            'bag_weight.max' => 'No puede superar los 1000 kg.',
            'price.required' => 'El precio es obligatorio.',
            'price.gt' => 'El precio tiene que ser mayor a cero.',
            'name.required' => 'El nombre es obligatorio.',
            '*.required' => 'Obligatorio.',
            '*.numeric' => 'Tiene que ser un número.',
            '*.integer' => 'Tiene que ser un número entero.',
            '*.min' => 'No puede ser negativo.',
            'markup_percent.min' => 'El remarque no puede ser menor a -100%.',
            'lots.*.lot_number.required' => 'Número de lote obligatorio.',
            'lots.*.lot_number.distinct' => 'Lote repetido.',
            'lots.*.quantity.required' => 'Cantidad obligatoria.',
            'lots.*.quantity.min' => 'Mayor a cero.',
            'lots.*.expiration_date.required' => 'Vencimiento obligatorio.',
            'lots.*.expiration_date.date' => 'Fecha inválida.',
        ];
    }

    /**
     * Turn the typed amounts ("1.500,50") into plain numbers before validating.
     */
    public function normalize(): void
    {
        foreach (['cost_price', 'markup_percent', 'vat_percent', 'price', 'bag_weight'] as $field) {
            $value = Pricing::parse($this->{$field});
            $this->{$field} = $value === null ? trim($this->{$field}) : self::plain($value);
        }

        $this->units_per_box = trim($this->units_per_box);

        if ($this->isLoose()) {
            // Loose products have no stock of their own: it is taken from their closed bags or boxes.
            $this->initial_stock = '0';
            $this->min_stock = '0';
            $this->clearContainerFields();
        }

        $this->barcode = trim($this->barcode);
        $this->sku = strtoupper(trim($this->sku));
    }

    /**
     * Validated product attributes.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        $opensByUnit = $this->opensByUnit();

        return [
            'barcode' => $this->barcode !== '' ? $this->barcode : null,
            'sku' => $this->sku !== '' ? $this->sku : null,
            'name' => trim($this->name),
            'description' => trim($this->description) ?: null,
            'category_id' => $this->category_id,
            'supplier_id' => $this->supplier_id,
            'cost_price' => round((float) $this->cost_price, 2),
            'markup_percent' => round((float) $this->markup_percent, 2),
            'vat_percent' => round((float) $this->vat_percent, 2),
            'price' => round((float) $this->price, 2),
            'tracks_expiry' => $this->tracks_expiry,
            'sold_by_weight' => $this->sold_by_weight,
            'sold_by_unit' => $this->sold_by_unit,
            'bulk_product_id' => $this->isLoose() ? null : $this->bulk_product_id,
            'units_per_box' => $opensByUnit ? (int) $this->units_per_box : null,
            'bag_weight_grams' => ! $this->isLoose() && $this->bulk_product_id && ! $opensByUnit ? Quantity::gramsFromKilos($this->bag_weight) : null,
            'min_stock' => $this->isLoose() ? 0 : (int) $this->min_stock,
            'is_active' => $this->is_active,
        ];
    }

    /**
     * Initial stock to load on create; loose products start empty and are filled by opening their bags or boxes.
     */
    public function initialStockQuantity(): int
    {
        return $this->isLoose() ? 0 : (int) $this->initial_stock;
    }

    /**
     * Number without thousands separators and without trailing zeros: 18200, 10.5.
     */
    public static function plain(mixed $value): string
    {
        $value = round((float) $value, 2);

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
