<?php

namespace Statikbe\FilamentSolaris\Commands;

use BackedEnum;
use Illuminate\Console\Command;
use Illuminate\Contracts\Support\Htmlable;
use Statikbe\FilamentSolaris\Enums\SolarisIcon;

/**
 * Lists every icon the package renders (spec 65), with its alias, default,
 * current value and where it appears; `--json` for tooling or an LLM
 * remapping the icons to another set.
 */
class ListIconsCommand extends Command
{
    protected $signature = 'solaris:icons
        {--json : Output as JSON, e.g. for an LLM remapping the icons to another set}';

    protected $description = 'List every icon Solaris renders with its alias, default, current value and description';

    public function handle(): int
    {
        $rows = array_map(fn (SolarisIcon $icon): array => [
            'case' => $icon->name,
            'value' => $icon->value,
            'alias' => $icon->alias(),
            'default' => $this->iconToString($icon->default()),
            'current' => $this->iconToString($icon->resolve()),
            'overridden' => $icon->isOverridden(),
            'description' => $icon->description(),
        ], SolarisIcon::cases());

        if ($this->option('json')) {
            $this->line((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->table(
            ['Alias', 'Default', 'Current', 'Overridden', 'Description'],
            array_map(fn (array $row): array => [
                $row['alias'],
                $row['default'],
                $row['current'],
                $row['overridden'] ? 'yes' : 'no',
                $row['description'],
            ], $rows),
        );

        return self::SUCCESS;
    }

    private function iconToString(string|BackedEnum|Htmlable $icon): string
    {
        return match (true) {
            $icon instanceof BackedEnum => class_basename($icon).'::'.$icon->name,
            $icon instanceof Htmlable => $icon->toHtml(),
            default => $icon,
        };
    }
}
