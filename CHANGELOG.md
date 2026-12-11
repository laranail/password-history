# Changelog

All notable changes to `laranail/password-history` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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
