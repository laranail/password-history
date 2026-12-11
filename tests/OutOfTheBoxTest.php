<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Simtabi\Laranail\PasswordHistory\Concerns\HasPasswordHistory;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordStateStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryTenancy;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryTimeline;

/** Guard 2: the trait is the whole integration. */
it('carries every registration on the trait, so nothing needs the model config key', function (): void {
    $methods = get_class_methods(HasPasswordHistory::class);

    // The boot hook is what retires the separately-registered observer and the `model` key.
    expect($methods)->toContain('bootHasPasswordHistory')
        ->and($methods)->toContain('passwordHistory')
        ->and($methods)->toContain('passwordState')
        ->and($methods)->toContain('passwordSnapshot')
        ->and($methods)->toContain('requirePasswordChange')
        ->and($methods)->toContain('passwordChangeRequired');
});

it('migrates out of the box, with both tables and neither column on users', function (): void {
    // The migrations are loaded, not publish-only: a consumer runs `migrate` and is done.
    expect(Schema::hasTable('password_states'))->toBeTrue()
        ->and(Schema::hasTable('password_histories'))->toBeTrue();

    // The columns the old design made every consumer add to their own users table.
    foreach (['password_set_at', 'password_change_required_at'] as $column) {
        expect(Schema::hasColumn('users', $column))->toBeFalse($column . ' must not be on the users table');
    }

    // And the forward facts landed on the archive table.
    foreach (['set_at', 'origin', 'tenant_id'] as $column) {
        expect(Schema::hasColumn('password_histories', $column))->toBeTrue($column . ' missing from the archive table');
    }
});

it('migrates the same schema twice without failing', function (): void {
    // Both new migrations check before they write, so a consumer who already created a table, or
    // who runs them twice, is safe.
    $this->artisan('migrate')->assertExitCode(0);
    $this->artisan('migrate')->assertExitCode(0);

    expect(Schema::hasColumn('password_histories', 'set_at'))->toBeTrue();
});

it('binds one object answering every capability', function (): void {
    $store = app(PasswordHistoryStore::class);

    expect($store)->toBeInstanceOf(PasswordStateStore::class)
        ->and($store)->toBeInstanceOf(PasswordHistoryTimeline::class)
        ->and($store)->toBeInstanceOf(PasswordHistoryTenancy::class)
        // The state capability resolves to the SAME object, so an application that bound its own
        // store does not end up with two.
        ->and(app(PasswordStateStore::class))->toBe($store);
});

it('keeps the config file var_export-serializable, or config:cache throws', function (): void {
    $config = require dirname(__DIR__) . '/config/laranail-password-history.php';

    // A closure anywhere in here makes `config:cache` fail with LogicException on exactly the
    // servers that cache config. var_export is what the cache writer uses.
    expect(static fn () => var_export($config, true))->not->toThrow(Throwable::class);

    $exported = var_export($config, true);

    expect($exported)->not->toContain('Closure')
        ->and($config)->toHaveKeys(['keep', 'store', 'table', 'states_table', 'connection', 'tenancy', 'guard'])
        ->and($config['tenancy'])->toHaveKeys(['resolver', 'user_column'])
        ->and($config['guard']['rollback'])->toHaveKey('allowed');
});

it('ships no key restating what the framework or a contract already holds', function (): void {
    $config = require dirname(__DIR__) . '/config/laranail-password-history.php';

    // `model` and `password_column` were deprecated in 0.1.1 and removed in 0.1.2 on the owner's
    // instruction. Both restated something already available: the application's user model is in
    // `auth.providers.users.model`, and the column is answered by getAuthPasswordName().
    expect($config)->not->toHaveKey('model')
        ->and($config)->not->toHaveKey('password_column')
        // Non-vacuity: the file still parses to a populated array, so the assertions above are
        // not passing against an empty config.
        ->and($config)->toHaveKeys(['keep', 'store', 'table', 'states_table', 'record_on_save']);
});
