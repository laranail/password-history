<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Hash;
use Simtabi\Laranail\PasswordHistory\Tests\Fixtures\User;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\PasswordHistory\Models\PasswordHistory;
use Simtabi\Laranail\PasswordHistory\Observers\PasswordChangeObserver;

/**
 * The trait's `static::updated()` recorder and `PasswordChangeObserver` both write on the same
 * event. The provider used to put the observer on the configured model whenever `record_on_save`
 * was true, so a model carrying the trait and named by that key archived every change twice. No
 * test saw it because the shipped default for the key was `App\Models\User`, which never matches
 * the fixture -- the hidden input silently did not apply.
 */
it('archives one row per password change, not one per recorder', function (): void {
    config()->set('laranail.password-history.record_on_save', true);

    // Exactly the state the provider's registerObserver() produced in a real application.
    User::observe(PasswordChangeObserver::class);

    $user = User::create([
        'email'    => 'double@example.com',
        'password' => Hash::make(TestCredentials::password('first')),
    ]);

    $user->password = Hash::make(TestCredentials::password('second'));
    $user->save();

    expect(PasswordHistory::query()->count())->toBe(1);
});
