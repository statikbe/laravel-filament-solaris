<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Statikbe\FilamentSolaris\Contracts\MetadataVocabulary;

enum AnnotationIconQuality: string implements HasColor, HasIcon, HasLabel, MetadataVocabulary
{
    case Good = 'good';

    public function promptDescription(): string
    {
        return 'good';
    }

    public function startsSelected(): bool
    {
        return true;
    }

    public function getLabel(): string
    {
        return 'Good one';
    }

    public function getColor(): string
    {
        return 'info';
    }

    public function getIcon(): string
    {
        return 'heroicon-o-check';
    }
}
