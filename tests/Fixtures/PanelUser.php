<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;

/** A user that may access only the panels a test lists. */
class PanelUser extends NotifiableUser implements FilamentUser
{
    /** @var array<int, string> */
    public static array $panels = [];

    public function canAccessPanel(Panel $panel): bool
    {
        return in_array($panel->getId(), self::$panels, true);
    }
}
