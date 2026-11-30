<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    public function save(array $options = [])
    {
        // Do not retry a mutable model after rollback; outer service retries
        // rebuild instances before inserting again.
        return $this->getConnection()->transaction(function () use ($options) {
            app(\App\Services\ApprovalWorkflowLock::class)->acquire();
            $data = $this->exists ? $this->getDirty() : $this->getAttributes() + ['name' => null];
            $normalized = \App\Support\SupplierRules::normalize($data);
            foreach (array_intersect_key($normalized, array_flip(['name', 'inn'])) as $field => $value) {
                $this->setAttribute($field, $value);
            }
            $data = $this->exists ? $this->getDirty() : $this->getAttributes() + ['name' => null];
            $rules = array_intersect_key(\App\Support\SupplierRules::text(), $data);
            \Illuminate\Support\Facades\Validator::make($data, $rules, \App\Support\SupplierRules::messages())->validate();
            $directory = app(\App\Services\SupplierDirectory::class);
            $directory->assertUnique($this);

            $saved = parent::save($options);
            if ($saved) {
                $directory->rememberSaved($this);
            }

            return $saved;
        });
    }

    protected $fillable = ['name', 'inn', 'description', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<ApprovalRequest, $this> */
    public function approvalRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ApprovalRequest::class);
    }

    public function scopeSearch(\Illuminate\Database\Eloquent\Builder $query, string $term): void
    {
        $name = static::foldedNameSql();
        /** @var \Illuminate\Database\Connection $connection */
        $connection = $query->getConnection();
        $inn = \App\Support\SupplierIdentitySql::expression($connection, true);
        $query->where(fn ($query) => $query
            ->whereRaw($name.' LIKE ?', ['%'.\App\Support\SupplierRules::nameKey($term).'%'])
            ->orWhereRaw($inn.' LIKE ?', ['%'.\App\Support\SupplierRules::innKey($term).'%']));
    }

    public static function foldedNameSql(): string
    {
        return \App\Support\SupplierIdentitySql::expression((new self)->getConnection());
    }
}
