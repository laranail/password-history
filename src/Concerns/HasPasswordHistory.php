<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Simtabi\Laranail\PasswordHistory\Models\PasswordState;
use Simtabi\Laranail\PasswordHistory\Models\PasswordHistory;
use Simtabi\Laranail\PasswordHistory\Support\PasswordOrigin;
use Simtabi\Laranail\PasswordHistory\Support\PasswordSnapshot;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordStateStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryTimeline;

/**
 * For the User model, and the WHOLE integration: two relations, the record/check/prune helpers, the
 * per-account password facts, and every registration this package needs.
 *
 * Adding this trait is all a consumer does. No config edit, no `vendor:publish`, no migration
 * against their own `users` table, no observer to register — which is what retires the `model`
 * config key, and what the forced-change and chosen-password facts used to cost: two columns the
 * consumer had to add themselves, so every reader had to handle "the column is not there" as a
 * third state.
 *
 * Because a morph cannot cascade, the deletion purge is here too: removing a user removes their
 * credential history AND their state row, so nothing lingers past the account it belonged to (the
 * design's GDPR line).
 */
trait HasPasswordHistory
{
    public static function bootHasPasswordHistory(): void
    {
        static::deleted(function (Model $user): void {
            // Soft deletes keep the account and therefore the history; only
            // a real removal purges. forceDeleted() covers the soft path's
            // final deletion below.
            if (method_exists($user, 'isForceDeleting') && ! $user->isForceDeleting()) {
                return;
            }

            /** @var PasswordHistoryStore $store */
            $store = app(PasswordHistoryStore::class);
            $store->forget($user);

            if (method_exists($store, 'forgetState')) {
                $store->forgetState($user);
            }
        });

        // The recorder, previously a separately-registered observer reading the `model` config key.
        // Still gated by `record_on_save`, but now per model and automatic once the trait is on.
        static::updated(function (Model $user): void {
            if (config('laranail.password-history.record_on_save') !== true) {
                return;
            }

            // The column comes from the Authenticatable contract, which every user model answers,
            // not from config.
            $column = $user instanceof \Illuminate\Contracts\Auth\Authenticatable
                ? $user->getAuthPasswordName()
                : 'password';

            if (! $user->wasChanged($column)) {
                return;
            }

            $outgoing = $user->getOriginal($column);

            $store = app(PasswordHistoryStore::class);

            if ($store instanceof PasswordStateStore) {
                $store->passwordChanged($user, is_string($outgoing) ? $outgoing : null, PasswordOrigin::Chosen);

                return;
            }

            // A store written against v0.1.0 has no passwordChanged(); archive the outgoing hash
            // the way that version did rather than going without.
            if (is_string($outgoing) && $outgoing !== '') {
                $store->record($user, $outgoing);
            }
        });
    }

    /** @return MorphMany<PasswordHistory, $this> */
    public function passwordHistory(): MorphMany
    {
        return $this->morphMany(PasswordHistory::class, 'user');
    }

    /**
     * The per-account password facts. Eager-loadable with `with('passwordState')`.
     *
     * Prefer `passwordSnapshot()` for reading: it is never null, so no caller writes `?->`.
     *
     * @return MorphOne<PasswordState, $this>
     */
    public function passwordState(): MorphOne
    {
        return $this->morphOne(PasswordState::class, 'user');
    }

    /**
     * Append an already-hashed password. Idempotent against the newest
     * entry: recording the hash that is already history[0] — a double
     * submit, an observer racing an explicit call — records nothing.
     */
    public function recordPassword(string $hashed, PasswordOrigin $origin = PasswordOrigin::Chosen): void
    {
        /** @var PasswordHistoryStore $store */
        $store = app(PasswordHistoryStore::class);

        foreach ($store->recent($this, 1) as $newest) {
            if (hash_equals($newest, $hashed)) {
                return;
            }
        }

        $store->record($this, $hashed);

        // Stamp the facts about the password that is current now. `recordPassword()` archives a
        // hash that has stopped being current, so the incoming one is whatever the model holds.
        if ($store instanceof PasswordStateStore) {
            $store->passwordChanged($this, null, $origin);
        }
    }

    /** Every per-user password fact, in one value. Never null. */
    public function passwordSnapshot(): PasswordSnapshot
    {
        $store = app(PasswordHistoryStore::class);

        return $store instanceof PasswordStateStore ? $store->snapshot($this) : PasswordSnapshot::empty();
    }

    /** When the current password was set; null when nobody recorded it. */
    public function passwordSetAt(): ?CarbonImmutable
    {
        return $this->passwordSnapshot()->setAt;
    }

    /** Whether the account holder chose the current password, as opposed to it being generated. */
    public function hasChosenPassword(): bool
    {
        return $this->passwordSnapshot()->chosen();
    }

    /** @return bool true when this call flagged it, false when it was already flagged */
    public function requirePasswordChange(string $reason): bool
    {
        $store = app(PasswordHistoryStore::class);

        return $store instanceof PasswordStateStore && $store->requireChange($this, $reason);
    }

    public function clearPasswordChangeRequirement(): void
    {
        $store = app(PasswordHistoryStore::class);

        if ($store instanceof PasswordStateStore) {
            $store->clearChangeRequirement($this);
        }
    }

    public function passwordChangeRequired(): bool
    {
        return $this->passwordSnapshot()->changeRequired();
    }

    /**
     * When this account's password changed, newest first, from the archive ledger.
     *
     * @return list<CarbonImmutable>
     */
    public function passwordChangedAt(int $limit = 5): array
    {
        $store = app(PasswordHistoryStore::class);

        return $store instanceof PasswordHistoryTimeline ? $store->changedAt($this, $limit) : [];
    }

    /** Whether the PLAIN candidate matches any of the last $keep hashes or the live password. */
    public function hasUsedPassword(string $plain, ?int $keep = null): bool
    {
        $keep ??= $this->configuredKeep();

        $current = $this->getAuthPassword();

        if (is_string($current) && $current !== '' && Hash::check($plain, $current)) {
            return true;
        }

        /** @var PasswordHistoryStore $store */
        $store = app(PasswordHistoryStore::class);

        foreach ($store->recent($this, $keep) as $hash) {
            if (Hash::check($plain, $hash)) {
                return true;
            }
        }

        return false;
    }

    /** Trim to keep-N; returns rows removed. */
    public function prunePasswordHistory(?int $keep = null): int
    {
        /** @var PasswordHistoryStore $store */
        $store = app(PasswordHistoryStore::class);

        return $store->prune($this, $keep ?? $this->configuredKeep());
    }

    private function configuredKeep(): int
    {
        $keep = config('laranail.password-history.keep', 5);

        return is_int($keep) ? $keep : 5;
    }
}
