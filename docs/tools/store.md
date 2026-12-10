# The store contract

`Contracts\PasswordHistoryStore` is the seam every component speaks.

```php
interface PasswordHistoryStore
{
    /** @return iterable<string> newest first, at most $keep */
    public function recent(Authenticatable $user, int $keep): iterable;
    public function record(Authenticatable $user, string $hash): void;
    public function prune(Authenticatable $user, int $keep): int;
    public function forget(Authenticatable $user): int;
}
```

Every value crossing the boundary is an already-hashed password — no implementation may
receive or return plaintext.

The default `EloquentPasswordHistoryStore` persists to the shipped morph model and prunes
inline on `record()` (keep-N is a privacy bound, enforced even when the sweep command never
runs). Bind your own implementation in a provider — the package's `singletonIf` defers to it.

## When each password was replaced

`Contracts\PasswordHistoryTimeline` answers when, without a single hash:

```php
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryTimeline;

$store = app(PasswordHistoryStore::class);

if ($store instanceof PasswordHistoryTimeline) {
    $times = $store->changedAt($user, 5); // list<CarbonImmutable>, newest first
}
```

A row is written when its password stops being current, so each time is a password change. The
interface is separate from the store contract so a store written for v0.1.0 keeps working; the
shipped Eloquent store implements both, and a custom store adds it when it keeps the times.

---

[← Docs index](../../README.md#documentation)
