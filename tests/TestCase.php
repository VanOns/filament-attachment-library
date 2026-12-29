<?php

namespace Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;
use VanOns\FilamentAttachmentLibrary\FilamentAttachmentLibraryServiceProvider;
use VanOns\LaravelAttachmentLibrary\GlideServiceProvider;
use VanOns\LaravelAttachmentLibrary\LaravelAttachmentLibraryServiceProvider;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        // Livewire after Filament, as a real app discovers them: older Filament 4 versions bind
        // Livewire's data store unshared, and only Livewire registering its own afterwards undoes that.
        return [
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            ActionsServiceProvider::class,
            SupportServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,
            LivewireServiceProvider::class,
            LaravelAttachmentLibraryServiceProvider::class,
            GlideServiceProvider::class,
            FilamentAttachmentLibraryServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        // Rendering a Livewire component encrypts its child components' state.
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
    }

    protected function afterRefreshingDatabase(): void
    {
        $migrationsPath = __DIR__ . '/../vendor/van-ons/laravel-attachment-library/database/migrations';

        $migrations = [
            require "{$migrationsPath}/create_attachments_table.php.stub",
            require "{$migrationsPath}/add_focal_point_to_attachments_table.php.stub",
            require "{$migrationsPath}/add_video_fields_to_attachments_table.php.stub",
            require "{$migrationsPath}/create_attachment_captions_table.php.stub",
        ];

        foreach ($migrations as $migration) {
            $migration->up();
        }
    }
}
