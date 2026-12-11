<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Support;

use Carbon\CarbonImmutable;

/**
 * Every per-user password fact, in one value. Returned by
 * `PasswordStateStore::snapshot()` and `$user->passwordSnapshot()`, and **never null**: an account
 * with no state row gets `empty()`, so no caller writes `?->` and no accessor can answer "I do not
 * know whether this is installed".
 *
 * That last point is the whole reason this class exists rather than a nullable model. The facts it
 * carries used to live in columns a consumer had to add to its own `users` table, so every reader
 * had to answer three states -- true, false, and "the column is not there" -- and the installation
 * step leaked into the API. Here the third state is gone: `chosen()` and `changeRequired()` return
 * `bool`, not `?bool`.
 *
 * `setAt` describes the password that is current **now**. An archived row carries its own `set_at`
 * for the password it holds, which is a different password; neither value is a copy of the other.
 */
final readonly class PasswordSnapshot
{
    public function __construct(
        public ?CarbonImmutable $setAt = null,
        public ?PasswordOrigin $origin = null,
        public ?CarbonImmutable $changeRequiredAt = null,
        public ?string $changeRequiredReason = null,
        public ?string $tenantId = null,
    ) {}

    /** The snapshot of an account with no state row: everything unknown, nothing required. */
    public static function empty(): self
    {
        return new self;
    }

    /** Whether the account holder chose the current password, as opposed to it being generated. */
    public function chosen(): bool
    {
        return $this->origin === PasswordOrigin::Chosen;
    }

    /** Whether a password change has been forced and not yet satisfied. */
    public function changeRequired(): bool
    {
        return $this->changeRequiredAt instanceof CarbonImmutable;
    }

    /** Whether anything is known about the current password at all. */
    public function known(): bool
    {
        return $this->setAt instanceof CarbonImmutable || $this->origin instanceof PasswordOrigin;
    }
}
