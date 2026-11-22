<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use BackedEnum;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Statikbe\FilamentSolaris\Contracts\MetadataVocabulary;

/**
 * Vocabulary whose icon is a `BackedEnum` (Heroicon), not a string.
 */
enum AnnotationEnumIconQuality: string implements HasIcon, HasLabel, MetadataVocabulary
{
    case Checked = 'checked';

    public function promptDescription(): string
    {
        return 'checked';
    }

    public function startsSelected(): bool
    {
        return true;
    }

    public function getLabel(): string
    {
        return 'Checked';
    }

    public function getIcon(): BackedEnum
    {
        return Heroicon::ShieldCheck;
    }
}
