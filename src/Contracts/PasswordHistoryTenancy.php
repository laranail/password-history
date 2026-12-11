<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Contracts;

/**
 * Per-tenant deletion. A capability, discovered with `instanceof`, so a store written before
 * tenancy existed keeps working.
 *
 * A tenant's deletion should take its credential history with it -- the same line the
 * user-deletion purge already draws.
 */
interface PasswordHistoryTenancy
{
    /** Remove every archived hash and state row stamped with this tenant. Returns rows removed. */
    public function forgetTenant(string $tenantId): int;
}
