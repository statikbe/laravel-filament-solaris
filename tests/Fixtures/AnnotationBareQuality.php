<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Statikbe\FilamentSolaris\Contracts\MetadataVocabulary;

enum AnnotationBareQuality: string implements MetadataVocabulary
{
    case Plain = 'plain';

    public function promptDescription(): string
    {
        return 'plain';
    }

    public function startsSelected(): bool
    {
        return true;
    }
}
