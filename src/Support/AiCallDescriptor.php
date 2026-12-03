<?php

namespace Statikbe\FilamentSolaris\Support;

use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Enums\Lab;

/**
 * What one AI call is about, as its caller resolved it: built for every
 * generator and worker call, every AiFormAction refinement turn and every
 * image generation, and carried by {@see AiCallContext} next to the calling class. laravel/ai
 * hands a fake only the prompt and the files, so the test fakes read the
 * rest from here.
 */
final readonly class AiCallDescriptor
{
    /**
     * @param  string  $name  the action name (or the generator's event-source name)
     * @param  array<string, mixed>  $userInput  the user input as the caller had it
     * @param  array<int, array<string, mixed>|Model>  $rows  the rows the call is about: the batch with its identifiers, the one source row of a per-row call, none for a single call
     * @param  array<string, mixed>  $sourceData  the form's source data (AiFormAction)
     * @param  Lab|array<int|string, string>|string|null  $provider  the requested provider
     * @param  bool  $refinement  a conversational follow-up turn on a preview (the prompt is the user's message)
     * @param  ?string  $disk  where a generated file will be stored (image generation)
     * @param  ?string  $directory  the directory a generated file will be stored in (image generation)
     */
    public function __construct(
        public string $name,
        public array $userInput = [],
        public array $rows = [],
        public array $sourceData = [],
        public ?string $prompt = null,
        public Lab|array|string|null $provider = null,
        public ?string $model = null,
        public ?int $timeout = null,
        public ?GenerationOptions $options = null,
        public bool $refinement = false,
        public ?string $disk = null,
        public ?string $directory = null,
    ) {}
}
