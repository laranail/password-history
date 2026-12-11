<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\QueryException;
use Simtabi\Laranail\PasswordHistory\Tests\Fixtures\User;
use Simtabi\Laranail\PasswordHistory\Models\PasswordState;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\PasswordHistory\Models\PasswordHistory;
use Simtabi\Laranail\PasswordHistory\Support\PasswordOrigin;
use Simtabi\Laranail\PasswordHistory\Support\PasswordSnapshot;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordStateStore;

function user(string $email = 'alice@example.com'): User
{
    return User::create(['email' => $email, 'password' => Hash::make(TestCredentials::password('current'))]);
}

function store(): PasswordStateStore
{
    return app(PasswordStateStore::class);
}

/* ------------------------------------------------------------------ *
 * Guard 1: out of the box. The consumer adds a trait and nothing else.
 * ------------------------------------------------------------------ */

it('answers every password fact without a single column on the users table', function (): void {
    // The whole point of the design: these facts used to be columns a consumer added to their own
    // users table through a published migration. If either column is here, the package has gone
    // back to leaking its installation into the application's schema.
    expect(Schema::hasColumn('users', 'password_set_at'))->toBeFalse()
        ->and(Schema::hasColumn('users', 'password_change_required_at'))->toBeFalse()
        ->and(Schema::hasTable('password_states'))->toBeTrue();

    $user = user();

    // An account with no state row answers with facts, not nulls-to-be-interpreted.
    expect($user->passwordSnapshot())->toBeInstanceOf(PasswordSnapshot::class)
        ->and($user->passwordChangeRequired())->toBeFalse()
        ->and($user->hasChosenPassword())->toBeFalse()
        ->and($user->passwordSetAt())->toBeNull();

    expect($user->requirePasswordChange('breached'))->toBeTrue()
        ->and($user->fresh()->passwordChangeRequired())->toBeTrue();
});

it('exposes the state as an eager-loadable relation', function (): void {
    $user = user();
    $user->requirePasswordChange('admin');

    $loaded = User::with('passwordState')->findOrFail($user->getKey());

    expect($loaded->relationLoaded('passwordState'))->toBeTrue()
        ->and($loaded->passwordState)->toBeInstanceOf(PasswordState::class)
        ->and($loaded->passwordState->getAttribute('change_required_reason'))->toBe('admin');
});

/* ------------------------------------------------------------------ *
 * Guard 4: one row per account, and the NULL-tenant hole.
 * ------------------------------------------------------------------ */

it('keeps exactly one state row per account however many times it is written', function (): void {
    $user = user();

    // Repeated writes through every path that touches the row.
    $user->requirePasswordChange('breached');
    store()->passwordChanged($user, null, PasswordOrigin::Chosen);
    store()->passwordChanged($user, Hash::make(TestCredentials::password('former')), PasswordOrigin::Generated);
    $user->requirePasswordChange('admin');
    $user->clearPasswordChangeRequirement();

    expect(PasswordState::query()->count())->toBe(1);

    // The hole the tenancy requirement exposed: tenant_id is NULL for every row in a non-tenant
    // installation, and NULL is not equal to NULL in a unique index. Had tenant_id been part of
    // the unique, every write above would have added a row and this count would be 5.
    $rows = DB::table('password_states')->whereNull('tenant_id')->count();

    expect($rows)->toBe(1);
});

