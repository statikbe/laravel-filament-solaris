<?php

namespace Statikbe\FilamentSolaris\Support;

use Illuminate\Http\UploadedFile;

/**
 * Takes the uploads out of an action's user input. A file field that does not
 * store its files leaves the upload objects there: they cannot be serialised for
 * the queue or a stored config, and mean nothing in a prompt. They reach the AI
 * as attachments; everything stored or sent uses the input without them, while
 * closures and handlers in the same request get the input as it was.
 */
final class UserInputUploads
{
    /**
     * The input without {@see UploadedFile}s, at any depth, and without the keys
     * that are empty because of it. Every other value stays as it is, an empty
     * array the user entered included. A list stays a list.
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

                if ($value === []) {
                    continue;
                }
            }

            $kept[$key] = $value;
        }

        return array_is_list($input) ? array_values($kept) : $kept;
    }
}
