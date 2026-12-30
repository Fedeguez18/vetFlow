<?php

namespace App\Livewire\Erp;

use App\Exceptions\CreditLimitException;
use App\Exceptions\FeeException;
use App\Livewire\Concerns\RequiresAdmin;
use App\Livewire\Forms\ProductForm;
use App\Models\Fee;
use App\Models\FeeCharge;
use App\Models\Producer;
use App\Models\Sale;
use App\Services\FeeService;
use App\Support\Pricing;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Honorarios: load the veterinarian's work to each account with its date, review and change it grouped by
 * account and day, and send each day in its own remito, dated that day. The catalog keeps the usual work
 * and its price.
 */
#[Layout('layouts::erp')]
#[Title('Honorarios')]
class Fees extends Component
{
    use RequiresAdmin;

    public ?int $producerId = null;

    public ?int $feeId = null;

    public string $description = '';

    public string $quantity = '1';

    /**
     * Price of each unit.
     */
    public string $price = '';

    public string $performedOn = '';

    #[Locked]
    public ?int $editingChargeId = null;

    public string $editDescription = '';

    public string $editQuantity = '1';

    public string $editPrice = '';

    public string $editPerformedOn = '';

    /**
     * Credit limit warning of a remito to generate, by "producer id|date": generating it again goes over the limit.
     *
     * @var array<string, string>
     */
    public array $creditLimitWarnings = [];

    /**
     * Remito being reviewed before it is generated, by "producer id|date".
     */
    #[Locked]
    public ?string $reviewingKey = null;

    #[Locked]
    public ?int $lastSaleId = null;

    public string $search = '';

    #[Locked]
    public ?int $catalogFeeId = null;

    public string $catalogName = '';

    public string $catalogPrice = '';

    public function mount(): void
    {
        $this->performedOn = today()->toDateString();
    }

    /**
     * Choosing a catalog honorario fills its description and price, which can still be changed.
     */
    public function updatedFeeId(): void
    {
        $fee = $this->feeId ? Fee::find($this->feeId) : null;

        if ($fee) {
            $this->description = $fee->name;
            $this->price = ProductForm::plain($fee->price);
        }
    }

    /**
     * Turn the honorario being loaded into free text: it stops following the catalog price.
     */
    public function unlinkFee(): void
    {
        $this->feeId = null;
    }

    public function addCharge(FeeService $fees): void
    {
        $this->description = trim($this->description);

        $this->validate([
            'producerId' => ['required', Rule::exists('producers', 'id')->where('is_active', true)],
            'feeId' => ['nullable', Rule::exists('fees', 'id')],
            'description' => ['required', 'string', 'max:255'],
            'quantity' => ['required', 'integer', 'min:1', 'max:99999'],
            'price' => ['required'],
            'performedOn' => ['required', 'date', 'before_or_equal:today'],
        ], $this->messages());

        $price = Pricing::parse($this->price);

        if ($price === null || $price <= 0) {
            $this->addError('price', 'Ingresá un precio mayor a cero.');

            return;
        }

        try {
            $charge = $fees->addCharge($this->producerId, $this->feeId, $this->description, $price, CarbonImmutable::parse($this->performedOn), auth()->id(), (int) $this->quantity);
        } catch (FeeException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');

            return;
        }

        $this->reset('feeId', 'description', 'quantity', 'price', 'search');
        $this->resetValidation();
        $this->forgetGroups();
        $this->dispatch('charge-added', id: $charge->id);
        $this->dispatch('toast', message: 'Honorario agregado.');
    }

    public function editCharge(int $id): void
    {
        $charge = FeeCharge::findOrFail($id);

        $this->resetValidation();
        $this->editingChargeId = $charge->id;
        $this->editDescription = $charge->description;
        $this->editQuantity = (string) $charge->quantity;
        $this->editPrice = ProductForm::plain($charge->price);
        $this->editPerformedOn = $charge->performed_on->toDateString();
    }

    public function cancelEdit(): void
    {
        $this->reset('editingChargeId', 'editDescription', 'editQuantity', 'editPrice', 'editPerformedOn');
        $this->resetValidation(['editDescription', 'editQuantity', 'editPrice', 'editPerformedOn']);
    }

    public function saveCharge(FeeService $fees): void
    {
        $charge = FeeCharge::findOrFail($this->editingChargeId);
        $this->editDescription = trim($this->editDescription);

        $this->validate([
            'editDescription' => ['required', 'string', 'max:255'],
            'editQuantity' => ['required', 'integer', 'min:1', 'max:99999'],
            'editPrice' => ['required'],
            'editPerformedOn' => ['required', 'date', 'before_or_equal:today'],
        ], $this->messages());

        $price = Pricing::parse($this->editPrice);

        if ($price === null || $price <= 0) {
            $this->addError('editPrice', 'Ingresá un precio mayor a cero.');

            return;
        }

        try {
            $fees->updateCharge($charge, $this->editDescription, $price, CarbonImmutable::parse($this->editPerformedOn), (int) $this->editQuantity);
        } catch (FeeException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');

            return;
        }

        $this->creditLimitWarnings = [];
        $this->cancelEdit();
        $this->forgetGroups();
        $this->dispatch('toast', message: 'Honorario actualizado.');
    }

