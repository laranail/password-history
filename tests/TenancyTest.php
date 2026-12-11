<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Simtabi\Laranail\PasswordHistory\Tests\Fixtures\User;
use Simtabi\Laranail\PasswordHistory\Models\PasswordState;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\PasswordHistory\Models\PasswordHistory;
use Simtabi\Laranail\PasswordHistory\Support\PasswordOrigin;
use Simtabi\Laranail\PasswordHistory\Contracts\TenantResolver;
use Simtabi\Laranail\PasswordHistory\Tenancy\NullTenantResolver;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordStateStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryTenancy;
use Simtabi\Laranail\PasswordHistory\Tenancy\UserColumnTenantResolver;

function tenantUser(string $email, ?string $tenant): User
{
    if (! Schema::hasColumn('users', 'tenant_id')) {
        Schema::table('users', static fn (Blueprint $table) => $table->string('tenant_id')->nullable());
    }

    return User::create([
        'email'     => $email,
        'password'  => Hash::make(TestCredentials::password('current')),
        'tenant_id' => $tenant,
    ]);
}

function useUserColumnResolver(): void
{
    config()->set('laranail.password-history.tenancy.resolver', UserColumnTenantResolver::class);
    app()->forgetInstance(TenantResolver::class);
    app()->forgetInstance(PasswordHistoryStore::class);
    app()->forgetInstance(PasswordStateStore::class);
}

it('stores NULL by default, so nothing about a non-tenant application changes', function (): void {
    expect(app(TenantResolver::class))->toBeInstanceOf(NullTenantResolver::class);

    $user = tenantUser('alice@example.com', 'acme');
    app(PasswordStateStore::class)->passwordChanged($user, Hash::make(TestCredentials::password('former')), PasswordOrigin::Chosen);

    // The user carries a tenant and the default resolver still writes NULL: a non-tenant
    // application opts in, it is not opted in for it.
    expect(DB::table('password_states')->whereNull('tenant_id')->count())->toBe(1)
        ->and(DB::table('password_histories')->whereNull('tenant_id')->count())->toBe(1);
});

it('stamps the tenant off the user column when that resolver is configured', function (): void {
    useUserColumnResolver();

    $user = tenantUser('alice@example.com', 'acme');
    app(PasswordStateStore::class)->passwordChanged($user, Hash::make(TestCredentials::password('former')), PasswordOrigin::Chosen);

    expect(PasswordState::query()->value('tenant_id'))->toBe('acme')
        ->and(PasswordHistory::query()->value('tenant_id'))->toBe('acme');
});

it('takes a tenant deletion through both tables, and leaves other tenants alone', function (): void {
    useUserColumnResolver();

    foreach ([['a@example.com', 'acme'], ['b@example.com', 'acme'], ['c@example.com', 'globex']] as [$email, $tenant]) {
        $user = tenantUser($email, $tenant);
        app(PasswordStateStore::class)->passwordChanged($user, Hash::make(TestCredentials::password('former')), PasswordOrigin::Chosen);
    }

    $store = app(PasswordHistoryStore::class);

    // Narrowed before the assertion: `app()` answers mixed, and `expect(mixed)` cannot resolve its
    // template type -- so the capability check has to be a real instanceof, not only an expectation.
    expect($store instanceof PasswordHistoryTenancy)->toBeTrue();
    assert($store instanceof PasswordHistoryTenancy);

    // 2 states + 2 archived hashes for acme.
    expect($store->forgetTenant('acme'))->toBe(4);

    expect(PasswordState::query()->count())->toBe(1)
        ->and(PasswordHistory::query()->count())->toBe(1)
        ->and(PasswordState::query()->value('tenant_id'))->toBe('globex');
});

it('purges and prunes a row written under another tenant context', function (): void {
    // tenant_id is metadata, never a lookup key: the store's own queries stay keyed on
    // (user_type, user_id). If any of them filtered on the active tenant, rows written under a
    // different context would survive the account they belong to -- which is the whole purge.
    useUserColumnResolver();

    $user = tenantUser('alice@example.com', 'acme');

    foreach (['first', 'second', 'third'] as $purpose) {
        app(PasswordStateStore::class)->passwordChanged($user, Hash::make(TestCredentials::password($purpose)), PasswordOrigin::Chosen);
    }

    expect(PasswordHistory::query()->count())->toBe(3);

    // The tenancy context goes away entirely -- a queued purge, a console command, another tenant.
    config()->set('laranail.password-history.tenancy.resolver', NullTenantResolver::class);
    app()->forgetInstance(TenantResolver::class);
    app()->forgetInstance(PasswordHistoryStore::class);
    app()->forgetInstance(PasswordStateStore::class);

    expect($user->prunePasswordHistory(1))->toBe(2);

    $user->delete();

    expect(PasswordHistory::query()->count())->toBe(0)
        ->and(PasswordState::query()->count())->toBe(0);
});

it('falls back to the shipped resolver rather than silently un-scoping a tenant', function (): void {
    // A misconfigured resolver must not become "every row is tenantless".
    config()->set('laranail.password-history.tenancy.resolver', 'Not\\A\\Real\\Class');
    app()->forgetInstance(TenantResolver::class);

    expect(app(TenantResolver::class))->toBeInstanceOf(NullTenantResolver::class);

    config()->set('laranail.password-history.tenancy.resolver', User::class);
    app()->forgetInstance(TenantResolver::class);

    expect(app(TenantResolver::class))->toBeInstanceOf(NullTenantResolver::class);
});

it('reads an integer tenant key as readily as a string one', function (): void {
    useUserColumnResolver();

    $resolver = app(TenantResolver::class);
    $user = tenantUser('alice@example.com', null);

    expect($resolver->currentTenantId($user))->toBeNull();

    $user->forceFill(['tenant_id' => 41])->save();

    expect($resolver->currentTenantId($user))->toBe('41');

    $user->forceFill(['tenant_id' => ''])->save();

    // An empty string is not a tenant -- the control for the cast above.
    expect($resolver->currentTenantId($user))->toBeNull();
});
