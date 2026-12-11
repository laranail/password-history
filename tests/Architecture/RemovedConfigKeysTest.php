<?php

declare(strict_types=1);

/**
 * `model`, `password_column` and the pre-guard `rollback.allowed` key (with `Support\RollbackGuard`)
 * were removed in 0.1.2. Both were hidden inputs restating
 * something the framework or a contract already held: the application's user model lives in
 * `auth.providers.users.model`, and the password column is answered by
 * `Authenticatable::getAuthPasswordName()`.
 *
 * This scans source rather than behaviour, because the defect a returning key would cause lives
 * in lines a test does not execute -- a reader added back would simply read null and fall through
 * to a default, silently, which is how the original pair went unnoticed.
 */
it('reads neither removed config key, anywhere', function (): void {
    $root = dirname(__DIR__, 2);

    $files = [];

    foreach (['src', 'config', 'database'] as $dir) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }

    // Assert the size of what was inspected: a glob that stops matching would otherwise report a
    // clean tree rather than a broken search. 22 files when written, floor 20.
    expect(count($files))->toBeGreaterThanOrEqual(20);

    $offenders = [];

    foreach ($files as $file) {
        $code = (string) file_get_contents($file);

        foreach (['password-history.model', 'password_column', 'password-history.rollback.allowed', 'Support\\RollbackGuard'] as $key) {
            if (str_contains($code, $key)) {
                $offenders[] = str_replace($root . '/', '', $file) . " reads {$key}";
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('resolves the user model from the framework, and the column from the contract', function (): void {
    // The positive control for the scan above: the replacements are present, so a test that
    // merely found no old key could not pass by the readers having been deleted outright.
    $prune = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Commands/PruneCommand.php');
    $rule = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Rules/UnusedPassword.php');
    $obs = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Observers/PasswordChangeObserver.php');

    expect($prune)->toContain('auth.providers.users.model')
        ->and($prune)->toContain('--model')
        ->and($rule)->toContain('auth.providers.users.model')
        ->and($obs)->toContain('getAuthPasswordName()');
});
