<?php

declare(strict_types=1);

namespace Nvl\Support\Providers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Application as FoundationApplication;
use Illuminate\Log\LogManager;
use Illuminate\Support\ServiceProvider;
use Nvl\Support\Adoption\AdoptionGate;
use Nvl\Support\Adoption\AdoptionRegistry;
use Nvl\Support\Bindings\RequiredBindings;
use Nvl\Support\Console\Commands\AdoptCommand;
use Nvl\Support\Contracts\LocaleCatalog;
use Nvl\Support\Contracts\TextMatcher;
use Nvl\Support\Events\ConnectionCommitCallbacks;
use Nvl\Support\Events\DomainEventDispatcher;
use Nvl\Support\Globals\GlobalNames;
use Nvl\Support\Integrations\DatabaseTextMatcher;
use Nvl\Support\Logging\PackageLogger;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use Nvl\Support\Ownership\Contracts\OwnershipGate;
use Nvl\Support\Ownership\SoftOwnership;
use Nvl\Support\Traits\MergesPackageConfiguration;
use Nvl\Support\Traits\RegistersNamespacedResources;

/** Registers the native shared runtime without activating domain or legacy providers. */
final class SupportServiceProvider extends ServiceProvider
{
    use MergesPackageConfiguration;
    use RegistersNamespacedResources;

    /** Bind shared contracts and safe defaults without touching storage or host queues. */
    public function register(): void
    {
        if ($this->app instanceof FoundationApplication && ! $this->app->providerIsLoaded(LocaleServiceProvider::class)) {
            $this->app->addDeferredServices([LocaleCatalog::class => LocaleServiceProvider::class]);
        }
        $this->mergePackageConfiguration(__DIR__.'/../../config/nvl-core.php', 'core');
        $this->app->singletonIf(TextMatcher::class, DatabaseTextMatcher::class);
        $this->app->singletonIf(OwnerRegistry::class);
        $this->app->singletonIf(SoftOwnership::class, static fn (Application $app): SoftOwnership => new SoftOwnership(
            $app->bound(Gate::class) ? $app->make(Gate::class) : null,
        ));
        $this->app->bindIf(OwnershipGate::class, SoftOwnership::class);
        $this->app->singletonIf(ConfiguredModelResolver::class);
        $this->app->singletonIf(ConnectionCommitCallbacks::class, static fn (Application $app): ConnectionCommitCallbacks => new ConnectionCommitCallbacks(static fn (): DatabaseTransactionsManager => $app->make('db.transactions')));
        $this->app->singletonIf(DomainEventDispatcher::class, static fn (Application $app): DomainEventDispatcher => new DomainEventDispatcher(
            static fn (): Dispatcher => $app->make(Dispatcher::class),
            $app->make(ConnectionCommitCallbacks::class),
        ));
        $this->app->singletonIf(RequiredBindings::class);
        $this->app->singletonIf(PackageLogger::class, static fn (Application $app): PackageLogger => new PackageLogger(
            $app->make(Repository::class), static fn (): LogManager => $app->make(LogManager::class),
        ));
        $this->app->singletonIf(GlobalNames::class);
        $this->app->singletonIf(AdoptionRegistry::class);
        $this->app->singletonIf(AdoptionGate::class);
    }

    /** Publish canonical resources, the opt-in adoption migration, and the adoption command. */
    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../../lang', 'nvl-core');
        $this->publishes([__DIR__.'/../../lang' => lang_path('vendor/nvl-core')], 'nvl-core-translations');
        $this->publishes([__DIR__.'/../../config/nvl-core.php' => config_path('nvl-core.php')], 'nvl-core-config');
        $this->publishesMigrations([__DIR__.'/../../database/migrations' => database_path('migrations')], 'nvl-core-migrations');
        if ($this->app->make(Repository::class)->get('nvl-core.adoption.migrations.enabled') === true) {
            $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([AdoptCommand::class]);
            $this->publishes([__DIR__.'/../../resources/boost/skills' => base_path('.agents/skills')], 'nvl-core-skills');
        }
    }
}
