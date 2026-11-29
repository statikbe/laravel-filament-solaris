<?php

namespace Statikbe\FilamentSolaris\Support;

use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Bridges Filament API renames across the supported version range, so call sites
 * stay version-agnostic.
 *
 * @internal
 */
final class FilamentCompat
{
    /**
     * A `$set` utility for the component that also searches inside child schemas
     * (e.g. a field nested in a Section/Grid next to the action's component).
     *
     * Filament 5.12 renamed `skipComponentsChildContainersWhileSearching()` to
     * `skipComponentsChildSchemasWhileSearching()` and deprecated the old name;
     * older versions only have the old one. Call whichever exists.
     */
    public static function setUtilitySearchingChildSchemas(Component $component): Set
    {
        $set = $component->makeSetUtility();

        // Always true against the installed (latest) Filament; false on versions before the rename.
        $method = method_exists($set, 'skipComponentsChildSchemasWhileSearching') // @phpstan-ignore function.alreadyNarrowedType
            ? 'skipComponentsChildSchemasWhileSearching'
            : 'skipComponentsChildContainersWhileSearching';

        return $set->{$method}(false);
    }
}
