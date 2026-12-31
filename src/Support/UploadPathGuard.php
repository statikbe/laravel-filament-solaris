<?php

namespace Statikbe\FilamentSolaris\Support;

use Closure;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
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
     * A form field's state without the paths that a field with Filament's
     * protection does not authorise. Uploads stay, and so does everything when
     * none of the fields has the protection. Without any field nobody vouches
     * for a path: a request can make up state, or change what hides the field.
     *
     * @param  array<Field>  $fields  the fields that hold this state
     */
    public static function withoutUnauthorizedPaths(mixed $state, array $fields): mixed
    {
        if ($fields === []) {
            return array_filter(Arr::wrap($state), static fn (mixed $file): bool => ! is_string($file));
        }

        foreach ($fields as $field) {
            if (! $field instanceof BaseFileUpload || ! $field->shouldPreventFilePathTampering()) {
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
        $theirs = self::read($field, 'allowFilePathUsing');

        $field->preventFilePathTampering(allowFilePathUsing: static fn (BaseFileUpload $component, string $file): bool => self::isOwnMedia($component, $file)
            || ($theirs !== null && $component->evaluate($theirs, ['file' => $file])));
    }

    private static function isAuthorized(BaseFileUpload $field, string $file): bool
    {
        return self::isOwnMedia($field, $file) || $field->isFilePathAuthorized($file);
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
