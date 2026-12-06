<?php

namespace Statikbe\FilamentSolaris\Support\Batch;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The Filament tenant a staged run belongs to (spec 60), as
 * `['type' => morph class, 'key' => string key]` or null for none. Recorded
 * at staging — in the run's encrypted config, with a plain copy in
 * `meta.review.tenant` for queries — and compared with the current one
 * wherever the run is reviewed in the UI.
 */
final class StagedRunTenant
{
    /**
     * The current tenant: Filament's tenant on a panel with tenancy (or outside
     * any panel), none on a panel without tenancy.
     *
     * @return array{type: string, key: string}|null
     */
    public static function current(): ?array
    {
        if (! class_exists(Filament::class)) {
            return null;
        }

        $panel = Filament::getCurrentPanel();

        if ($panel !== null && ! $panel->hasTenancy()) {
            return null;
        }

        $tenant = Filament::getTenant();

        return $tenant === null ? null : self::describe($tenant);
    }

    /** @return array{type: string, key: string} */
    public static function describe(Model $tenant): array
    {
        return ['type' => $tenant->getMorphClass(), 'key' => (string) $tenant->getKey()];
    }

    /**
     * The tenant model a description names, or null when it no longer exists.
     *
     * @param  array{type: string, key: string}  $tenant
     */
    public static function resolve(array $tenant): ?Model
    {
        $class = Relation::getMorphedModel($tenant['type']) ?? $tenant['type'];

        if (! is_subclass_of($class, Model::class)) {
            return null;
        }

        return $class::query()->find($tenant['key']);
    }

    /**
     * A stored description in its canonical shape, or null.
     *
     * @return array{type: string, key: string}|null
     */
    public static function normalize(mixed $tenant): ?array
    {
        if (! is_array($tenant) || ! is_string($tenant['type'] ?? null) || ! is_scalar($tenant['key'] ?? null)) {
            return null;
        }

        return ['type' => $tenant['type'], 'key' => (string) $tenant['key']];
    }
}
