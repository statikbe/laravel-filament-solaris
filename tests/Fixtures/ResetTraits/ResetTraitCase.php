<?php

namespace Statikbe\FilamentSolaris\Tests\Fixtures\ResetTraits;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Laravel\Ai\AiServiceProvider;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\FilamentSolarisServiceProvider;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Testing\WithAiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\WithAiGeneratorFake;
use Throwable;

/**
 * An app-style test case: a plain Testbench test case that relies only on the
 * `With…Fake` reset traits (not on the package's own tests/TestCase reset).
 * Run in a subprocess by ResetTraitsTest; the misuse tests must fail there.
 */
class ResetTraitCase extends TestCase
{
    use WithAiGenerateActionFake;
    use WithAiGeneratorFake;

    protected function getPackageProviders($app): array
    {
        return [
            ActionsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeIconsServiceProvider::class,
            FilamentServiceProvider::class,
            FilamentSolarisServiceProvider::class,
            FormsServiceProvider::class,
            AiServiceProvider::class,
            LivewireServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            SupportServiceProvider::class,
        ];
    }

    public function test_exhausted_fake_each(): void
    {
        AiGenerator::fakeEach([]);

        $this->runGenerator();

        $this->assertTrue(true);
    }

    public function test_used_up_fake_each(): void
    {
        AiGenerator::fakeEach([['t' => 'x']]);

        $this->runGenerator();

        $this->assertTrue(true);
    }

    public function test_unfaked_generator(): void
    {
        AiGenerateAction::fake(['t' => 'x']);

        $this->runGenerator();

        $this->assertTrue(true);
    }

    private function runGenerator(): void
    {
        try {
            AiGenerator::make()->prompt('P')->schema(fn ($s) => ['t' => $s->string()])->runInline();
        } catch (Throwable) {
            // The app code swallows the failure; only the reset trait can fail the test.
        }
    }
}
