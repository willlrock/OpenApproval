<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    public const ADMINISTRATIVE = ['admin', 'superadmin'];

    public static function isAdministrative(?string $role): bool
    {
        return in_array($role, self::ADMINISTRATIVE, true);
    }

    protected $fillable = ['name'];

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<User, $this> */
    public function users(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(User::class);
    }
}
