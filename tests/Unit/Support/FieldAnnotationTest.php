<?php

use Filament\Support\Icons\Heroicon;
use Statikbe\FilamentSolaris\Support\Metadata\FieldAnnotation;

it('round-trips through an array', function () {
    $a = new FieldAnnotation('success', 'Verbatim', 'heroicon-o-check', 'From the page');
    expect(FieldAnnotation::fromArray($a->toArray()))->toEqual($a);
});

it('round-trips a backed-enum icon', function () {
    $a = new FieldAnnotation('warning', 'Derived', Heroicon::ShieldCheck);
    expect(FieldAnnotation::fromArray($a->toArray())->icon)->toBe(Heroicon::ShieldCheck);
});

it('stores only Livewire-safe scalars', function () {
    $array = (new FieldAnnotation('gray', 'X', Heroicon::ShieldCheck))->toArray();
    array_walk_recursive($array, fn ($v) => expect($v === null || is_scalar($v))->toBeTrue());
});
