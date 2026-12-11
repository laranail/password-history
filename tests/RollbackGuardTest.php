<?php

declare(strict_types=1);

use Simtabi\Laranail\PasswordHistory\Support\RollbackGuard;

/**
 * The frozen `Support\RollbackGuard`, kept working for any caller that reaches it directly.
 *
 * The migrations no longer call it: they carry `#[Destructive]` and the package registers one
 * listener from `laranail/package-tools`, which `MigrationGuardTest` covers, including the case this
 * file used to hold of every migration refusing a rollback in production. What remains here asserts
 * only that the old entry point still answers as it did, so a caller we did not find keeps working.
 *
 * @deprecated 0.2.0 with the class under test. Earliest removal: 1.0.
 */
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
