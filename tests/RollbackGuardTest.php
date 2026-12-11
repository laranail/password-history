<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Migrations\Migration;
use Simtabi\Laranail\PasswordHistory\Support\RollbackGuard;

/**
 * Guard 10. These down() methods drop every archived password hash and clear every forced-change
 * flag; the schema comes back on the next migrate and the rows do not, so an account flagged as
 * breached silently stops being asked to change its password.
 */
/** @return list<array{0: string, 1: Migration}> */
function guardedMigrations(): array
{
    $found = [];

    foreach ((array) glob(dirname(__DIR__) . '/database/migrations/*.php') as $file) {
        $code = (string) file_get_contents((string) $file);

        if (! str_contains($code, 'RollbackGuard::assertPermitted(')) {
            continue;
        }

        $migration = require $file;

        // `require` answers mixed; narrow it to the framework's own base here rather than losing
        // the type at every call site, where `down()` would be a call on a bare object.
        if ($migration instanceof Migration) {
            $found[] = [basename((string) $file), $migration];
        }
    }

    // Non-vacuity and a ceiling: all three migrations destroy something on rollback. A glob that
    // stopped matching, or a migration that lost its guard, fails here rather than reporting clean.
    expect($found)->toHaveCount(3);

    return $found;
}

it('refuses every destructive rollback outside the environments that rebuild their schema', function (): void {
    app()->detectEnvironment(static fn (): string => 'production');

    foreach (guardedMigrations() as [$name, $migration]) {
        // The closure returns a value on purpose: `Migration` does not declare `down()`, so a
        // void-returning arrow function leaves expect()'s template type unresolvable.
        $rollback = static function () use ($migration): bool {
            $migration->down();

            return true;
        };

        expect($rollback)->toThrow(RuntimeException::class, 'refuses to', $name . ' rolled back in production');
    }

    // The refusal happens before anything is dropped, which is the point of putting it on the
    // first line.
    expect(Schema::hasTable('password_histories'))->toBeTrue()
        ->and(Schema::hasTable('password_states'))->toBeTrue();
});

it('says what it refused, where, and how to allow it', function (): void {
    app()->detectEnvironment(static fn (): string => 'production');

    $assert = static fn () => RollbackGuard::assertPermitted('drop the archived password hashes');

    expect($assert)->toThrow(RuntimeException::class, 'laranail/password-history')
        ->and($assert)->toThrow(RuntimeException::class, 'drop the archived password hashes')
        ->and($assert)->toThrow(RuntimeException::class, 'production')
        ->and($assert)->toThrow(RuntimeException::class, 'LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED=true');
});

it('lets an operator who means it through, from configuration rather than the environment file', function (): void {
    app()->detectEnvironment(static fn (): string => 'production');

    expect(RollbackGuard::permitted())->toBeFalse();

    // config(), not env(): `config:cache` is routine on exactly these servers, and env() reads
    // null once the configuration is cached -- which would shut the hatch when it is needed.
    config()->set('laranail.password-history.rollback.allowed', true);

    expect(getenv('LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED'))->toBeFalse()
        ->and(RollbackGuard::permitted())->toBeTrue();

    // And the rollback really does proceed, rather than merely not throwing.
    foreach (guardedMigrations() as [, $migration]) {
        $migration->down();
    }

    expect(Schema::hasTable('password_states'))->toBeFalse()
        ->and(Schema::hasTable('password_histories'))->toBeFalse();
});

it('allows a rollback in every environment that rebuilds its schema, this suite included', function (): void {
    // The suite rolls back on every run, so a guard refusing in `testing` would stop the package
    // being testable at all.
    expect(RollbackGuard::DEFAULT_ENVIRONMENTS)->toBe(['local', 'development', 'dev', 'testing']);

    foreach (RollbackGuard::DEFAULT_ENVIRONMENTS as $environment) {
        app()->detectEnvironment(static fn (): string => $environment);

        expect(RollbackGuard::permitted())->toBeTrue($environment . ' must be allowed to roll back');
    }

    app()->detectEnvironment(static fn (): string => 'staging');

    // The control: without a refusal somewhere, the loop proves nothing.
    expect(RollbackGuard::permitted())->toBeFalse();
});
