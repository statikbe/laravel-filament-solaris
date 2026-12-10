<?php

namespace Statikbe\FilamentSolaris\Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\AiServiceProvider;
use Livewire\LivewireServiceProvider;
use Livewire\Mechanisms\DataStore;
use Orchestra\Testbench\TestCase as Orchestra;
use Statikbe\FilamentSolaris\FilamentSolarisServiceProvider;
use Statikbe\FilamentSolaris\Testing\FakeRouter;
use Statikbe\FilamentSolaris\Tests\Providers\TestPanelProvider;

class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        // As strict as apps that call Model::preventLazyLoading() (e.g. the tester app): a lazy
        // load in package code fails the test instead of only failing in those apps.
        Model::preventLazyLoading();

        // Filament's bind(DataStore::class, DataStoreOverride::class) breaks
        // Livewire's singleton registration. Re-register as a singleton so
        // store() always returns the same instance with the same WeakMap.
        $this->app->instance(
            DataStore::class,
            $this->app->make(DataStore::class),
        );
    }

    protected function tearDown(): void
    {
        // Forget every Solaris fake while the app is still there; fails the
        // test when a fake noticed a setup mistake (e.g. an exhausted fakeEach()).
        // parent::tearDown() runs in finally, so a failing reset never skips Testbench's teardown.
        try {
            if (isset($this->app)) {
                FakeRouter::reset();
            }
        } finally {
            parent::tearDown();
        }
    }

    protected function getPackageProviders($app)
    {
        return [
            ActionsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeIconsServiceProvider::class,
            FilamentServiceProvider::class,
            FilamentSolarisServiceProvider::class,
            FormsServiceProvider::class,
            AiServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            SupportServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            // After the Filament providers, as package discovery orders them in an app:
            // Livewire boots its component hooks (Filament's partial renders) on boot.
            LivewireServiceProvider::class,
            TestPanelProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        config()->set('database.default', 'testing');

        // Enforce FKs on the in-memory SQLite test DB (off by default in Testbench)
        // so cascading deletes behave as they do on MySQL/Postgres in production.
        config()->set('database.connections.testing.foreign_key_constraints', true);

        // Per-worker compiled views dir so parallel workers don't clobber each other.
        $viewsPath = sys_get_temp_dir().'/solaris-views-'.(getenv('TEST_TOKEN') ?: '0');
        if (! is_dir($viewsPath)) {
            @mkdir($viewsPath, 0777, true);
        }
        config()->set('view.compiled', $viewsPath);

        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }
}
