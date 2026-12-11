# Upgrading

What changes when the package starts owning its own password state, and what keeps working
untouched.

## From the published users-table migration

Before, a consumer who wanted `password_set_at` or `password_change_required_at` published a
migration that added those columns to their own `users` table. Because that step was optional,
every reader had to treat *the column is not there* as a third state beside true and false, and
`laranail/authkit` probed for it with `hasColumn()` on nine call sites.

Now the package owns a `password_states` table and the trait is the whole integration:

```php
use Simtabi\Laranail\PasswordHistory\Concerns\HasPasswordHistory;

class User extends Authenticatable
{
    use HasPasswordHistory;
}
```

```bash
composer update laranail/password-history
php artisan migrate
```

Nothing to publish, no observer to register, no migration against your own `users` table.

### If you already ran that published migration

**Leave the columns where they are.** This package neither reads nor writes them, and nothing
here drops them — removing a column from your own `users` table is your decision, not an upgrade
step. Backfill the state rows from them when you want the history to start populated:

```php
User::query()->whereNotNull('password_set_at')->eachById(function (User $user): void {
    $user->passwordState()->updateOrCreate([], [
        'set_at'                 => $user->password_set_at,
        'change_required_at'     => $user->password_change_required_at,
        'origin'                 => null,   // unknown for a backfilled row
    ]);
});
```

`origin` stays null on a backfilled row, because nothing recorded whether the holder chose that
password or it was generated. `hasChosenPassword()` answers `false` for an unknown origin, so
treat a backfill as *unknown*, not as *chosen*.

## The package-tools floor moved to `^0.1.18`

The rollback guard is shared with `laranail/authkit`, so it lives in `laranail/package-tools`.
A `prefer-lowest` resolve on an older package-tools finds no such class, so the floor is raised
in the same release that depends on it. `composer update` handles it; a pinned lockfile needs
`composer update laranail/package-tools`.

## The rollback guard moved to the shared migration guard, and the old one is gone

The migrations no longer call a guard from their `down()` methods. Each is marked `#[Destructive]`,
and the package registers `laranail/package-tools`' `GuardMigrations` listener on the migrator's
`MigrationStarted` event. What an operator sees:

| Before | After |
|---|---|
| `RuntimeException` from a call inside `down()` | `MigrationRefused` (still a `RuntimeException`) from the migrator's event |
| four permitted environments | the shared sixteen: local, test and throwaway names; `staging`, `uat` and `qa` still refused |
| `rollback.allowed` | `guard.rollback.allowed`, **same variable**: `LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED` |

**Removed**: the `Support\RollbackGuard` class and the top-level `rollback.allowed` config key. The class
was one release old and nothing in the family called it once the migrations moved, which was checked
across every laranail and simtabi package before it was deleted.

**Action on upgrade**: none if you set the variable in the environment file. If you edited a published
`config/laranail-password-history.php` and set `rollback.allowed` to `true` there, move it to
`guard.rollback.allowed`; the old key is ignored, so a literal `true` left under it refuses a rollback
rather than permitting one, which is the safe direction to fail in. If your own code calls
`Simtabi\Laranail\PasswordHistory\Support\RollbackGuard`, it will no longer resolve: use
`laranail/package-tools`' `Database\MigrationGuard` instead.

## `migrate:rollback` now refuses outside development

Both of this package's `down()` methods throw outside `local`, `development`, `dev` and
`testing`. They drop every archived hash and clear every forced-change flag, so an account
flagged as breached would silently stop being asked to change its password. Set
`LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED=true` if it really is intended, and take a backup
first. See [rollback](tools/rollback.md).

## Nothing in the v0.1.0 surface changed

| Still works, unchanged | Note |
|---|---|
| `PasswordHistoryStore` | Not widened. The new facts are separate interfaces found with `instanceof` |
| A store you wrote yourself | Keeps compiling and keeps working; the trait degrades rather than claiming a flag it could not record |
| `recordPassword($hash)` | `$origin` is an added optional parameter |
| `hasUsedPassword()`, `changedAt()` | Untouched |
| `UnusedPassword` | Untouched |
| `PasswordChangeObserver` | Behaviour untouched; now registered from `auth.providers.users.model`, and reads its column from the contract |
| The `laranail::password-history.prune` command | Gains `--tenant`; otherwise unchanged |

A store bound before this release keeps being used. `requirePasswordChange()` returns `false`
against such a store rather than reporting a flag it had nowhere to write, and
`passwordSnapshot()` returns the empty snapshot.

## Two config keys were removed

Deprecated in 0.1.1 and removed in 0.1.2. **If you set either, delete it** — nothing reads it now.

| Removed key | Why | What to do |
|---|---|---|
| `model` | It restated `auth.providers.users.model`, which the framework already holds. Three readers, and the one in `UnusedPassword` passed the rule *silently* when the key was wrong. | Nothing, if your auth config names your user model (it does by default). Pass `--model` to the prune command to override. |
| `password_column` | `Authenticatable::getAuthPasswordName()` is on the contract, so every user model answers it. | Nothing. A renamed column is handled without configuration. |

**One case needs action**: an application that set `model` to a class *other* than its
`auth.providers.users.model`, and relied on `record_on_save` observing that other class. The
observer now attaches to the auth provider's model. Add `HasPasswordHistory` to the other model,
or register `PasswordChangeObserver` on it yourself — the class is unchanged and still supported.

## Tenancy is opt-in and off by default

`tenant_id` is nullable on both tables and the default resolver stores NULL, so a non-tenant
application behaves exactly as it did before the column existed. See
[multi-tenancy](recipes/tenancy.md) to switch it on.

---

[← Docs index](../README.md#documentation)
