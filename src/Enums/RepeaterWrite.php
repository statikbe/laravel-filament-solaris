<?php

namespace Statikbe\FilamentSolaris\Enums;

/** What happens to the items a repeater already has when the AI fills it (spec 66). */
enum RepeaterWrite
{
    /** They stay, the new ones come after them. */
    case Append;

    /** They go. On a relationship repeater, saving the form then deletes their records. */
    case Replace;
}
