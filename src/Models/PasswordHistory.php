<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One archived password hash. Rows carry the same bcrypt/argon hashes the
 * application's users table already holds — storing them in a side table
 * adds no new secret material — and each hash is algorithm-tagged by its
 * own format, so `Hash::check()` keeps verifying entries recorded under a
 * previous hashing scheme.
 *
 * The user side is a morph, not a foreign key: applications with several
 * authenticatable models (users, admins) share one table, and the purge
 * on user deletion is the trait's job rather than a constraint's (a morph
 * cannot cascade).
 *
 * **`set_at` here describes the password THIS ROW holds**, copied off the state row at the moment
 * that password was superseded — so a row reads: set at `set_at`, origin `origin`, replaced at
 * `created_at`, a complete per-password lifetime. `PasswordState` owns the same-named fact for the
 * password that is current NOW. Neither is a copy of the other; said in both docblocks, because
 * the two looking alike is how a second owner gets invented later.
 */
class PasswordHistory extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime',
        'set_at'     => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        $table = config('laranail.password-history.table', 'password_histories');

        return is_string($table) ? $table : 'password_histories';
    }

    public function getConnectionName(): ?string
    {
        $connection = config('laranail.password-history.connection');

        return is_string($connection) ? $connection : parent::getConnectionName();
    }

    /** @return MorphTo<Model, $this> */
    public function user(): MorphTo
    {
        return $this->morphTo();
    }
}
