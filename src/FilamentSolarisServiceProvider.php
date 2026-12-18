<?php

namespace Statikbe\FilamentSolaris;

use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Support\Assets\AlpineComponent;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentIcon;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Statikbe\FilamentSolaris\Commands\ListIconsCommand;
use Statikbe\FilamentSolaris\Commands\PruneBatchRunsCommand;
use Statikbe\FilamentSolaris\Enums\SolarisIcon;
use Statikbe\FilamentSolaris\Facades\FilamentSolaris as FilamentSolarisFacade;
use Statikbe\FilamentSolaris\Factories\SpatieMediaLibraryFileUploadFactory;
use Statikbe\FilamentSolaris\Jobs\ProcessChunkJob;
use Statikbe\FilamentSolaris\Livewire\ReviewRunProblems;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\RichEditor\DictationRichEditorPlugin;

class FilamentSolarisServiceProvider extends PackageServiceProvider
{
    const PACKAGE_NAME = 'filament-solaris';

    public function configurePackage(Package $package): void
    {
        $package
            ->name(static::PACKAGE_NAME)
            ->hasConfigFile()
            ->hasViews()
            ->hasTranslations()
            ->hasMigration('create_solaris_batch_runs_table')
            ->hasMigration('create_solaris_batch_problems_table')
            ->hasMigration('create_solaris_batch_results_table')
            ->hasMigration('add_conversation_id_to_solaris_batch_runs_table')
            ->hasMigration('create_solaris_staged_records_table')
            ->hasMigration('add_is_error_to_solaris_batch_problems_table')
            ->hasMigration('add_metadata_to_solaris_staged_records_table')
            ->hasMigration('add_edited_fields_to_solaris_staged_records_table')
            ->hasCommand(PruneBatchRunsCommand::class)
            ->hasCommand(ListIconsCommand::class)
            ->hasRoute('web');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentSolarisConfig::class);
        $this->app->singleton(FilamentSolaris::class);

        // Registered before app providers boot, so a host's own FilamentIcon::register() always wins over config (spec 65).
        FilamentIcon::register($this->getIcons());
    }

    /**
     * The `icons` config overrides as Filament icon aliases (`solaris::<value>`).
     *
     * @return array<string, string|\BackedEnum|Htmlable>
     */
    protected function getIcons(): array
    {
        return SolarisIcon::configOverrides();
    }

    public function packageBooted(): void
    {
        FilamentAsset::register([
            AlpineComponent::make('dictation-modal', __DIR__.'/../dist/components/dictation.js'),
        ], 'statikbe/filament-solaris');

        // The review component of a Staged run (spec 59), registered by name so
        // it resolves on every Livewire request wherever it is embedded.
        Livewire::component('filament-solaris.review-staged-run', ReviewStagedRun::class);
        Livewire::component('filament-solaris.review-run-problems', ReviewRunProblems::class);

        // Shared rate limit for throttled queued runs (spec 54): every throttled
        // ProcessChunkJob with the same key draws from one per-minute budget.
        RateLimiter::for('solaris', static fn (object $job): Limit => $job instanceof ProcessChunkJob && $job->config->throttlePerMinute
            ? Limit::perMinute($job->config->throttlePerMinute)->by($job->config->throttleKey)
            : Limit::none());

        // Globally add the dictation button to every RichEditor when enabled.
        // The flag is read at make()-time (not boot-time) so runtime/panel
        // config changes are honoured and the behaviour is testable.
        RichEditor::configureUsing(static function (RichEditor $editor): void {
            if (FilamentSolarisFacade::config()->shouldEnableRichEditorToolbarButton()) {
                $editor->plugins([DictationRichEditorPlugin::make()]);
            }
        });

        // Auto-register the Spatie media-library variant when both Filament's
        // plugin and Spatie's media-library are installed. No-op otherwise —
        // the package stays usable without either dependency.
        if (class_exists(SpatieMediaLibraryFileUpload::class)
            && class_exists(Media::class)
        ) {
            FilamentSolarisFacade::registerFactory(
                SpatieMediaLibraryFileUpload::class,
                SpatieMediaLibraryFileUploadFactory::class,
            );
        }
    }
}
