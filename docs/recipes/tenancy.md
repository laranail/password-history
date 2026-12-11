# Multi-tenancy

Stamp a tenant on every archived hash and state row, so a tenant's deletion can take its credential
history with it.

## Single-database tenancy

A `tenant_id` column on the user model is all this needs:

```php
// config/laranail-password-history.php
'tenancy' => [
    'resolver'    => UserColumnTenantResolver::class,
    'user_column' => 'tenant_id',
],
```

The default is `NullTenantResolver`, which stores NULL — so a non-tenant application behaves exactly
as it did before `tenant_id` existed, and opts in rather than being opted in.

## Any other tenancy model

Write the one class rather than reaching for an adapter. There is no shipped adapter for
`stancl/tenancy` and friends on purpose: shipping one means depending on that package's API and
tracking it.

```php
final class AmbientTenantResolver implements TenantResolver
{
    public function currentTenantId(?Authenticatable $user = null): ?string
    {
        return tenant()?->getTenantKey() === null ? null : (string) tenant()->getTenantKey();
    }
}
```

Bind it, and your binding wins regardless of provider order:

```php
$this->app->singleton(TenantResolver::class, AmbientTenantResolver::class);
```

**Tenant-per-database needs no resolver at all.** Each tenant's connection has its own
`password_states` and `password_histories`, so the rows are already separated; leave the default.

## Deleting a tenant

```php
app(PasswordHistoryStore::class)->forgetTenant('acme');          // both tables
php artisan laranail::password-history.prune --tenant=acme       // keep-N within one tenant
```

Check the capability first if an application may have bound its own store:

```php
if ($store instanceof PasswordHistoryTenancy) { … }
```

## Two things not to do

**Do not filter this package's queries on the tenant.** The store's own queries stay keyed on
`(user_type, user_id)`. The tenant is resolved at write time and stamped on the row; nothing reads
it to find rows. A purge months later, from a console command or a queue with no tenancy context,
must still find every row belonging to the account — filtering would leave rows surviving the
account they belong to, which is the whole point of the purge.

**Do not add `tenant_id` to the unique index.** NULL is not equal to NULL in a unique index, so it
would accept unlimited duplicate state rows for every non-tenant installation. See
[password state](../tools/password-state.md) for the measurement.

---

[← Docs index](../../README.md#documentation)
