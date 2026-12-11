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
| `rollback.allowed` | `false` | Permits a destructive `migrate:rollback` (`LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED`) |
| `model` | `App\Models\User` | **Deprecated.** The user model (prune command + observer) |
| `password_column` | `password` | **Deprecated.** Column the observer watches |
| `record_on_save` | `false` | The opt-in observer |
| `connection` | `null` | Database connection |
| `on_store_error` | `'fail'` | `'fail'` = fail closed (default); `'degrade'` = report and pass |

## Two keys are deprecated, and both still work

`model` is no longer needed: the trait carries every registration, which retires the
separately-registered observer. `password_column` is answered by
`Authenticatable::getAuthPasswordName()`, which is on the contract, so a user model that renamed
its column needs no configuration. Both are still read where they are set, and removal is no
earlier than 1.0 — see [upgrading](upgrading.md).

## The failure policy

The failure policy is the one security decision here: `'fail'` rejects a password change when
history cannot be checked, because silently allowing a possibly-reused password is the worse
error. Opt into `'degrade'` only when availability genuinely outranks the reuse guarantee.

## Why the rollback hatch is a config key, not an env read

`rollback.allowed` is read through `config()`, never `env()`. `config:cache` is routine on
exactly the servers where a destructive rollback matters, and `env()` returns null once the
configuration is cached — which would shut the escape hatch for the one operator who needs it,
at the worst possible moment.

---

[← Docs index](../README.md#documentation)
