<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Stores;

use DateTimeInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\PasswordHistory\Models\PasswordHistory;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryTimeline;

/**
 * The default store over the shipped model. `record()` prunes inline to
 * keep-N — pruning is a privacy control, not optional hygiene (§3.4 of
 * the design): keep-N bounds how long old credential hashes linger, and
 * an app that never schedules the command still gets the bound.
 */
final class EloquentPasswordHistoryStore implements PasswordHistoryStore, PasswordHistoryTimeline
{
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
        $model = new PasswordHistory([
            'user_type'  => $user instanceof Model ? $user->getMorphClass() : $user::class,
            'user_id'    => $user->getAuthIdentifier(),
            'hash'       => $hash,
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

    /** @return Builder<PasswordHistory> */
    private function query(Authenticatable $user): Builder
    {
        return PasswordHistory::query()
            ->where('user_type', $user instanceof Model ? $user->getMorphClass() : $user::class)
            ->where('user_id', $user->getAuthIdentifier());
    }
}