    public function deleteCharge(int $id, FeeService $fees): void
    {
        $charge = FeeCharge::findOrFail($id);
        $fees->deleteCharge($charge);

        if ($this->editingChargeId === $id) {
            $this->cancelEdit();
        }

        unset($this->creditLimitWarnings[$this->groupKey($charge->producer_id, $charge->performed_on->toDateString())]);
        $this->forgetGroups();
        $this->dispatch('toast', message: 'Honorario quitado.');
    }

    /**
     * Show what the remito carries and how the account ends up, before generating it.
     */
    public function reviewRemito(int $producerId, string $date): void
    {
        $this->lastSaleId = null;
        $this->reviewingKey = $this->groupKey($producerId, $date);
    }

    public function closeRemito(): void
    {
        $this->reset('reviewingKey', 'lastSaleId', 'creditLimitWarnings');
        unset($this->lastSale);
    }

    /**
     * Send the account's pending honorarios of one day in a remito dated that day. Over the credit limit,
     * the first try shows the warning and remitOverLimit() issues it anyway.
     */
    public function remit(int $producerId, string $date, FeeService $fees): void
    {
        $this->issueRemito($producerId, $date, $fees, false);
    }

    /**
     * Issue the remito after the credit limit warning was shown.
     */
    public function remitOverLimit(int $producerId, string $date, FeeService $fees): void
    {
        $this->issueRemito($producerId, $date, $fees, true);
    }

    protected function issueRemito(int $producerId, string $date, FeeService $fees, bool $overLimit): void
    {
        $key = $this->groupKey($producerId, $date);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return;
        }

        try {
            $sale = $fees->remit($producerId, CarbonImmutable::parse($date), auth()->id(), $overLimit && isset($this->creditLimitWarnings[$key]));
        } catch (CreditLimitException $e) {
            $this->creditLimitWarnings[$key] = $e->getMessage();
            $this->reviewingKey = $key;

            return;
        } catch (Exception $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');

            return;
        }

        unset($this->creditLimitWarnings[$key]);

        if ($this->editingChargeId && ! FeeCharge::whereKey($this->editingChargeId)->exists()) {
            $this->cancelEdit();
        }

