<?php

declare(strict_types=1);
use Simtabi\Laranail\Package\Tools\Database\MigrationGuard;
use Simtabi\Laranail\PasswordHistory\Tenancy\NullTenantResolver;
use Simtabi\Laranail\PasswordHistory\Stores\EloquentPasswordHistoryStore;

/*
 * Read under the flat `laranail.password-history.*` key, per the org config
 * convention; the file is prefixed so `vendor:publish` cannot clobber an
 * application's own config.
 */
return [

    // How many previous passwords to remember and forbid.
    'keep' => (int) env('LARANAIL_PASSWORD_HISTORY_KEEP', 5),

    // The PasswordHistoryStore binding — swap for an app-owned store.
    'store' => EloquentPasswordHistoryStore::class,

    'table' => 'password_histories',

    // The per-account facts: when the current password was set, where it came
    // from, and whether a change has been forced. One row per authenticatable.
    'states_table' => 'password_states',

    // The opt-in observer: record automatically when the password column
    // changes on save. Explicit recordPassword() at the point of change is
    // the recommended path; this exists for apps that cannot touch their
    // reset flow.
    'record_on_save' => false,

    // One connection for BOTH tables, deliberately. A password change writes the
    // archive row and the state row in one transaction, and two configurable
    // connections make that transaction impossible.
    'connection' => null,

    /*
     * Multi-tenancy. The default stores NULL, so a non-tenant application behaves
     * exactly as it did before `tenant_id` existed.
     *
     * UserColumnTenantResolver covers single-database tenancy by reading the column
     * below off the user model. Tenant-per-database and ambient-context tenancy get
     * a one-class recipe in docs/recipes/tenancy.md rather than a shipped adapter.
     *
     * The tenant is resolved at WRITE time and stamped on the row; nothing reads it
     * to find rows, so a purge months later finds them in any tenancy context.
     */
    'tenancy' => [
        'resolver'    => NullTenantResolver::class,
        'user_column' => 'tenant_id',
    ],

    /*
     * The migration guard. These migrations' down() methods drop every archived
     * hash and clear every forced-change flag, and the rows do not come back with
     * the schema -- so a rollback is refused outside the environments that rebuild
     * their schema, unless `allowed` is true. A destructive migrate is not guarded
     * by default: a reviewed deploy is entitled to run one.
     *
     * `allowed` is read with config(), never env(), so `config:cache` cannot shut
     * the hatch. `environments` replaces the default list; staging, uat and qa are
     * never in it, because they are shared and hold data nobody can rebuild.
     */
    'guard' => [
        'rollback' => [
            'guarded'      => true,
            'allowed'      => env('LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED', false),
            'environments' => MigrationGuard::DEFAULT_ENVIRONMENTS,
        ],

        'migrate' => [
            'guarded'      => env('LARANAIL_PASSWORD_HISTORY_MIGRATE_GUARDED', false),
            'allowed'      => env('LARANAIL_PASSWORD_HISTORY_MIGRATE_ALLOWED', false),
            'environments' => MigrationGuard::DEFAULT_ENVIRONMENTS,
        ],
    ],

    /*
     * @deprecated 0.2.0 Superseded by `guard.rollback`, which reads the same
     * environment variable. Only the frozen Support\RollbackGuard still reads this
     * key; the migrations no longer do. Earliest removal: 1.0.
     */
    'rollback' => [
        'allowed' => env('LARANAIL_PASSWORD_HISTORY_ROLLBACK_ALLOWED', false),
    ],

    /*
     * What the reuse rule does when the history store itself errors.
     * 'fail' (default) FAILS CLOSED: a password change is a security
     * operation, and silently allowing a possibly-reused password because
     * a table was unreachable is the worse error. 'degrade' opts into
     * availability: the error is report()ed and the rule passes.
     */
    'on_store_error' => 'fail',
];