it('refuses a second state row for the same account at the database level', function (): void {
    $user = user();
    $user->requirePasswordChange('breached');

    // The index is the enforcement, not a check the store performs -- so assert the database
    // refuses, not that the store declined to ask.
    expect(static fn () => DB::table('password_states')->insert([
        'user_type'  => $user->getMorphClass(),
        'user_id'    => $user->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
});

it('keeps separate rows for separate accounts', function (): void {
    // The control for the two cases above: an index that refused everything would pass them both.
    user('alice@example.com')->requirePasswordChange('breached');
    user('bob@example.com')->requirePasswordChange('breached');

    expect(PasswordState::query()->count())->toBe(2);
});

/* ------------------------------------------------------------------ *
 * Guards 5 and 7: atomicity, and per-password lifetimes.
 * ------------------------------------------------------------------ */

it('archives the outgoing hash with the facts of the password it was', function (): void {
    $user = user();

    $firstSetAt = CarbonImmutable::parse('2026-01-05 09:00:00');
    store()->passwordChanged($user, null, PasswordOrigin::Generated, $firstSetAt);

    expect($user->passwordSetAt()?->toDateTimeString())->toBe('2026-01-05 09:00:00')
        ->and($user->hasChosenPassword())->toBeFalse();

    // The generated password is superseded by a chosen one.
    $outgoing = Hash::make(TestCredentials::password('former'));
    $secondSetAt = CarbonImmutable::parse('2026-03-17 14:30:00');
    store()->passwordChanged($user, $outgoing, PasswordOrigin::Chosen, $secondSetAt);

    $archived = PasswordHistory::query()->latest('id')->firstOrFail();

    // The archive row describes the password IT holds: set when the first one was set, origin
    // generated, replaced at created_at. Not the password that replaced it.
    expect($archived->getAttribute('hash'))->toBe($outgoing)
        ->and(CarbonImmutable::instance($archived->getAttribute('set_at'))->toDateTimeString())->toBe('2026-01-05 09:00:00')
        ->and($archived->getAttribute('origin'))->toBe(PasswordOrigin::Generated->value);

    // And the state row now describes the new one.
    expect($user->fresh()->passwordSetAt()?->toDateTimeString())->toBe('2026-03-17 14:30:00')
        ->and($user->fresh()->hasChosenPassword())->toBeTrue();
});

it('never lets an archived hash equal the live credential', function (): void {
    // The security property the whole backward-ledger decision rests on: the package's standing
    // claim that it "adds no new secret material" is true only because the current hash is never
    // in this table. A forward-recording ledger would break this assertion.
    $user = user();

    foreach (['first', 'second', 'third'] as $purpose) {
        $outgoing = $user->getAuthPassword();
        $user->forceFill(['password' => Hash::make(TestCredentials::password($purpose))])->save();
        store()->passwordChanged($user, is_string($outgoing) ? $outgoing : null, PasswordOrigin::Chosen);
    }

    $live = $user->fresh()->getAuthPassword();
    $archived = PasswordHistory::query()->pluck('hash')->all();

    expect($archived)->toHaveCount(3)            // non-vacuity: it really did archive
        ->and($archived)->not->toContain($live);
});

it('wraps both writes in one transaction, on every driver', function (): void {
    $user = user();

    // Driver-independent: record the transaction nesting level at the moment each write to the
    // package's own tables is issued. A store that opens no transaction of its own issues them at
    // level 0. This is the assertion that travels -- the rollback case below can only be injected
    // with sqlite-specific SQL.
    $levels = [];
    DB::listen(function ($query) use (&$levels): void {
        if (str_contains($query->sql, 'password_histories') || str_contains($query->sql, 'password_states')) {
            $levels[] = DB::transactionLevel();
        }
    });

    store()->passwordChanged($user, Hash::make(TestCredentials::password('former')), PasswordOrigin::Chosen);

    // Non-vacuity first: an empty list would satisfy every assertion below it.
    expect($levels)->not->toBeEmpty()
        ->and(min($levels))->toBeGreaterThan(0);
});

it('writes the archive row and the state row together or not at all', function (): void {
    $user = user();
    store()->passwordChanged($user, null, PasswordOrigin::Chosen);

    $before = PasswordHistory::query()->count();
    $stateBefore = PasswordState::query()->value('origin');

    // Make the SECOND write fail at the driver, after the archive row has been written. An outer
    // DB::transaction() here would prove nothing -- it would roll the archive row back whether or
    // not the store opens a transaction of its own, which is exactly how this assertion first
    // passed against a store with the transaction removed.
    DB::statement('CREATE TRIGGER refuse_state_write BEFORE UPDATE ON password_states BEGIN SELECT RAISE(ABORT, \'state write refused\'); END');

    try {
        // A concrete class, not Throwable: class_exists() is false for an interface, so Pest would
        // match it as a message substring and the assertion would pass on any exception message.
        expect(static fn () => store()->passwordChanged($user, Hash::make(TestCredentials::password('former')), PasswordOrigin::Generated))
            ->toThrow(QueryException::class, 'state write refused');
    } finally {
        DB::statement('DROP TRIGGER refuse_state_write');
    }

    // The archive write was rolled back with the state write: no row can describe a password that
    // the state row does not know was superseded.
    expect(PasswordHistory::query()->count())->toBe($before)
        ->and(PasswordState::query()->value('origin'))->toBe($stateBefore);
})->skip(
    fn (): bool => DB::connection()->getDriverName() !== 'sqlite',
    'The failure is injected with a sqlite trigger (RAISE(ABORT)), which is not portable SQL. '
    . 'The transaction-level assertion above carries this property on every driver.',
);

/* ------------------------------------------------------------------ *
 * The forced-change flag.
 * ------------------------------------------------------------------ */

it('reports whether the call was the one that flagged it', function (): void {
    $user = user();

    expect($user->requirePasswordChange('breached'))->toBeTrue()
        ->and($user->requirePasswordChange('admin'))->toBeFalse();

    // The reason of the first flag stands; a second caller does not overwrite it.
    expect($user->passwordSnapshot()->changeRequiredReason)->toBe('breached');
});

it('clears the forced change when a new password is set', function (): void {
    $user = user();
    $user->requirePasswordChange('breached');

    expect($user->passwordChangeRequired())->toBeTrue();

    store()->passwordChanged($user, Hash::make(TestCredentials::password('former')), PasswordOrigin::Chosen);

    expect($user->fresh()->passwordChangeRequired())->toBeFalse()
        ->and($user->fresh()->passwordSnapshot()->changeRequiredReason)->toBeNull();
});

it('keeps the reason, which used to be announced and thrown away', function (): void {
    $user = user();
    $user->requirePasswordChange('breached');

    expect($user->passwordSnapshot()->changeRequiredReason)->toBe('breached');

    $user->clearPasswordChangeRequirement();

    expect($user->fresh()->passwordChangeRequired())->toBeFalse();
});

/* ------------------------------------------------------------------ *
 * The deletion purge now takes the state row too.
 * ------------------------------------------------------------------ */

it('purges the state row with the account, not just the history', function (): void {
    $user = user();
    $user->requirePasswordChange('breached');
    store()->passwordChanged($user, Hash::make(TestCredentials::password('former')), PasswordOrigin::Chosen);

    expect(PasswordState::query()->count())->toBe(1)
        ->and(PasswordHistory::query()->count())->toBe(1);

    $user->delete();

    expect(PasswordState::query()->count())->toBe(0)
        ->and(PasswordHistory::query()->count())->toBe(0);
});
