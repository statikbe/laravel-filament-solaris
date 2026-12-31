<?php

namespace Statikbe\FilamentSolaris\Support;

use Closure;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use LogicException;

/**
 * Keeps paths a request made up out of upload fields.
 *
 * An upload field's state comes from the browser: instead of an upload, a
 * changed request can hold the path of any file on the disk. Filament leaves
 * that check to the app (`preventFilePathTampering()`, off by default), but
 * Solaris reads the file: it sends it to the AI and shows it in the review.
 *
 * @internal
 */
final class UploadPathGuard
{
    private const string MARKER = 'solaris.guards-upload-paths';

    /**
     * Turn Filament's protection on for every upload field in a modal's schema.
     * A modal's upload field starts empty, so a path in it was never the user's
     * choice, unless the app allows it with `allowFilePathUsing`.
     *
     * Works on the definition, before Filament evaluates it: a closure is
     * wrapped, as it can depend on state that isn't there yet, and the fields
     * of a repeater are copied from their definition for every item.
     */
    public static function protect(?Schema $schema): ?Schema
    {
        if ($schema === null) {
            return null;
        }

        $components = self::read($schema, 'components');

        if ($components instanceof Closure) {
            $schema->components(static fn (Schema $schema): mixed => self::protectAll($schema->evaluate($components)));
        } else {
            self::protectAll($components);
        }

        return $schema;
    }

    /**
     * An upload field's state without the paths that a field with Filament's
     * protection does not authorise. Uploads stay, and so does everything when
     * none of the fields has the protection.
     *
     * @param  array<BaseFileUpload>  $fields  the fields that hold this state
     */
    public static function withoutUnauthorizedPaths(mixed $state, array $fields): mixed
    {
        foreach ($fields as $field) {
            if (! method_exists($field, 'shouldPreventFilePathTampering') || ! $field->shouldPreventFilePathTampering()) { // @phpstan-ignore function.alreadyNarrowedType
                continue;
            }

            $state = array_filter(
                Arr::wrap($state),
                static fn (mixed $file): bool => ! is_string($file) || self::isAuthorized($field, $file),
            );
        }

        return $state;
    }

    /**
     * @param  mixed  $components  what a schema or a layout accepts: a component, a schema, a text, or a list of these
     */
    private static function protectAll(mixed $components): mixed
    {
        foreach (is_array($components) ? $components : [$components] as $component) {
            if ($component instanceof Schema) {
                self::protect($component);
            } elseif ($component instanceof Component) {
                self::protectComponent($component);
            }
        }

        return $components;
    }

    private static function protectComponent(Component $component): void
    {
        // The app may return the same objects each time its schema is asked for.
        if ($component->getMeta(self::MARKER)) {
            return;
        }

        $component->meta(self::MARKER, true);

        if ($component instanceof BaseFileUpload) {
            self::protectField($component);
        }

        foreach (self::read($component, 'childComponents') as $key => $children) {
            if ($children instanceof Closure) {
                $component->childComponents(
                    static fn (Component $component): mixed => self::protectAll($component->evaluate($children)),
                    $key,
                );
            } else {
                self::protectAll($children);
            }
        }
    }

    private static function protectField(BaseFileUpload $field): void
    {
        // Filament 5.6 added the protection.
        if (method_exists($field, 'preventFilePathTampering')) { // @phpstan-ignore function.alreadyNarrowedType
            $theirs = self::read($field, 'allowFilePathUsing');

            $field->preventFilePathTampering(allowFilePathUsing: static fn (BaseFileUpload $component, string $file): bool => self::isOwnMedia($component, $file)
                || ($theirs !== null && $component->evaluate($theirs, ['file' => $file])));
        }

        // Before 5.6.4 there is no validation rule, so check again before the field stores its uploads.
        $next = self::read($field, 'beforeStateDehydrated');

        $field->beforeStateDehydrated(static function (BaseFileUpload $component) use ($next): void {
            self::validate($component);

            if ($next !== null) {
                $component->evaluate($next);
            }
        }, $field->shouldUpdateValidatedStateAfterBeforeStateDehydratedRuns());
    }

    /**
     * @throws ValidationException
     */
    private static function validate(BaseFileUpload $field): void
    {
        foreach (Arr::wrap($field->getRawState()) as $file) {
            if ($file instanceof TemporaryUploadedFile || (is_string($file) && self::isAuthorized($field, $file))) {
                continue;
            }

            $message = trans()->has('filament-forms::validation.tampered_file_path')
                ? 'filament-forms::validation.tampered_file_path'
                : 'validation.uploaded';

            throw ValidationException::withMessages([
                $field->getStatePath() => __($message, ['attribute' => $field->getValidationAttribute()]),
            ]);
        }
    }

    private static function isAuthorized(BaseFileUpload $field, string $file): bool
    {
        return self::isOwnMedia($field, $file)
            || (method_exists($field, 'isFilePathAuthorized') && $field->isFilePathAuthorized($file)); // @phpstan-ignore function.alreadyNarrowedType
    }

    /**
     * Media Library's upload field holds the UUIDs of its record's media, not
     * paths. Filament's check doesn't know them.
     */
    private static function isOwnMedia(BaseFileUpload $field, string $file): bool
    {
        if (! $field instanceof SpatieMediaLibraryFileUpload) {
            return false;
        }

        $record = $field->getRecord();

        return $record !== null
            && method_exists($record, 'getMedia')
            && $record->getMedia($field->getCollection() ?? 'default')->contains('uuid', $file);
    }

    /**
     * A definition as the app set it. Filament only offers getters that evaluate
     * it. Fails loudly when Filament renames the property: going on would leave
     * the upload fields open.
     */
    private static function read(object $object, string $property): mixed
    {
        if (! property_exists($object, $property)) {
            throw new LogicException('Solaris expects Filament\'s '.$object::class." to define \${$property}; it no longer does.");
        }

        return (fn (): mixed => $this->{$property})->call($object);
    }
}
