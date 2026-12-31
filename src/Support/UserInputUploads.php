<?php

namespace Statikbe\FilamentSolaris\Support;

use Illuminate\Http\UploadedFile;

/**
 * Takes the uploads out of an action's user input. A file field that does not
 * store its files leaves the upload objects there: they cannot be serialised for
 * the queue or a stored config, and mean nothing in a prompt. They reach the AI
 * as attachments. What is stored has an empty array for each ({@see forStorage()}),
 * the prompt leaves them out ({@see without()}), and closures and handlers in the
 * same request get the input as it was.
 */
final class UserInputUploads
{
    /**
     * The input to store: every {@see UploadedFile}, at any depth, becomes an
     * empty array. The keys and counts stay, as a review calls the action's
     * closures again with this input.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    public static function forStorage(array $input): array
    {
        return array_map(static fn (mixed $value): mixed => match (true) {
            $value instanceof UploadedFile => [],
            is_array($value) => self::forStorage($value),
            default => $value,
        }, $input);
    }

    /**
     * The input to show the AI: without uploads, at any depth, and without the
     * arrays that then hold nothing but empty arrays, which is also how
     * {@see forStorage()} leaves a list of uploads. Every other value stays as it
     * is, an empty array of its own included: a stored single upload looks the
     * same, and the prompts skip empty values. A list stays a list.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    public static function without(array $input): array
    {
        $kept = [];

        foreach ($input as $key => $value) {
            if ($value instanceof UploadedFile) {
                continue;
            }

            if (is_array($value) && $value !== []) {
                $value = self::without($value);

                if (array_filter($value, static fn (mixed $item): bool => $item !== []) === []) {
                    continue;
                }
            }

            $kept[$key] = $value;
        }

        return array_is_list($input) ? array_values($kept) : $kept;
    }
}
