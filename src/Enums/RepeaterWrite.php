<?php

namespace Statikbe\FilamentSolaris\Enums;

/** What happens to the items a repeater already has when the AI fills it (specs 66 and 74). */
enum RepeaterWrite
{
    /** They stay, the new ones come after them. */
    case Append;

    /** They go. On a relationship repeater, saving the form then deletes their records. */
    case Replace;

    /** They stay, and the AI can change them. It can't add any, also when the prompt asks for it. */
    case Update;

    /** They stay, the AI can change them and add new ones after them. */
    case UpdateAndAppend;

    public function updates(): bool
    {
        return $this === self::Update || $this === self::UpdateAndAppend;
    }

    public function adds(): bool
    {
        return $this !== self::Update;
    }
}
