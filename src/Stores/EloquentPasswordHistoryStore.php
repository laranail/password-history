<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Stores;

use DateTimeInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\PasswordHistory\Models\PasswordState;
use Simtabi\Laranail\PasswordHistory\Models\PasswordHistory;
use Simtabi\Laranail\PasswordHistory\Support\PasswordOrigin;
use Simtabi\Laranail\PasswordHistory\Contracts\TenantResolver;
use Simtabi\Laranail\PasswordHistory\Support\PasswordSnapshot;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordStateStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryTenancy;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryTimeline;

/**
 * The default store over the shipped models. `record()` prunes inline to
 * keep-N — pruning is a privacy control, not optional hygiene (§3.4 of
 * the design): keep-N bounds how long old credential hashes linger, and
 * an app that never schedules the command still gets the bound.
 *
 * **`tenant_id` is metadata, never a lookup key here.** Every query below stays keyed on
 * `(user_type, user_id)` and must not filter on the tenant. Filtering would break the deletion
 * purge and the prune sweep for any row written under a tenancy context that is not the active
 * one — rows would survive the account they belong to. `forgetTenant()` is the one method that
 * reads the column, and it is a deletion by tenant, not a scoping of anything else.
 */
final class EloquentPasswordHistoryStore implements PasswordHistoryStore, PasswordHistoryTenancy, PasswordHistoryTimeline, PasswordStateStore
{
    public function __construct(private readonly TenantResolver $tenants) {}

    public function recent(Authenticatable $user, int $keep): iterable
    {
        $hashes = $this->query($user)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($keep)
            ->pluck('hash')
            ->all();

        return array_values(array_filter($hashes, is_string(...)));
    }

    public function record(Authenticatable $user, string $hash): void
    {
        // The forward facts come off the state row, because they describe the password this hash
        // WAS, not the one replacing it. A nullable miss is correct for a legacy account.
        $state = $this->state($user);

        $model = new PasswordHistory([
            'user_type'  => $this->morphType($user),
            'user_id'    => $user->getAuthIdentifier(),
            'hash'       => $hash,
            'set_at'     => $state?->getAttribute('set_at'),
            'origin'     => $state?->getAttribute('origin'),
            'tenant_id'  => $state?->getAttribute('tenant_id') ?? $this->tenants->currentTenantId($user),
            'created_at' => now(),
        ]);
        $model->save();

        $keep = config('laranail.password-history.keep', 5);
        $this->prune($user, is_int($keep) ? $keep : 5);
    }

    public function prune(Authenticatable $user, int $keep): int
    {
        $keepIds = $this->query($user)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(0, $keep))
            ->pluck('id')
            ->all();

        $deleted = $this->query($user)
            ->when($keepIds !== [], fn (Builder $query) => $query->whereNotIn('id', $keepIds))
            ->delete();

