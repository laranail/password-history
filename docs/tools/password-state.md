# Password state

Every per-account password fact — when the current password was set, where it came from, and
whether a change has been forced — in one table this package owns, reachable through one trait.

## What the consumer does

```php
use Simtabi\Laranail\PasswordHistory\Concerns\HasPasswordHistory;

class User extends Authenticatable
{
    use HasPasswordHistory;
}
```

That is the whole integration. No `vendor:publish`, no migration against the application's own
`users` table, no observer to register, no config edit.

This replaces a published migration that added `password_set_at` and `password_change_required_at`
to the consumer's `users` table. Because that migration was optional, every reader had to handle
three states — true, false, and *the column is not there* — so the installation step leaked into
the API. `passwordSnapshot()` returns a value object that is never null, and `chosen()` and
`changeRequired()` return `bool`.

## The surface

| Call | Answers |
|---|---|
| `$user->passwordSnapshot()` | `PasswordSnapshot`, never null |
| `$user->passwordSetAt()` | `?CarbonImmutable` |
| `$user->hasChosenPassword()` | `bool` — chosen, as opposed to generated |
| `$user->requirePasswordChange($reason)` | `bool` — true when **this call** flagged it |
| `$user->clearPasswordChangeRequirement()` | — |
| `$user->passwordChangeRequired()` | `bool` |
| `$user->passwordChangedAt($limit)` | `list<CarbonImmutable>`, newest first, from the ledger |
| `$user->passwordState()` | `MorphOne<PasswordState>`, for `with('passwordState')` |

A password change is one call, so a caller cannot half-apply it:

```php
app(PasswordStateStore::class)->passwordChanged($user, $outgoingHash, PasswordOrigin::Chosen);
```

It archives the outgoing hash carrying the `set_at` and `origin` of the password it *was*, stamps
the state row with the new values, clears any forced-change flag, and prunes to keep-N — in one
transaction on the one connection both tables share.

## Two tables, and why

`password_states` holds one row per authenticatable; `password_histories` holds many. Folding them
needs a discriminator column plus a partial unique index, and no portable migration gives that
across sqlite, mysql and pgsql.

The state is **not** derived from the newest archive row, because `change_required_at` must be
settable on an account with no archive row at all — a legacy account, or an administrator flagging
someone on day one.

### `set_at` has two owners, deliberately

`PasswordState::set_at` describes the password that is current **now**. A `PasswordHistory` row's
`set_at` describes the password **that row holds**, copied off the state row as that password was
superseded — so an archive row reads *set at `set_at`, origin `origin`, replaced at `created_at`*,
a complete per-password lifetime. Neither value is a copy of the other.

### The ledger never holds a live credential

The hashes go backward only: a row appears in `password_histories` when its password has **stopped**
being current. The package's standing claim that the archive "adds no new secret material" is true
only because of this — a forward-recording ledger would make the table a mirror of the live
credential, and a side table routinely has a different access profile from `users` (an analytics
replica, a backup on another retention schedule, a per-tenant export). A test asserts no archived
hash equals `users.password`.

## One row per account, and the index that enforces it

`unique(user_type, user_id)`. The store upserts against it rather than checking first, because a
check is a race.

`tenant_id` is deliberately **not** in that index. NULL is not equal to NULL in a unique index
(standard SQL; PostgreSQL gained `NULLS NOT DISTINCT` only in 15, MySQL has no equivalent), so
including a nullable column would accept unlimited duplicate rows for the default, non-tenant
installation — the common case, and the one nobody would think to test. Measured with `sqlite3`:
three identical inserts with a NULL tenant were all accepted by
`UNIQUE (tenant_id, user_type, user_id)`, while the same index refused a duplicate once the tenant
was a real value.

The store's upsert names `('user_type', 'user_id')` as its conflict target, so the index and that
call site must agree. On sqlite and pgsql they are forced to — changing the index makes every write
fail with *ON CONFLICT clause does not match any PRIMARY KEY or UNIQUE constraint*. On MySQL it is
**not** forced, because `ON DUPLICATE KEY UPDATE` ignores the stated columns and uses whatever
unique keys exist, so the same mistake would silently duplicate rows. That asymmetry is why the
index is pinned by a test.

## Capabilities, not a wider contract

`PasswordHistoryStore` is unchanged. The new facts are separate interfaces —
`PasswordStateStore`, `PasswordHistoryTenancy`, `PasswordHistoryTimeline` — discovered with
`instanceof`, so a store an application wrote against v0.1.0 keeps compiling and keeps working. The
trait degrades: `requirePasswordChange()` returns `false` rather than claiming a flag it could not
record, and `passwordSnapshot()` returns the empty snapshot.

## Rolling back

Both `down()` methods refuse outside `local`, `development`, `dev` and `testing` — they drop every
archived hash and clear every forced-change flag, and an account flagged as breached would silently
stop being asked to change its password. See [rollback](rollback.md).

---

[← Docs index](../../README.md#documentation)
