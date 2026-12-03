<?php

namespace Statikbe\FilamentSolaris\Testing;

use Filament\Forms\Components\FileUpload;
use Filament\Support\Components\ComponentManager;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Statikbe\FilamentSolaris\Actions\DictationFieldAction;
use WeakMap;

/**
 * @internal A stand-in recording for the dictation fakes.
 *
 * In the browser, the recorder uploads the audio into the dictation modal's
 * hidden FileUpload before the action runs. A test calling the action has no
 * recorder, so while a dictation fake is active that FileUpload starts with a
 * small fake recording (a Livewire temporary upload, like a real one). A test
 * that uploads its own recording replaces it. The dictation actions don't know
 * about this: they read and transcribe the upload as usual.
 */
final class FakeRecording
{
    public const FILENAME = 'solaris-fake-recording.webm';

    /**
     * @var WeakMap<object, true>|null the Filament component managers the default is registered on
     */
    private static ?WeakMap $registeredOn = null;

    /**
     * Give the dictation modal's FileUpload a fake recording by default while a
     * dictation fake is active. Registered once per Filament component manager.
     */
    public static function supply(): void
    {
        $manager = ComponentManager::resolve();
        self::$registeredOn ??= new WeakMap;

        if (isset(self::$registeredOn[$manager])) {
            return;
        }

        self::$registeredOn[$manager] = true;

        FileUpload::configureUsing(static function (FileUpload $upload): void {
            if ($upload->getName() !== DictationFieldAction::AUDIO_FIELD) {
                return;
            }

            // After the field's own hydration (which drops anything that isn't a
            // stored path), an empty recording field gets the fake recording.
            $upload->afterStateHydrated(static function (FileUpload $upload): void {
                $upload->hydrateFiles();

                if (blank($upload->getRawState()) && self::dictationIsFaked()) {
                    $upload->rawState([(string) Str::uuid() => self::make()]);
                }
            });
        });
    }

    /**
     * A new temporary upload holding a few bytes of "audio".
     */
    public static function make(): TemporaryUploadedFile
    {
        $filename = Str::random(20).'-meta'.str_replace('/', '_', base64_encode(self::FILENAME)).'-.webm';

        FileUploadConfiguration::storage()->put(FileUploadConfiguration::directory().'/'.$filename, 'fake-audio');

        return TemporaryUploadedFile::createFromLivewire($filename);
    }

    private static function dictationIsFaked(): bool
    {
        return DictationFieldActionFake::isActive() || DictationToolbarActionFake::isActive();
    }
}
