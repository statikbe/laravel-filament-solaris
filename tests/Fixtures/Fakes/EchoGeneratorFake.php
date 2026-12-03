<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures\Fakes;

use Closure;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;

/**
 * An {@see AiGeneratorFake} whose reply is computed from the call: the closure
 * gets the rows the prompt sends (the `## Records` list with its identifier, or
 * the one `## Record` of a per-row call; none for a single call), the prompt and
 * the call's files. It may throw, like a real call.
 */
final class EchoGeneratorFake extends AiGeneratorFake
{
    /** @var Closure(array<int, array<string, mixed>>, string, array<int, mixed>): array<string, mixed> */
    private Closure $answer;

    /**
     * @param  Closure(array<int, array<string, mixed>>, string, array<int, mixed>): array<string, mixed>  $answer
     */
    public static function using(Closure $answer): self
    {
        $fake = self::activate();
        $fake->answer = $answer;

        return $fake;
    }

    public function reply(string $prompt, Collection $attachments, TextProvider $provider, string $model): mixed
    {
        $files = $attachments->values()->all();

        $this->record(['prompt' => $prompt, 'attachments' => $files, 'provider' => $provider->name(), 'model' => $model]);

        return ($this->answer)(self::rows($prompt), $prompt, $files);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function rows(string $prompt): array
    {
        if (preg_match("/^## Records\n```json\n(.*?)\n```/ms", $prompt, $match) === 1) {
            return json_decode($match[1], true);
        }

        if (preg_match("/^## Record\n```json\n(.*?)\n```/ms", $prompt, $match) === 1) {
            return [json_decode($match[1], true)];
        }

        return [];
    }
}
