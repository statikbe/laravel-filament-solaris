<?php

namespace Statikbe\FilamentSolaris\Support;

use Laravel\Ai\Enums\Lab;
use Statikbe\FilamentSolaris\Contracts\PromptBuilder;

/**
 * What a prompt wants for its AI call ({@see PromptBuilder::callSettings()});
 * null for what it leaves open. The action's or generator's own settings win.
 */
final readonly class PromptCallSettings
{
    /**
     * @param  Lab|array<int|string, string>|string|null  $provider
     * @param  string|null  $model  of this provider; without a provider it is not used
     */
    public function __construct(
        public Lab|array|string|null $provider = null,
        public ?string $model = null,
        public ?int $timeout = null,
        public GenerationOptions $options = new GenerationOptions,
    ) {}
}
