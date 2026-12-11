# Installation

The package installs from the laranail VCS repositories and ships three migrations.

## Requirements

| Dimension | Supported |
|---|---|
| PHP | `^8.4.1 \|\| ^8.5` |
| Laravel | `^13.0` |
| `laranail/package-tools` | `^0.1.18` (the shared rollback guard) |
| Database | sqlite, mysql, pgsql |

The schema uses no driver-specific column type or index feature: `morphs`, a `string(64)` index,
one composite unique and `timestamps`, all portable. **CI currently runs the suite on sqlite
only**, so mysql and pgsql are supported by construction rather than proven on every commit.

That gap is worth knowing about for one specific reason. The store upserts against the
`(user_type, user_id)` unique index, and sqlite and pgsql *force* the index and the call site to
agree — changing the index makes every write fail loudly. MySQL's `ON DUPLICATE KEY UPDATE`
ignores the stated columns and uses whatever unique keys exist, so there the same mistake would
silently duplicate rows instead. The index is pinned by a test for that reason, and
[password state](tools/password-state.md) carries the measurement.

## Install

laranail packages resolve through git VCS repositories, not Packagist. Add the transitive
closure to your root `composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/laranail/password-history" },
        { "type": "vcs", "url": "https://github.com/laranail/package-tools" },
        { "type": "vcs", "url": "https://github.com/laranail/console" }
    ]
}
```

```bash
composer require laranail/password-history
php artisan migrate
```

The migrations create `password_histories` and `password_states`, and add this package's own
forward-fact columns to the first (names and connection configurable). Each creates its table
only when it is missing, so running them against a database that already has one is safe.

`migrate:rollback` is refused outside development, because it drops every archived hash — see
[rollback](tools/rollback.md).

Publish the config when defaults need changing:

```bash
php artisan vendor:publish --tag=laranail::password-history-config
```

---

[← Docs index](../README.md#documentation)
