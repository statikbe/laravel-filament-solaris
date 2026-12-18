<?php

use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\HtmlString;
use Statikbe\FilamentSolaris\Enums\SolarisIcon;

/**
 * @return array<string, array<string, mixed>>
 */
function solarisIconRowsByAlias(): array
{
    Artisan::call('solaris:icons', ['--json' => true]);

    return collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))->keyBy('alias')->all();
}

it('lists icons in a table', function () {
    expect(Artisan::call('solaris:icons'))->toBe(0)
        ->and(Artisan::output())
        ->toContain('solaris::action.ai')
        ->toContain('Heroicon::OutlinedSparkles')
        ->toContain('solaris::review.tab.ready');
});

it('outputs json with every case and marks overrides', function () {
    FilamentIcon::register(['solaris::action.ai' => Heroicon::OutlinedBolt]);

    $rows = solarisIconRowsByAlias();

    expect($rows)->toHaveCount(count(SolarisIcon::cases()))
        ->and($rows['solaris::action.ai'])->toMatchArray([
            'case' => 'ActionAi',
            'value' => 'action.ai',
            'alias' => 'solaris::action.ai',
            'default' => 'Heroicon::OutlinedSparkles',
            'current' => 'Heroicon::OutlinedBolt',
            'overridden' => true,
        ])
        ->and($rows['solaris::action.ai']['description'])->not->toBe('')
        ->and($rows['solaris::action.dictation']['overridden'])->toBeFalse();
});

it('renders string defaults and Htmlable overrides as strings in json', function () {
    FilamentIcon::register(['solaris::review.tab.ready' => new HtmlString('<svg/>')]);

    $row = solarisIconRowsByAlias()['solaris::review.tab.ready'];

    expect($row['default'])->toBe('heroicon-o-check-circle')
        ->and($row['current'])->toBe('<svg/>');
});