        $this->reviewingKey = null;
        $this->lastSaleId = $sale->id;
        $this->forgetGroups();
    }

    public function saveCatalogFee(FeeService $fees): void
    {
        $this->catalogName = trim($this->catalogName);

        $this->validate([
            'catalogName' => ['required', 'string', 'max:255', Rule::unique('fees', 'name')->ignore($this->catalogFeeId)],
            'catalogPrice' => ['required'],
        ], $this->messages());

        $price = Pricing::parse($this->catalogPrice);

        if ($price === null || $price <= 0) {
            $this->addError('catalogPrice', 'Ingresá un precio mayor a cero.');

            return;
        }

        if ($this->catalogFeeId) {
            $updated = $fees->updateFee(Fee::findOrFail($this->catalogFeeId), $this->catalogName, $price, auth()->id());
            $message = 'Honorario actualizado.'.($updated > 0 ? " Se actualizaron {$updated} ".($updated === 1 ? 'remito impago' : 'remitos impagos').' al precio nuevo.' : '');
        } else {
            $fees->createFee($this->catalogName, $price);
            $message = 'Honorario agregado al catálogo.';
        }

        $this->cancelCatalogFee();
        unset($this->catalog);
        $this->forgetGroups();
        $this->dispatch('toast', message: $message);
    }

    public function editCatalogFee(int $id): void
    {
        $fee = Fee::findOrFail($id);

        $this->resetValidation(['catalogName', 'catalogPrice']);
        $this->catalogFeeId = $fee->id;
        $this->catalogName = $fee->name;
        $this->catalogPrice = ProductForm::plain($fee->price);
    }

    public function cancelCatalogFee(): void
    {
        $this->reset('catalogFeeId', 'catalogName', 'catalogPrice');
        $this->resetValidation(['catalogName', 'catalogPrice']);
    }

    public function deleteCatalogFee(int $id, FeeService $fees): void
    {
        $fee = Fee::findOrFail($id);
        $deleted = $fees->deleteFee($fee);

        if ($this->catalogFeeId === $id) {
            $this->cancelCatalogFee();
        }

        if ($this->feeId === $id) {
            $this->feeId = null;
        }

        unset($this->catalog);
        $this->dispatch('toast', message: $deleted ? 'Honorario eliminado del catálogo.' : "«{$fee->name}» se dio de baja: ya figura en remitos u honorarios cargados.");
    }

    /**
     * @return Collection<int, Producer>
     */
    #[Computed]
    public function producers(): Collection
    {
        return Producer::query()->active()->where('name', '!=', Producer::WALK_IN)->orderBy('name')->get(['id', 'name', 'business_name']);
    }

    /**
     * The whole catalog, active first.
     *
     * @return Collection<int, Fee>
     */
    #[Computed]
    public function catalog(): Collection
    {
        return Fee::query()->orderByDesc('is_active')->orderBy('name')->get();
    }

    /**
     * Pending honorarios grouped by account, and inside each account by day of work: each day is one remito.
     *
     * @return SupportCollection<int, array{producer: Producer, total: float, remitos: SupportCollection<int, array{key: string, date: CarbonImmutable, charges: Collection<int, FeeCharge>, total: float}>}>
     */
    #[Computed]
    public function groups(): SupportCollection
    {
        return FeeCharge::query()
            ->with('producer')
            ->orderBy('performed_on')
            ->orderBy('id')
            ->get()
            ->groupBy('producer_id')
            ->map(fn (Collection $charges) => [
                'producer' => $charges->first()->producer,
                'total' => $this->sum($charges),
                'remitos' => $charges->groupBy(fn (FeeCharge $charge) => $charge->performed_on->toDateString())
                    ->map(fn (Collection $day, string $date) => [
                        'key' => $this->groupKey($charges->first()->producer_id, $date),
                        'date' => CarbonImmutable::parse($date),
                        'charges' => $day,
                        'total' => $this->sum($day),
                    ])
                    ->values(),
            ])
            ->sortBy(fn (array $group) => mb_strtolower($group['producer']->name))
            ->values();
    }

    /**
     * Groups whose account matches the search, by name or business name, ignoring case and accents.
     *
     * @return SupportCollection<int, array{producer: Producer, total: float, remitos: SupportCollection<int, array{key: string, date: CarbonImmutable, charges: Collection<int, FeeCharge>, total: float}>}>
     */
    protected function visibleGroups(): SupportCollection
    {
        $term = Str::lower(Str::ascii(trim($this->search)));

        return $term === '' ? $this->groups : $this->groups->filter(
            fn (array $group) => str_contains(Str::lower(Str::ascii($group['producer']->name.' '.$group['producer']->business_name)), $term)
        );
    }

    /**
     * The remito being reviewed, with its account.
     *
     * @return array{producer: Producer, remito: array{key: string, date: CarbonImmutable, charges: Collection<int, FeeCharge>, total: float}}|null
     */
    protected function reviewing(): ?array
    {
        foreach ($this->reviewingKey ? $this->groups : [] as $group) {
            if ($remito = $group['remitos']->firstWhere('key', $this->reviewingKey)) {
                return ['producer' => $group['producer'], 'remito' => $remito];
            }
        }

        return null;
    }

    #[Computed]
    public function lastSale(): ?Sale
    {
        return $this->lastSaleId ? Sale::with('producer')->find($this->lastSaleId) : null;
    }

    public function render()
    {
        return view('livewire.erp.fees', ['visibleGroups' => $this->visibleGroups(), 'reviewing' => $this->reviewing()]);
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'producerId.required' => 'Elegí el productor / estancia.',
            'producerId.exists' => 'La cuenta no existe o está dada de baja.',
            'description.required' => 'Elegí un trabajo del catálogo o escribilo.',
            'description.max' => 'La descripción no puede superar los :max caracteres.',
            'quantity.*' => 'Poné una cantidad entera, desde 1.',
            'price.required' => 'Ingresá el precio.',
            'performedOn.required' => 'Elegí la fecha del trabajo.',
            'performedOn.date' => 'La fecha no es válida.',
            'performedOn.before_or_equal' => 'La fecha no puede ser posterior a hoy.',
            'editDescription.required' => 'Describí el trabajo.',
            'editDescription.max' => 'La descripción no puede superar los :max caracteres.',
            'editQuantity.*' => 'Poné una cantidad entera, desde 1.',
            'editPrice.required' => 'Ingresá el precio.',
            'editPerformedOn.required' => 'Elegí la fecha.',
            'editPerformedOn.date' => 'La fecha no es válida.',
            'editPerformedOn.before_or_equal' => 'La fecha no puede ser posterior a hoy.',
            'catalogName.required' => 'Ingresá la descripción del honorario.',
            'catalogName.max' => 'La descripción no puede superar los :max caracteres.',
            'catalogName.unique' => 'Ya hay un honorario con esa descripción en el catálogo.',
            'catalogPrice.required' => 'Ingresá el precio.',
        ];
    }

    protected function forgetGroups(): void
    {
        unset($this->groups, $this->lastSale);
    }

    protected function groupKey(int $producerId, string $date): string
    {
        return "{$producerId}|{$date}";
    }

    /**
     * @param  Collection<int, FeeCharge>  $charges
     */
    protected function sum(Collection $charges): float
    {
        return round($charges->sum(fn (FeeCharge $charge) => $charge->subtotal()), 2);
    }
}
