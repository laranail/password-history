# Changelog

All notable changes to `laranail/password-history` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- **The migrations are guarded through `laranail/package-tools`' shared migration guard.** Each of the
  three carries `#[Destructive]` naming what it drops, and the provider registers one `GuardMigrations`
  listener on `MigrationStarted`, so the refusal comes from the migrator's own event instead of a call
  inside every `down()`. The override is the same variable, `LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED`,
  now feeding `laranail.password-history.guard.rollback.allowed`. The permitted environments grow from
  four to the shared sixteen; `staging`, `uat`, `qa` and `demo` are still refused. A destructive migrate
  is not guarded by default. See the removal below for the one action on upgrade, and [upgrading](docs/upgrading.md).

### Removed

- **`Support\RollbackGuard`** and the top-level **`rollback.allowed`** config key, superseded by the
  migration guard and `guard.rollback.allowed` in the same unreleased cycle, on the owner's instruction.
  Nothing in the family called the class once the migrations moved: measured across every laranail and
  simtabi package, the only remaining references were this package's own. **Action on upgrade**: if you
  set `rollback.allowed` to a literal `true` in a published config, move it to `guard.rollback.allowed`;
  the old key is ignored, so a rollback refuses rather than proceeds. Code calling the class directly
  must use `laranail/package-tools`' `Database\MigrationGuard`. `tests/Architecture/RemovedConfigKeysTest.php`
  fails if the class name or the key returns to `src`, `config` or `database`.
- The `model` and `password_column` config keys, deprecated one release ago, on the owner's
  instruction. Neither has a replacement in this package's config, because both restated
  something already available: the application's user model is `auth.providers.users.model`,
  which the framework already holds, and the password column is answered by
  `Authenticatable::getAuthPasswordName()` on the contract. The prune command gains `--model`
  to override the former; `PasswordChangeObserver` is unchanged and now registered from the auth
  provider's model. The pair is the case for the rule: the shipped `model` default was
  `App\Models\User`, so in any application whose user model sits elsewhere the key silently did
  not apply -- including this package's own test harness, which is why no test exercised it.
  `tests/Architecture/RemovedConfigKeysTest.php` fails if either name returns to `src`, `config`
  or `database`, and asserts the number of files it inspected. **Action on upgrade**: delete
  either key if you set it; see [upgrading](docs/upgrading.md) for the one case that needs more.

### Added

- **The package owns every per-user password fact.** A new `password_states` table holds one row per
  authenticatable — when the current password was set, whether the holder chose it or it was
  generated, and whether a change has been forced, with the reason. A consumer adds
  `HasPasswordHistory` and nothing else: no `vendor:publish`, no migration against their own `users`
  table, no observer to register. This replaces a published migration that added
  `password_set_at` and `password_change_required_at` to the consumer's `users` table, where every
  reader had to treat "the column is not there" as a third state. See
  [password state](docs/tools/password-state.md).
- `PasswordStateStore`, `PasswordHistoryTenancy` and `TenantResolver`, as separate interfaces
  discovered with `instanceof` rather than methods added to `PasswordHistoryStore` — so a store
  written against v0.1.0 keeps compiling and keeps working, and the trait degrades rather than
  claiming a flag it could not record.
- `Support\PasswordSnapshot` (never null) and `Support\PasswordOrigin`, plus the trait's
  `passwordState()` relation, `passwordSnapshot()`, `passwordSetAt()`, `hasChosenPassword()`,
  `requirePasswordChange()`, `clearPasswordChangeRequirement()`, `passwordChangeRequired()` and
  `passwordChangedAt()`.
- **`tenant_id` on both tables**, nullable, with `NullTenantResolver` (the default, storing NULL, so
  a non-tenant application is unchanged) and `UserColumnTenantResolver` for single-database
  tenancy. Plus `forgetTenant()`, so a tenant's deletion takes its credential history with it. Any
  other tenancy model writes one class: [multi-tenancy](docs/recipes/tenancy.md). The column is
  metadata, never a lookup key — the store's queries stay keyed on `(user_type, user_id)` so a
  purge with no tenancy context still finds every row.
- **The archive rows carry the facts of the password they hold**: nullable `set_at` and `origin`,
  copied off the state row as that password is superseded, so a row reads *set at `set_at`, origin
  `origin`, replaced at `created_at`*. The hashes still go backward only — a row appears once its
  password has stopped being current — because the archive "adds no new secret material" only while
  the live credential is never in it.
- **`laranail/package-tools` floor raised to `^0.1.18`**, which is where the shared `RollbackGuard`
  ships. Raised in the same change that starts depending on it, per the family rule — a
  `prefer-lowest` resolve on an older package-tools would otherwise find no such class. **This
  package cannot be released before package-tools `v0.1.18` exists.**
- **Both `down()` methods refuse a rollback** outside `local`/`development`/`dev`/`testing`, through
  the shared guard in `laranail/package-tools`. They drop every archived hash and clear every
  forced-change flag, so an account flagged as breached would silently stop being asked to change
  its password. Override with `LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED=true`; read through
  `config()`, never `env()`, so `config:cache` cannot shut the hatch. See
  [rollback](docs/tools/rollback.md).

- A `migrations` CI job running every migration up **and** down against a real MySQL 8.4 and
  PostgreSQL 17, which the family rule asks of a package shipping migrations. It asserts the live
  PDO driver matches the one it was told to use, so a leg whose environment never reached PHP
  fails rather than re-running the sqlite suite and reporting the driver as covered. It is a
  separate job on one PHP and one OS, so it adds two cells instead of tripling the existing
  matrix. `tests/TestCase.php` honours `DB_CONNECTION`.
