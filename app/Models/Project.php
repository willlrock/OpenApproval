<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    public static function nameIsTaken(string $name, ?int $except = null): bool
    {
        $key = self::normalizeName($name);

        return self::query()->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->select('name')->cursor()->contains(fn (Project $project) => self::normalizeName($project->name) === $key);
    }

    public static function normalizeName(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    protected $fillable = [
        'name',
        'company_name',
        'inn',
        'bank_account',
        'bank_mfo',
        'aliases',
        'is_active',
    ];

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<Department, $this> */
    public function departments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Department::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<ApprovalRequest, $this> */
    public function approvalRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ApprovalRequest::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<User, $this> */
    public function users(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }
}
