<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Simtabi\Laranail\PasswordHistory\Tests\Fixtures\User;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryTimeline;

function timelineUser(string $email): User
{
    return User::create([
        'email'    => $email,
        'password' => Hash::make(TestCredentials::password('current')),
    ]);
}

function timeline(): PasswordHistoryTimeline
{
    $store = app(PasswordHistoryStore::class);

    if (! $store instanceof PasswordHistoryTimeline) {
        throw new LogicException('The bound store keeps no change times.');
    }

    return $store;
}

it('is answered by the shipped store', function (): void {
    expect(app(PasswordHistoryStore::class))->toBeInstanceOf(PasswordHistoryTimeline::class);
});

it('says when each remembered password was replaced, newest first', function (): void {
    config()->set('laranail.password-history.keep', 10);
    $user = timelineUser('ama@example.com');
    $store = app(PasswordHistoryStore::class);

    $this->travelTo(CarbonImmutable::parse('2026-01-05 09:00:00'));
    $store->record($user, Hash::make(TestCredentials::password('first')));
    $this->travelTo(CarbonImmutable::parse('2026-03-17 14:30:00'));
    $store->record($user, Hash::make(TestCredentials::password('second')));

    $times = timeline()->changedAt($user, 10);

    expect($times)->toHaveCount(2)
        ->and($times[0])->toBeInstanceOf(CarbonImmutable::class)
        ->and($times[0]->toDateTimeString())->toBe('2026-03-17 14:30:00')
        ->and($times[1]->toDateTimeString())->toBe('2026-01-05 09:00:00');
});

it('returns times only, never a hash', function (): void {
    $user = timelineUser('ama@example.com');
    app(PasswordHistoryStore::class)->record($user, Hash::make(TestCredentials::password('former')));

    $times = timeline()->changedAt($user, 5);

    expect($times)->toHaveCount(1)
        ->and($times)->each->toBeInstanceOf(DateTimeInterface::class);
});

it('stops at the limit and answers nothing for a limit of zero', function (): void {
    config()->set('laranail.password-history.keep', 10);
    $user = timelineUser('ama@example.com');
    $store = app(PasswordHistoryStore::class);

    foreach (['first', 'second', 'former'] as $purpose) {
        $store->record($user, Hash::make(TestCredentials::password($purpose)));
    }

    expect(timeline()->changedAt($user, 2))->toHaveCount(2)
        ->and(timeline()->changedAt($user, 0))->toBe([]);
});

it('reads only the account asked about', function (): void {
    $ama = timelineUser('ama@example.com');
    $kofi = timelineUser('kofi@example.com');
    app(PasswordHistoryStore::class)->record($kofi, Hash::make(TestCredentials::password('foreign')));

    expect(timeline()->changedAt($ama, 5))->toBe([])
        ->and(timeline()->changedAt($kofi, 5))->toHaveCount(1);
});
