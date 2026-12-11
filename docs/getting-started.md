# Getting started

The rule guards password CHANGES; the trait records them. Signup is deliberately out of
scope — a brand-new user has no history, so the rule passes and first-password quality is a
strength rule's job.

## 1. The trait

```php
use Simtabi\Laranail\PasswordHistory\Concerns\HasPasswordHistory;

class User extends Authenticatable
{
    use HasPasswordHistory;
}
```

## 2. The rule on the change form

```php
use Simtabi\Laranail\PasswordHistory\Rules\UnusedPassword;

$validated = $request->validate([
    'password' => ['required', 'string', 'confirmed', new UnusedPassword()],
]);
```

The rule resolves the authenticated user by default and rejects a candidate matching the
CURRENT password or any of the last N archived hashes.

## 3. Record on accept — one call

```php
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordStateStore;
use Simtabi\Laranail\PasswordHistory\Support\PasswordOrigin;

$outgoing = $user->password;                                  // the hash being replaced
$user->update(['password' => Hash::make($validated['password'])]);

app(PasswordStateStore::class)->passwordChanged($user, $outgoing, PasswordOrigin::Chosen);
```

Validate first, persist, then record. Recording before acceptance would poison history with a
rejected candidate.

`passwordChanged()` is one call so a caller cannot half-apply a change: it archives the outgoing
hash carrying the `set_at` and `origin` of the password it *was*, stamps the state row with the
new values, clears any forced-change flag, and prunes to keep-N — in one transaction on the one
connection both tables share.

Pass `PasswordOrigin::Generated` when your application generated the password rather than the
holder choosing it, which is what makes `hasChosenPassword()` meaningful afterwards.

### The older two-step flow still works

```php
$user->recordPassword($old);                                  // archive AFTER acceptance
```

`recordPassword()` is unchanged, idempotent against the newest entry, and prunes inline to
keep-N. It archives the hash without touching the state row, so `passwordSetAt()` will not
advance — prefer `passwordChanged()` in new code.

## 4. Reading and forcing

```php
$user->passwordSetAt();                  // ?CarbonImmutable
$user->hasChosenPassword();              // bool -- chosen, as opposed to generated
$user->passwordChangeRequired();         // bool

$user->requirePasswordChange('breached in a third-party dump');
$user->clearPasswordChangeRequirement();
```

`passwordSnapshot()` returns all of it at once and is never null, so there is no third
"the column is not there" state to handle. Eager-load it with `with('passwordState')`.

A store written against v0.1.0 cannot record a forced change, so `requirePasswordChange()`
returns `false` there rather than claiming a flag it had nowhere to write.

Apps that cannot touch their reset flow can opt into recording on save instead
([Configuration](configuration.md), `record_on_save`, off by default).

## With laranail/validation

```php
FluentRule::password()->min(12)->uncompromised()->notReused();
```

The `->notReused()` macro appears when this package is installed; the validator itself has no
knowledge of it.

---

[← Docs index](../README.md#documentation)
