<?php

declare(strict_types=1);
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

    /*
     * @deprecated 0.2.0 Nothing needs it. The trait carries every registration,
     * and the prune command takes --model when it needs a class. Still honoured
     * where it is set; it will be removed no earlier than 1.0.
     */
    'model' => 'App\Models\User',

    /*
     * @deprecated 0.2.0 The Authenticatable contract answers this itself, through
     * getAuthPasswordName(), so a user model that renamed its column is handled
     * without configuration. Still honoured where it is set; removal no earlier
     * than 1.0.
     */
    'password_column' => 'password',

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
     * The rollback escape hatch. These migrations' down() methods drop every
     * archived hash and clear every forced-change flag, and the rows do not come
     * back with the schema — so outside local/development/dev/testing they refuse
     * unless this is true. Read with config(), never env(), so `config:cache`
     * cannot shut the hatch.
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
