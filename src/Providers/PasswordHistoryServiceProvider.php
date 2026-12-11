<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Providers;

use Illuminate\Contracts\Events\Dispatcher;
use Simtabi\Laranail\Package\Tools\Package;
use Illuminate\Database\Events\MigrationStarted;
use Simtabi\Laranail\PasswordHistory\Rules\UnusedPassword;
use Simtabi\Laranail\Package\Tools\Database\MigrationGuard;
use Simtabi\Laranail\PasswordHistory\Commands\PruneCommand;
use Simtabi\Laranail\Package\Tools\Database\GuardedOperation;
use Simtabi\Laranail\Package\Tools\Listeners\GuardMigrations;
use Simtabi\Laranail\PasswordHistory\Contracts\TenantResolver;
use Simtabi\Laranail\PasswordHistory\Tenancy\NullTenantResolver;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordStateStore;
use Simtabi\Laranail\Package\Tools\Providers\PackageServiceProvider;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;
use Simtabi\Laranail\PasswordHistory\Observers\PasswordChangeObserver;
use Simtabi\Laranail\PasswordHistory\Stores\EloquentPasswordHistoryStore;

class PasswordHistoryServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laranail/password-history')
            ->hasTranslations();
    }

    public function registeringPackage(): void
    {
        // The prefixed file with the flat org key, per the family pattern.
        $this->mergeConfigFrom($this->configPath(), 'laranail.password-history');

        // singletonIf throughout: an application (or another package) that bound
        // its own implementation wins regardless of provider order.
        $this->app->singletonIf(TenantResolver::class, function (): TenantResolver {
            $resolver = config('laranail.password-history.tenancy.resolver', NullTenantResolver::class);

            if (is_string($resolver) && class_exists($resolver)) {
                $instance = $this->app->make($resolver);

                if ($instance instanceof TenantResolver) {
                    return $instance;
                }
            }

            // A misconfigured resolver must not decide that every row is tenantless and
            // silently un-scope a tenant's history: fall back to the shipped default,
            // which is what a non-tenant application gets anyway.
            return new NullTenantResolver;
        });

        $this->app->singletonIf(PasswordHistoryStore::class, EloquentPasswordHistoryStore::class);

        // The state capability resolves to whatever store is bound, so an application
        // that bound its own store keeps one object answering both contracts.
        $this->app->singletonIf(PasswordStateStore::class, function (): PasswordStateStore {
            $store = $this->app->make(PasswordHistoryStore::class);

            return $store instanceof PasswordStateStore ? $store : $this->app->make(EloquentPasswordHistoryStore::class);
        });

        // The observer MUST be a singleton: Model::observe registers
        // Class@method strings the dispatcher resolves per event, and the
        // old-hash stash captured at `updating` has to be the same object
        // answering at `updated`.
        $this->app->singleton(PasswordChangeObserver::class);
    }

    public function bootingPackage(): void
    {
        $this->loadMigrationsFrom($this->packagePath('database/migrations'));

        $this->registerMigrationGuard();
        $this->registerObserver();
        $this->registerValidationBridge();

        if ($this->app->runningInConsole()) {
            $this->publishes(
                [$this->configPath() => config_path('laranail-password-history.php')],
                $this->package->getNamespacedPublishTag('config'),
            );

            $this->publishes(
                [$this->packagePath('database/migrations') => database_path('migrations')],
                $this->package->getNamespacedPublishTag('migrations'),
            );

            $this->commands([PruneCommand::class]);
        }
    }

    /**
     * Refuse a destructive migration step outside the environments that rebuild their schema.
     *
     * The rules live in `laranail/package-tools` and are shared with authkit, so this supplies only
     * what names this package in a refusal: the owner, the config block and the environment-variable
     * prefix. The prefix is chosen so the override is still `LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED`,
     * the variable operators already set. The listener claims every migration under this package's
     * own directory, so the migrations carry no guard call of their own.
     */
    private function registerMigrationGuard(): void
    {
        $this->app->make(Dispatcher::class)->listen(MigrationStarted::class, [new GuardMigrations(
            migrationsPath: $this->packagePath('database/migrations'),
            guard: static fn (GuardedOperation $operation): MigrationGuard => MigrationGuard::fromConfig(
                owner: 'laranail/password-history',
                configKey: 'laranail.password-history.guard',
                operation: $operation,
                envPrefix: 'LARANAIL_PASSWORD_HISTORY',
            ),
            defaultConsequence: 'it drops password history that cannot be rebuilt from the schema',
        ), 'handle']);
    }

    /** The opt-in observer (config `record_on_save`) on the application's own user model. */
    private function registerObserver(): void
    {
        if (config('laranail.password-history.record_on_save') !== true) {
            return;
        }

        // auth.providers.users.model, not a key of ours: the framework already holds this, and
        // restating it is the parallel metadata the conventions forbid.
        $model = config('auth.providers.users.model');

        if (is_string($model) && class_exists($model)) {
            $model::observe(PasswordChangeObserver::class);
        }
    }

    /**
     * The one-way, guarded bridge (design §4.2): when laranail/validation
     * is installed, its password() builder node gains ->notReused(). The
     * validator itself knows nothing of this package.
     */
    private function registerValidationBridge(): void
    {
        $node = '\Simtabi\Laranail\Validation\Builder\Nodes\PasswordRule';

        if (! class_exists($node)) {
            return;
        }

        $node::macro('notReused', fn (?int $keep = null): mixed => $this->rule(new UnusedPassword(keep: $keep)));
    }

    private function configPath(): string
    {
        return $this->packagePath('config/laranail-password-history.php');
    }
}
