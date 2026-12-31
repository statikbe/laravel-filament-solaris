<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;

/** A user that may access only the tenants a test lists by key. */
class TenantUser extends NotifiableUser implements HasTenants
{
    /** @var array<int, int> */
    public static array $tenants = [];

    /** @return array<int, Model> */
    public function getTenants(Panel $panel): array
    {
        return ReviewTeam::query()->findMany(self::$tenants)->all();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return in_array($tenant->getKey(), self::$tenants, true);
    }
}
