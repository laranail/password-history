# Architecture

Small package, four deliberate shapes.

## Why the user side is a morph, not a foreign key

Applications with several authenticatable models (users, admins) share one histories table. A
morph cannot cascade, so the GDPR purge lives in the trait instead: deleting a user (the real
deletion — soft deletes keep the account and its history) removes every archived hash. No
orphaned credential material outlives its account.

## Why the check is a loop of `Hash::check()`

bcrypt/argon salts differ per hash, so `WHERE hash = ?` is impossible — the candidate must be
verified against each stored hash individually. That loop is also the timing-safe path; the
package never caches the plaintext or a weakened digest to "speed it up".

## Why a store failure fails closed

A password change is a security operation. If history cannot be read, passing the candidate
silently voids the reuse guarantee at exactly the moment it matters; failing the validation
with a retriable message costs one attempt. The application can invert this
(`on_store_error => 'degrade'`) where availability wins — the choice is explicit, never
ambient.

## Why the store is a contract

`PasswordHistoryStore` is the seam: an existing table, a different schema, an external
credential service — implement four methods and the rule, trait and command follow. The
Eloquent default binds `singletonIf`, so an application binding always wins regardless of
provider order.

## Why two tables, not one

`password_states` holds one row per authenticatable; `password_histories` holds many. Folding
them into one table needs a discriminator column plus a partial unique index, and no portable
migration expresses that across sqlite, mysql and pgsql at once.

The state is **not** derived from the newest archive row either, which is the other obvious
saving. `change_required_at` has to be settable on an account with no archive row at all — a
legacy account, or an administrator flagging someone on their first day — so a derived state
would have nowhere to put it.

The cost is that `set_at` appears in both tables with different owners, and that is deliberate:
on the state row it describes the password that is current now, and on an archive row it
describes the password *that row holds*, copied across as that password was superseded. An
archive row therefore reads *set at `set_at`, origin `origin`, replaced at `created_at`* — a
complete per-password lifetime. Neither value is a copy of the other.

## Why the ledger holds no live hash

The archive records a password only once it has **stopped** being current. This is what makes
the package's standing claim — that the archive adds no new secret material — true rather than
merely reassuring: a forward-recording ledger would make the table a continuous mirror of the
live credential, and a side table routinely has a different access profile from `users`, whether
that is an analytics replica, a backup on its own retention schedule, or a per-tenant export.

A test asserts no archived hash equals `users.password`, so the property is enforced rather than
documented.

## Why `tenant_id` is not in the unique index

NULL is not equal to NULL in a unique index. Including a nullable tenant column would therefore
accept unlimited duplicate state rows for the default, non-tenant installation — the common case,
and the one nobody would think to test. The measurement, the two controls behind it, and the
sqlite/pgsql-versus-MySQL asymmetry in how `ON CONFLICT` pins the index are in
[password state](tools/password-state.md).

The tenant is also never read to find rows. It is resolved at write time and stamped on the row;
the store's own queries stay keyed on `(user_type, user_id)`, so a purge running months later from
a console command or a queue with no tenancy context still finds every row belonging to the
account.

## What this package is not

Not a strength check (that is `laranail/password-tools`), not a breach check (that is
`laranail/validation`'s `uncompromised()`), and not a signup rule — with no user to have a
history, the rule passes by design.

---

[← Docs index](../README.md#documentation)