- A docs-conformance guard, from `laranail/package-tools`' own `AssertsDocsConformance`, rather
  than a hand-rolled copy. It caught a pre-existing defect on its first run: `docs/tools/prune.md`
  opened with a code fence instead of a one-line summary.
- [Upgrading](docs/upgrading.md), covering the move off the published users-table migration, the
  backfill, and the full list of what still works unchanged.

### Fixed

- The atomicity guard asserted the transaction with a sqlite `RAISE(ABORT)` trigger, which is not
  portable SQL, so the suite failed on PostgreSQL and MySQL. A driver-independent assertion now
  records the transaction nesting level at each write and runs on every driver; the sqlite case is
  kept, gated, for the stronger rollback assertion it can make. Verified by removing the store's
  transaction: all three drivers go red.
- The forward-facts migration's `down()` dropped `tenant_id` without dropping its index first,
  so `migrate:rollback` failed on sqlite with *error in index
  password_histories_tenant_id_index after drop column*. MySQL and pgsql drop a column's index
  with the column, so the strictest driver dictates the order. Found by the new per-driver
  migration test on its first run — no amount of sqlite logic testing would have reached it,
  because nothing else rolls back.

### Deprecated

- `laranail.password-history.model` — nothing needs it. The trait carries every registration, which
  retires the separately-registered observer. Still honoured where it is set; removal no earlier
  than 1.0.
- `laranail.password-history.password_column` — `Authenticatable::getAuthPasswordName()` answers
  this itself, so a user model that renamed its column is handled without configuration. Still
  honoured where it is set; removal no earlier than 1.0.

### Changed

- The password-histories migration creates its table only when it is missing, so running it twice, or on a database that already
  has the table, is safe. File name unchanged, so nothing runs again.

## [0.1.1] - 2026-12-10

### Changed

- **Test credentials are generated at run time.** Every password the suite used to spell out is now
  `TestCredentials::password('<purpose>')`, so no literal a secret scanner would report reaches the
  repository, and `tests/Architecture/NoLiteralCredentialsTest.php` fails on any literal added
  later. The `laranail/package-tools` floor is now `^0.1.10`, and a second check keeps every purpose
  passed to `TestCredentials` a single plain word, since a secret scanner reads a compound purpose
  as the password itself.

### Fixed

- **A moved tag no longer leaves its GitHub release unpublished.** Deleting a tag reverts its release
  to a *draft*, and moving `v0.1.0` goes through a delete-then-push wherever `git push --force` is
  unavailable. `gh release edit` leaves that flag exactly as it finds it, so the run that follows the
  move goes **green** having republished nothing: correct tag, invisible release. Nothing else reports
  that state either — the tag resolves, `composer` installs, and the tag-currency check passes, because
  none of them reads the release. Measured 2026-11-08 in `laranail/validation-js`, whose release had to
  be published by hand. `release.yml` now passes `--draft=false`, and
  `tests/ReleaseWorkflowTest.php` fails if any workflow's `gh release edit` drops it.
- **Windows CI installs the current PHP patch.** setup-php reused the PHP the Windows image
  ships (8.5.11) after 8.5.12 fixed a security issue, so `roave/security-advisories` refused
  to install and every pull request failed its Windows legs. The step now passes
  sets setup-php's `update` (an environment variable) off Linux, so it upgrades to the latest patch.
- **`suggest` named `laranail/validation ^1.0`, which resolves nothing.** `v1.0.0` was withdrawn in the floor-to-`v0.1.0` reset; the only tag on the remote is the moving `v0.1.0`, so the suggestion now reads `^0.1`. Composer never resolves a suggestion, so no CI run could catch it.

### Added

- **`Contracts\PasswordHistoryTimeline`: when each remembered password was replaced.**
  `changedAt($user, $limit)` returns the times, newest first, as `CarbonImmutable`, and never a
  hash, so an account page or an audit can show password changes without reading credential
  material. It is a separate interface so a store written against v0.1.0 still compiles; the
  shipped `EloquentPasswordHistoryStore` implements it. Asked for by `laranail/authkit`, which
  reports the times on its password endpoint.

- The `phpstan` workflow also runs `composer pint` (`laranail-pint --test` against the shared
  config). Nothing in CI checked formatting before, so a pull request could merge unformatted.

## v0.1.0 - 2026-08-24

Initial release.

### Added

- `Rules\UnusedPassword` — rejects a candidate matching any of the user's last N password
  hashes OR the live current one. Resolves the user from the constructor, the authenticated
  request, or a form field (admin resets); with nobody to resolve (signup) it passes by
  design. A history-store failure **fails closed** by default (`on_store_error => 'degrade'`
  opts into availability), and the failure message never reveals which password matched.
- `Concerns\HasPasswordHistory` — the relation, idempotent `recordPassword()`,
  `hasUsedPassword()`, `prunePasswordHistory()`, and the deletion purge: removing a user
  removes their credential history (soft deletes keep it until the force delete).
- `Contracts\PasswordHistoryStore` with the Eloquent default store (`singletonIf`, so an
  application-bound store wins). `record()` prunes inline to keep-N — pruning is a privacy
  control, not optional hygiene.
- `Observers\PasswordChangeObserver`, opt-in via `record_on_save`: archives the OLD hash when
  the password column actually changes, and nothing otherwise.
- `laranail::password-history.prune {--user=} {--keep=}` — the schedulable keep-N sweep.
- The morph-based `password_histories` migration, the `laranail-password-history::`
  translations, the flat `laranail.password-history.*` config, and a live-registry naming
  guard.
- The guarded bridge onto `laranail/validation`'s `password()` builder: `->notReused()`
  appears when the validator is installed and the validator knows nothing of this package.

[Unreleased]: https://github.com/laranail/password-history/compare/v0.1.0...HEAD
