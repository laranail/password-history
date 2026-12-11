# Rollback

This package's `down()` methods refuse to run outside the environments that rebuild their schema as
part of normal work.

## Why

`php artisan migrate:rollback` is one keystroke from `php artisan migrate`, and these migrations
drop every archived password hash and every forced-change flag. The schema comes back on the next
migrate; the rows do not. An account flagged as breached silently stops being asked to change its
password, and nothing in the framework asks whether that was intended.

## What happens

Outside `local`, `development`, `dev` and `testing`, a rollback throws:

> `laranail/password-history refuses to drop the archived password hashes in the "production"
> environment: this destroys data, and the rows do not come back with the schema. Roll back in
> local/development/dev/testing, or set LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED=true if it
> really is intended -- take a backup first.`

`testing` is on the list because a suite rebuilds its schema on every run.

## Allowing it

```dotenv
LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED=true
```

The guard reads `laranail.password-history.rollback.allowed` through `config()`, never `env()`:
`config:cache` is routine on exactly the servers where this matters, and `env()` reads null once
the configuration is cached — which would shut the escape hatch for the one operator who needs it,
at the worst possible moment. Take a backup first.

The rules live in `laranail/package-tools`, so this package and `laranail/authkit` share one
implementation; this package supplies its own name, config key and variable name.

---

[← Docs index](../../README.md#documentation)
