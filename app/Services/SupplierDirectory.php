<?php

namespace App\Services;

use App\Models\Supplier;
use App\Support\SupplierRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SupplierDirectory
{
    private ?array $batchIndex = null;

    /** Atomic import only: no per-row recovery or unrelated identity updates. */
    public function importBatch(callable $callback): mixed
    {
        return DB::transaction(function () use ($callback) {
            app(ApprovalWorkflowLock::class)->acquire();
            $this->batchIndex = $this->identityIndex();
            try {
                return $callback();
            } finally {
                $this->batchIndex = null;
            }
        }, 3);
    }

    /**
     * Active suppliers matching a name/INN fragment — one lookup for the draft
     * editor, the supply panel and the bot dialogs.
     *
     * @return \Illuminate\Support\Collection<int, Supplier>
     */
    public function search(?string $term, int $limit): \Illuminate\Support\Collection
    {
        $term = mb_strtolower(trim($term ?? ''));

        return Supplier::where('is_active', true)
            ->when($term !== '', fn ($query) => $query->search($term))
            ->orderBy('name')->orderBy('id')->limit($limit)->get(['id', 'name', 'inn']);
    }

    /** Reuse an unambiguous identity without silently rewriting its details. */
    public function resolve(array $attributes): Supplier
    {
        $attributes = SupplierRules::normalize($attributes);
        Validator::make($attributes, SupplierRules::text(), SupplierRules::messages())->validate();

        return DB::transaction(function () use ($attributes) {
            app(ApprovalWorkflowLock::class)->acquire();
            $name = SupplierRules::nameKey($attributes['name']);
            $inn = SupplierRules::innKey($attributes['inn'] ?? null);
            [$nameMatch, $innMatch] = $this->matchingSuppliers($name, $inn);
            $id = $nameMatch?->id;
            $innId = $innMatch?->id;
            if ($innId !== null && $innId !== $id) {
                throw ValidationException::withMessages(['inn' => SupplierRules::messages()['inn.unique']]);
            }
            if ($id === null) {
                return Supplier::create($attributes + ['is_active' => true]);
            }
            $supplier = Supplier::findOrFail($id);
            if ($inn !== '' && SupplierRules::innKey($supplier->inn) !== $inn) {
                throw ValidationException::withMessages(['inn' => __('suppliers.conflicting_inn', [], 'ru')]);
            }

            return $supplier;
        }, 3);
    }

    /** PDF extraction is a read-only proposal; a unique tax match may be an alias. */
    public function findForProposal(array $attributes): ?Supplier
    {
        $name = SupplierRules::nameKey($attributes['name'] ?? null);
        $inn = SupplierRules::innKey($attributes['inn'] ?? null);
        [$nameMatch, $innMatch] = $this->matchingSuppliers($name, $inn);
        $nameId = $nameMatch?->id;
        $innId = $innMatch?->id;
        if ($nameId !== null && $innId !== null && $nameId !== $innId) {
            throw ValidationException::withMessages(['inn' => SupplierRules::messages()['inn.unique']]);
        }
        $supplier = $innMatch ?? $nameMatch;
        if ($supplier === null) {
            return null;
        }
        if ($innId === null && $inn !== '' && SupplierRules::innKey($supplier->inn) !== $inn) {
            throw ValidationException::withMessages(['inn' => SupplierRules::messages()['inn.unique']]);
        }

        return $supplier;
    }

    private function matchingSuppliers(string $name, string $inn): array
    {
        $names = [];
        $inns = [];
        foreach (Supplier::query()->select(['id', 'name', 'inn'])->cursor() as $supplier) {
            if ($name !== '' && SupplierRules::nameKey($supplier->name) === $name) {
                $names[] = $supplier;
            }
            if ($inn !== '' && SupplierRules::innKey($supplier->inn) === $inn) {
                $inns[] = $supplier;
            }
            if (count($names) > 1 || count($inns) > 1) {
                throw ValidationException::withMessages(['name' => __('suppliers.ambiguous_identity', [], 'ru')]);
            }
        }

        return [$names[0] ?? null, $inns[0] ?? null];
    }

    /** Model guard: the caller holds the workflow lock through its actual write. */
    public function assertUnique(Supplier $supplier): void
    {
        $nameChanged = ! $supplier->exists || $supplier->isDirty('name');
        $innChanged = ! $supplier->exists || $supplier->isDirty('inn');
        if (! $nameChanged && ! $innChanged) {
            return;
        }
        $name = SupplierRules::nameKey($supplier->name);
        $inn = SupplierRules::innKey($supplier->inn);
        if (! $supplier->exists && $this->batchIndex !== null) {
            if (isset($this->batchIndex['names'][$name])) {
                throw ValidationException::withMessages(['name' => SupplierRules::messages()['name.unique']]);
            }
            if ($inn !== '' && isset($this->batchIndex['inns'][$inn])) {
                throw ValidationException::withMessages(['inn' => SupplierRules::messages()['inn.unique']]);
            }

            return;
        }
        foreach (Supplier::query()->when($supplier->exists, fn ($query) => $query->where('id', '!=', $supplier->id))->select(['name', 'inn'])->cursor() as $other) {
            if ($nameChanged && SupplierRules::nameKey($other->name) === $name) {
                throw ValidationException::withMessages(['name' => SupplierRules::messages()['name.unique']]);
            }
            if ($innChanged && $inn !== '' && SupplierRules::innKey($other->inn) === $inn) {
                throw ValidationException::withMessages(['inn' => SupplierRules::messages()['inn.unique']]);
            }
        }
    }

    /** Shared canonical keys, evaluated in PHP identically on SQLite and PostgreSQL. */
    public function identityIndex(): array
    {
        if ($this->batchIndex !== null) {
            return $this->batchIndex;
        }
        $names = [];
        $inns = [];
        foreach (Supplier::query()->select(['name', 'inn'])->cursor() as $supplier) {
            $names[SupplierRules::nameKey($supplier->name)] = true;
            $inn = SupplierRules::innKey($supplier->inn);
            if ($inn !== '') {
                $inns[$inn] = true;
            }
        }

        return ['names' => $names, 'inns' => $inns];
    }

    public function rememberSaved(Supplier $supplier): void
    {
        if ($this->batchIndex === null) {
            return;
        }
        $this->batchIndex['names'][SupplierRules::nameKey($supplier->name)] = true;
        $inn = SupplierRules::innKey($supplier->inn);
        if ($inn !== '') {
            $this->batchIndex['inns'][$inn] = true;
        }
    }
}
