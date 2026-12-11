# Rollback

This package's `down()` methods refuse to run outside the environments that rebuild their schema as
part of normal work.

## Why

`php artisan migrate:rollback` is one keystroke from `php artisan migrate`, and these migrations
drop every archived password hash and every forced-change flag. The schema comes back on the next
migrate; the rows do not. An account flagged as breached silently stops being asked to change its
password, and nothing in the framework asks whether that was intended.

## What happens

Outside the environments that rebuild their schema, a rollback throws `MigrationRefused` before
anything is dropped. The refusal names the migration, the environment, what would be lost and how to
allow it:

> `laranail/password-history refuses to roll back 2026_12_11_000000_create_password_states_table
> during a rollback in the "production" environment: this drops the password state, including every
> forced-change flag, and the rows do not come back with the schema. Run it in local/localhost/dev/…,
> or set laranail.password-history.guard.rollback.allowed (LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED=true)
> if it really is intended. Take a backup first.`

The list of permitted environments is `MigrationGuard::DEFAULT_ENVIRONMENTS` in `laranail/package-tools`:
local machines (`local`, `dev`, `development`, …), automated tests (`test`, `testing`, `ci`, …) and
throwaway environments (`sandbox`, `scratch`, …). `testing` is on it because a suite rebuilds its
schema on every run. **`staging`, `uat`, `qa` and `demo` are never on it by default**: they are not
production, but they are shared and often hold data nobody can rebuild, so a refusal there says so and
names the key that opts in.

The three migrations carry no guard call. Each is marked `#[Destructive]` with what it drops, and the
package registers one `GuardMigrations` listener on the migrator's own `MigrationStarted` event, so
the refusal comes from the framework firing the event rather than from a line a future migration could
forget to include.

## Allowing it

```dotenv
LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED=true
```

That is the same variable as before the move to the shared guard. It feeds
`laranail.password-history.guard.rollback.allowed`, which the guard reads through `config()`, never
`env()`: `config:cache` is routine on exactly the servers where this matters, and `env()` reads null
once the configuration is cached — which would shut the escape hatch for the one operator who needs
it, at the worst possible moment. Take a backup first.

When the override is used outside an environment that rebuilds its schema, the guard writes a warning
to the log, in fixed English so it stays searchable.

## The forward direction

A destructive `migrate` is **not** guarded by default, because a destructive `up()` is an ordinary
part of a reviewed deploy. None of this package's `up()` methods is destructive, so nothing here sets
`destructiveUp`; `guard.migrate` exists so the key is present if one ever is, and
`LARANAIL_PASSWORD_HISTORY_MIGRATE_GUARDED=true` switches it on.

## What it does not cover

`migrate:fresh` and `db:wipe` drop tables without running migration code, so no migration event fires
and no migration guard can see them. Block those with `DB::prohibitDestructiveCommands()` in a
production-only provider; the two protections are complementary.

The rules live in `laranail/package-tools` (see its `migration-guard` page), so this package and
`laranail/authkit` share one implementation; this package supplies its own name, config block and
variable prefix.

---

[← Docs index](../../README.md#documentation)
