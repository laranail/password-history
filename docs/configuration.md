# Configuration

All keys live under the flat `laranail.password-history.*`; the publishable file is
`config/laranail-password-history.php`.

| Key | Default | Meaning |
|---|---|---|
| `keep` | `5` | Previous passwords remembered and forbidden (`LARANAIL_PASSWORD_HISTORY_KEEP`) |
| `store` | `EloquentPasswordHistoryStore::class` | The `PasswordHistoryStore` binding |
| `table` | `password_histories` | Histories table |
| `states_table` | `password_states` | The per-user state table |
| `tenancy.resolver` | `NullTenantResolver::class` | Resolves the tenant stamped on each row; the default stores NULL |
| `tenancy.user_column` | `tenant_id` | Column `UserColumnTenantResolver` reads off the user model |
| `guard.rollback.guarded` | `true` | Whether a rollback is refused outside the permitted environments |
| `guard.rollback.allowed` | `false` | Permits a destructive `migrate:rollback` (`LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED`) |
| `guard.rollback.environments` | `MigrationGuard::DEFAULT_ENVIRONMENTS` | Environments a rollback is permitted in |
| `guard.migrate.guarded` | `false` | Whether a destructive migrate is refused (`LARANAIL_PASSWORD_HISTORY_MIGRATE_GUARDED`) |
| `guard.migrate.allowed` | `false` | Permits it when guarded (`LARANAIL_PASSWORD_HISTORY_MIGRATE_ALLOWED`) |
| `guard.migrate.environments` | `MigrationGuard::DEFAULT_ENVIRONMENTS` | Environments a guarded migrate is permitted in |
| `rollback.allowed` | `false` | **Deprecated 0.2.0.** Superseded by `guard.rollback.allowed`, which reads the same variable; only the frozen `Support\RollbackGuard` still reads it |
| `record_on_save` | `false` | The opt-in observer |
| `connection` | `null` | Database connection |
| `on_store_error` | `'fail'` | `'fail'` = fail closed (default); `'degrade'` = report and pass |

## Two keys were removed, and nothing replaces them here

`model` and `password_column` are gone as of 0.1.2. Neither has a replacement in this file,
because both restated something already available elsewhere:

| Removed key | Where the answer comes from now |
|---|---|
| `model` | `auth.providers.users.model` — the application's own auth config, which already names its user model. The prune command takes `--model` to override it. |
| `password_column` | `$user->getAuthPasswordName()`, declared on `Illuminate\Contracts\Auth\Authenticatable`, so every user model answers it and a renamed column needs no configuration. |

A key that restates what the framework or a contract already holds is a hidden input, and this
pair showed why: the shipped `model` default was `App\Models\User`, so in any application whose
user model sits elsewhere the key silently did not apply — including this package's own test
harness, which is why no test ever exercised it. See [upgrading](upgrading.md) for the move.

## The failure policy

The failure policy is the one security decision here: `'fail'` rejects a password change when
history cannot be checked, because silently allowing a possibly-reused password is the worse
error. Opt into `'degrade'` only when availability genuinely outranks the reuse guarantee.

## Why the rollback hatch is a config key, not an env read

`guard.rollback.allowed` is read through `config()`, never `env()`. `config:cache` is routine on
exactly the servers where a destructive rollback matters, and `env()` returns null once the
configuration is cached — which would shut the escape hatch for the one operator who needs it,
at the worst possible moment.

---

[← Docs index](../README.md#documentation)
