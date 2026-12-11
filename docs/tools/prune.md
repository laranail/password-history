# `laranail::password-history.prune`

Trims archived password history to the newest keep-N, for every user or for one.

```
php artisan laranail::password-history.prune {--user=} {--keep=} {--tenant=}
```

Trims every user's history (or one user's, `--user=<id>`) to the newest keep-N. The store
already prunes inline on record, so this sweep exists for history written before the package,
imported data, or a lowered `keep`. Schedulable:

```php
Schedule::command('laranail::password-history.prune')->daily();
```

## One tenant at a time

`--tenant=<id>` restricts the sweep to rows stamped with that tenant, for an installation that
switched tenancy on. It is additive: without it the sweep covers every row, which is what a
purge running with no tenancy context needs. See [multi-tenancy](../recipes/tenancy.md).

---

[← Docs index](../../README.md#documentation)
