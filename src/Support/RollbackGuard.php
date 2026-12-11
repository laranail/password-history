<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Support;

use RuntimeException;
use Simtabi\Laranail\Package\Tools\Support\RollbackGuard as Shared;

/**
 * Refuse a rollback of this package's migrations outside the environments that rebuild their schema.
 *
 * `migrate:rollback` is one keystroke from `migrate`, and these `down()` methods drop every archived
 * password hash and the forced-change flag on every account. The schema comes back on the next
 * migrate; the rows do not, and a cleared `change_required_at` means an account flagged as breached
 * silently stops being asked to change its password.
 *
 * The rules live in `laranail/package-tools` so authkit and this package share one file; this class
 * supplies the three strings that make the refusal name this package, and exists at all so the call
 * text in a `down()` stays this package's own.
 *
 * @deprecated 0.2.0 The migrations no longer call this: they carry `#[Destructive]` and the package
 *             registers `laranail/package-tools`' `GuardMigrations` listener, configured under
 *             `laranail.password-history.guard`. Still works, and reads the old
 *             `laranail.password-history.rollback.allowed` key, for a caller that reaches it
 *             directly. Frozen, not delegating: its message and its four-entry environment list
 *             are asserted by committed tests, and routing it through the new guard would change
 *             both. Earliest removal: 1.0.
 */
final class RollbackGuard
{
    /** @var list<string> */
    public const array DEFAULT_ENVIRONMENTS = Shared::DEFAULT_ENVIRONMENTS;

    private const string PACKAGE = 'laranail/password-history';

    private const string CONFIG_KEY = 'laranail.password-history.rollback.allowed';

    private const string ENV_VAR = 'LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED';

    /** @throws RuntimeException */
    public static function assertPermitted(string $operation): void
    {
        Shared::assertPermitted(
            operation: $operation,
            package: self::PACKAGE,
            configKey: self::CONFIG_KEY,
            envVar: self::ENV_VAR,
        );
    }

    public static function permitted(): bool
    {
        return Shared::permitted(self::CONFIG_KEY);
    }
}
