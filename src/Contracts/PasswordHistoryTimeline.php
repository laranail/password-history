<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * When a user's remembered passwords were replaced, for an account page or an audit, without
 * handing out a single hash.
 *
 * Kept apart from `PasswordHistoryStore` so a store written against v0.1.0 keeps compiling: a
 * caller checks for this interface and goes without the times when a store does not offer them.
 * The shipped Eloquent store implements both.
 */
interface PasswordHistoryTimeline
{
    /**
     * When each remembered password was replaced, newest first, at most $limit. A row is written
     * at the moment its password stops being current, so each time is a password change.
     *
     * @return list<CarbonImmutable>
     */
    public function changedAt(Authenticatable $user, int $limit): array;
}
