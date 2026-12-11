<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Commands;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Contracts\Auth\Authenticatable;
use Simtabi\Laranail\Console\Tools\Commands\Command;
use Simtabi\Laranail\PasswordHistory\Contracts\PasswordHistoryStore;
use Simtabi\Laranail\Console\Tools\Commands\Concerns\SupportsNamespacedNames;

/**
 * Keep-N pruning as a schedulable command. Pruning is a privacy control
 * (keep-N bounds how long old credential hashes linger), so the store
 * already prunes inline on record — this command is the sweep for
 * history written before the package, imported data, or a lowered keep.
 */
final class PruneCommand extends Command
{
    use SupportsNamespacedNames;

    protected $signature = 'laranail::password-history.prune
        {--user= : Prune one user by id; omit for all}
        {--keep= : Override the configured keep-N}
        {--model= : The user model to prune; defaults to the application auth provider\'s model}';

    protected $description = 'Trim stored password history to the newest keep-N entries per user.';

    public function handle(PasswordHistoryStore $store): int
    {
        // The application already records its user model, in the framework's own auth config. A
        // second key of ours restating it was a hidden input: three readers, and the one in
        // UnusedPassword passed the rule silently when the key was wrong.
        $model = $this->option('model') ?? config('auth.providers.users.model');

        if (! is_string($model) || ! is_subclass_of($model, Model::class)) {
            $this->error('No Eloquent user model: pass --model, or set auth.providers.users.model.');

            return self::FAILURE;
        }

        $keepOption = $this->option('keep');
        $configured = config('laranail.password-history.keep', 5);
        $keep = is_numeric($keepOption) ? (int) $keepOption : (is_int($configured) ? $configured : 5);

        $removed = 0;
        $users = 0;

        $query = $model::query();

        if (is_numeric($this->option('user'))) {
            $query->whereKey((int) $this->option('user'));
        }

        foreach ($query->lazyById() as $user) {
            if (! $user instanceof Authenticatable) {
                continue;
            }

            $removed += $store->prune($user, $keep);
            $users++;
        }

        $this->info("Pruned {$removed} entr" . ($removed === 1 ? 'y' : 'ies') . " across {$users} user" . ($users === 1 ? '' : 's') . ", keeping {$keep} per user.");

        return self::SUCCESS;
    }
}
