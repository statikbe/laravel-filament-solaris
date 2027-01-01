<?php

namespace Statikbe\FilamentSolaris\Contracts;

use Livewire\Component as LivewireComponent;

/**
 * For a {@see ComponentFactory} whose field is more than one value to set, such
 * as a repeater: it writes the converted value itself. Without this, the value
 * becomes the field's state.
 */
interface WritesFieldState
{
    /** @param  mixed  $formValue  what the factory's toFormValue() returned */
    public function writeState(mixed $formValue, LivewireComponent $livewire): void;
}
