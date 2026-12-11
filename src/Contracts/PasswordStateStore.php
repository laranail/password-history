<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\PasswordHistory\Support\PasswordOrigin;
use Simtabi\Laranail\PasswordHistory\Support\PasswordSnapshot;

/**
 * The per-user password facts: when the current password was set, where it came from, and whether a
 * change has been forced.
 *
 * Kept apart from `PasswordHistoryStore` rather than added to it, so a store an application wrote
 * against v0.1.0 keeps compiling and keeps working -- the pattern `PasswordHistoryTimeline` already
 * established here. Callers check with `instanceof` and go without the capability when a bound store
 * does not offer it. The shipped Eloquent store implements all of them.
 *
 * Every value crossing this boundary that looks like a password is an ALREADY-HASHED password. This
 * interface never sees a plaintext one.
 */
interface PasswordStateStore
{
    /** Never null: an account with no row gets `PasswordSnapshot::empty()`. */
    public function snapshot(Authenticatable $user): PasswordSnapshot;

    /**
     * Record a password change as one atomic operation: archive the outgoing hash carrying the
     * `set_at`/`origin` of the password it was, stamp the state row with the new values, and prune
     * to keep-N -- in one transaction, so a caller cannot get the order wrong or half-apply it.
     *
     * @param ?string $outgoingHash the hash that has just stopped being current, already hashed;
     *                              null when there was none (a first password)
     */
    public function passwordChanged(
        Authenticatable $user,
        ?string $outgoingHash,
        PasswordOrigin $origin = PasswordOrigin::Chosen,
        ?CarbonImmutable $at = null,
    ): void;

    /** @return bool true when this call flagged it, false when it was already flagged */
    public function requireChange(Authenticatable $user, string $reason): bool;

    public function clearChangeRequirement(Authenticatable $user): void;

    /** The deletion purge: remove this account's state row. Returns rows removed. */
    public function forget(Authenticatable $user): int;
}
