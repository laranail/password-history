<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Hash;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\PasswordHistory\Tests\Fixtures\User;
use Simtabi\Laranail\PasswordHistory\Models\PasswordState;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\PasswordHistory\Support\PasswordSnapshot;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordStateStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;

/**
 * Guard 6: a store an application wrote against v0.1.0 implements PasswordHistoryStore and nothing
 * else. It must keep compiling and keep working -- which is why the new facts are separate
 * interfaces discovered with `instanceof`, not extra methods on the one every consumer implemented.
 */
final class V010Store implements PasswordHistoryStore
{
    /** @var list<string> */
    public array $recorded = [];

    public function recent(Authenticatable $user, int $keep): iterable
    {
        return array_slice(array_reverse($this->recorded), 0, $keep);
    }

    public function record(Authenticatable $user, string $hash): void
    {
        $this->recorded[] = $hash;
    }

    public function prune(Authenticatable $user, int $keep): int
    {
        $removed = max(0, count($this->recorded) - $keep);
        $this->recorded = array_slice($this->recorded, $removed);

        return $removed;
    }

    public function forget(Authenticatable $user): int
    {
        $count = count($this->recorded);
        $this->recorded = [];

        return $count;
    }
}

beforeEach(function (): void {
    app()->instance(PasswordHistoryStore::class, new V010Store);
    app()->forgetInstance(PasswordStateStore::class);
});

/** The bound legacy store, typed: `app()` answers mixed, which loses every assertion below. */
function legacyStore(): V010Store
{
    $store = app(PasswordHistoryStore::class);

    assert($store instanceof V010Store);

    return $store;
}

function legacyUser(): User
{
    return User::create(['email' => 'alice@example.com', 'password' => Hash::make(TestCredentials::password('current'))]);
}

it('is not mistaken for a state store', function (): void {
    // Non-vacuity for everything below: if this were somehow a PasswordStateStore, the degraded
    // paths would never be exercised and every assertion in this file would pass trivially.
    expect(legacyStore())->not->toBeInstanceOf(PasswordStateStore::class);
});

it('keeps the v0.1.0 surface working unchanged', function (): void {
    $user = legacyUser();
    $former = TestCredentials::password('former');

    $user->recordPassword(Hash::make($former));

    expect(legacyStore()->recorded)->toHaveCount(1)
        ->and($user->hasUsedPassword($former))->toBeTrue()
        ->and($user->hasUsedPassword(TestCredentials::password('novel')))->toBeFalse();

    expect($user->prunePasswordHistory(0))->toBe(1);
});

it('answers the new facts with the empty snapshot instead of failing', function (): void {
    $user = legacyUser();

    expect($user->passwordSnapshot())->toBeInstanceOf(PasswordSnapshot::class)
        ->and($user->passwordSnapshot()->known())->toBeFalse()
        ->and($user->passwordSetAt())->toBeNull()
        ->and($user->hasChosenPassword())->toBeFalse()
        ->and($user->passwordChangeRequired())->toBeFalse()
        ->and($user->passwordChangedAt())->toBe([]);
});

it('reports that it could not flag a change rather than pretending it did', function (): void {
    $user = legacyUser();

    // false, because nothing recorded it -- not true-and-silently-lost, which would let a caller
    // believe a breached account had been flagged.
    expect($user->requirePasswordChange('breached'))->toBeFalse()
        ->and($user->passwordChangeRequired())->toBeFalse();

    $user->clearPasswordChangeRequirement();

    expect(PasswordState::query()->count())->toBe(0);
});

it('still archives the outgoing hash on save when opted in', function (): void {
    config()->set('laranail.password-history.record_on_save', true);

    $user = legacyUser();
    $outgoing = $user->getAuthPassword();

    $user->forceFill(['password' => Hash::make(TestCredentials::password('next'))])->save();

    // The trait falls back to record() for a store with no passwordChanged().
    expect(legacyStore()->recorded)->toBe([$outgoing]);
});
