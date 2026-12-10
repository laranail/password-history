# Release

Each release gets its own number, from 0.1.1 on: a `vX.Y.Z` tag on the merge commit of a pull
request whose last commit renames `## [Unreleased]` to `## [X.Y.Z] - <date>`, with `vX.Y.Z-rc.N`
first where a release wants a trial. A tag is never moved, deleted or reused once pushed, because
Composer and every consumer's cache keep what it first pointed at; the next change gets the next
number. Consumers on `^0.1` pick up each release on `composer update`. `release.yml` builds the
GitHub release body from the CHANGELOG section matching the tag, so a tag with no section fails.

Until 0.1.1 this package followed the org's single-moving-tag model, one `v0.1.0` that moved with
each change. That tag stays where it is.

**Moving a tag by delete-then-push, as `v0.1.0` once was — the route wherever `git push --force` is unavailable — reverts its
release to a *draft*, and `gh release edit` leaves that flag as it finds it**, so `release.yml` passes
`--draft=false`. Without it the run goes green having republished nothing, and nothing else reports it: the
tag resolves, `composer` installs, and the tag-currency check passes, because none of them reads the release.
So read it after a move:

```bash
gh release view v0.1.0 --repo laranail/password-history --json isDraft,publishedAt
```

`tests/ReleaseWorkflowTest.php` fails if any workflow's `gh release edit` drops the flag.

---

[← Docs index](../README.md#documentation)