        return is_numeric($deleted) ? (int) $deleted : 0;
    }

    public function changedAt(Authenticatable $user, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $times = $this->query($user)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('created_at')
            ->all();

        return array_values(array_map(
            static fn (DateTimeInterface $time): CarbonImmutable => CarbonImmutable::instance($time),
            array_filter($times, static fn (mixed $time): bool => $time instanceof DateTimeInterface),
        ));
    }

    public function forget(Authenticatable $user): int
    {
        $deleted = $this->query($user)->delete();

        return is_numeric($deleted) ? (int) $deleted : 0;
    }

    public function snapshot(Authenticatable $user): PasswordSnapshot
    {
        $state = $this->state($user);

        if (! $state instanceof PasswordState) {
            return PasswordSnapshot::empty();
        }

        $setAt = $state->getAttribute('set_at');
        $requiredAt = $state->getAttribute('change_required_at');
        $reason = $state->getAttribute('change_required_reason');
        $tenant = $state->getAttribute('tenant_id');

        return new PasswordSnapshot(
            setAt: $setAt instanceof DateTimeInterface ? CarbonImmutable::instance($setAt) : null,
            origin: PasswordOrigin::tryParse($state->getAttribute('origin')),
            changeRequiredAt: $requiredAt instanceof DateTimeInterface ? CarbonImmutable::instance($requiredAt) : null,
            changeRequiredReason: is_string($reason) ? $reason : null,
            tenantId: is_string($tenant) ? $tenant : null,
        );
    }

    public function passwordChanged(
        Authenticatable $user,
        ?string $outgoingHash,
        PasswordOrigin $origin = PasswordOrigin::Chosen,
        ?CarbonImmutable $at = null,
    ): void {
        $at ??= CarbonImmutable::now();

        // One transaction, on the one connection both tables share. A crash between the archive
        // write and the state write would otherwise leave a state row describing a password with no
        // archive row behind it.
        PasswordState::query()->getConnection()->transaction(function () use ($user, $outgoingHash, $origin, $at): void {
            if (is_string($outgoingHash) && $outgoingHash !== '') {
                $this->record($user, $outgoingHash);
            }

            // upsert against unique(user_type, user_id), never firstOrCreate: the index is the
            // enforcement, not a check a race can slip past.
            PasswordState::query()->upsert(
                [[
                    'user_type' => $this->morphType($user),
                    'user_id'   => $user->getAuthIdentifier(),
                    'tenant_id' => $this->tenants->currentTenantId($user),
                    'set_at'    => $at,
                    'origin'    => $origin->value,
                    // A new password satisfies a forced change, so the flag clears with it.
                    'change_required_at'     => null,
                    'change_required_reason' => null,
                    'created_at'             => $at,
                    'updated_at'             => $at,
                ]],
                ['user_type', 'user_id'],
                ['tenant_id', 'set_at', 'origin', 'change_required_at', 'change_required_reason', 'updated_at'],
            );
        });
    }

    public function requireChange(Authenticatable $user, string $reason): bool
    {
        $state = $this->state($user);

        if ($state instanceof PasswordState && $state->getAttribute('change_required_at') !== null) {
            return false;
        }

        $now = CarbonImmutable::now();

        PasswordState::query()->upsert(
            [[
                'user_type'              => $this->morphType($user),
                'user_id'                => $user->getAuthIdentifier(),
                'tenant_id'              => $state?->getAttribute('tenant_id') ?? $this->tenants->currentTenantId($user),
                'set_at'                 => $state?->getAttribute('set_at'),
                'origin'                 => $state?->getAttribute('origin'),
                'change_required_at'     => $now,
                'change_required_reason' => $reason,
                'created_at'             => $state?->getAttribute('created_at') ?? $now,
                'updated_at'             => $now,
            ]],
            ['user_type', 'user_id'],
            ['change_required_at', 'change_required_reason', 'updated_at'],
        );

        return true;
    }

    public function clearChangeRequirement(Authenticatable $user): void
    {
        $this->stateQuery($user)->update([
            'change_required_at'     => null,
            'change_required_reason' => null,
            'updated_at'             => CarbonImmutable::now(),
        ]);
    }

    public function forgetTenant(string $tenantId): int
    {
        $hashes = PasswordHistory::query()->where('tenant_id', $tenantId)->delete();
        $states = PasswordState::query()->where('tenant_id', $tenantId)->delete();

        return (is_numeric($hashes) ? (int) $hashes : 0) + (is_numeric($states) ? (int) $states : 0);
    }

    /** The state row's own purge, called by the trait's deletion hook alongside the archive purge. */
    public function forgetState(Authenticatable $user): int
    {
        $deleted = $this->stateQuery($user)->delete();

        return is_numeric($deleted) ? (int) $deleted : 0;
    }

    private function state(Authenticatable $user): ?PasswordState
    {
        return $this->stateQuery($user)->first();
    }

    /** @return Builder<PasswordState> */
    private function stateQuery(Authenticatable $user): Builder
    {
        return PasswordState::query()
            ->where('user_type', $this->morphType($user))
            ->where('user_id', $user->getAuthIdentifier());
    }

    /** @return Builder<PasswordHistory> */
    private function query(Authenticatable $user): Builder
    {
        return PasswordHistory::query()
            ->where('user_type', $this->morphType($user))
            ->where('user_id', $user->getAuthIdentifier());
    }

    private function morphType(Authenticatable $user): string
    {
        return $user instanceof Model ? $user->getMorphClass() : $user::class;
    }
}
