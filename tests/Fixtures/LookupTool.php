<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class LookupTool implements Tool
{
    public function description(): Stringable|string
    {
        return 'Look something up.';
    }

    public function handle(Request $request): Stringable|string
    {
        return 'found';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
