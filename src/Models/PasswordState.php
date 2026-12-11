<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * The per-account password facts: exactly one row per authenticatable, enforced by
 * `unique(user_type, user_id)` rather than by a check a race can slip past.
 *
 * **This row owns `set_at` for the password that is current now, and nothing else does.** An
 * archived `PasswordHistory` row carries its own `set_at` describing the password *it* holds, which
 * is a different password. Neither value is a copy of the other -- said here and in that model's
 * docblock, because the two looking alike is how a second owner gets invented later.
 *
 * It holds no hash. The current hash stays in the application's own users table, where it already
 * was; this table holds only facts about it.
 *
 * Why a second table rather than columns on `password_histories`: cardinality -- one row per
 * account against many. Folding them needs a discriminator plus a partial unique index, and no
 * portable migration gives that across sqlite, mysql and pgsql. Why not derived from the newest
 * archive row: `change_required_at` must be settable on an account with no archive row at all --
 * a legacy account, or an administrator flagging someone on day one.
 */
class PasswordState extends Model
{
    protected $guarded = [];

    protected $casts = [
        'set_at'             => 'immutable_datetime',
        'change_required_at' => 'immutable_datetime',
        'created_at'         => 'immutable_datetime',
        'updated_at'         => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        $table = config('laranail.password-history.states_table', 'password_states');

        return is_string($table) ? $table : 'password_states';
    }

    /**
     * The same connection as the archive table, deliberately: a password change writes both in one
     * transaction, and two configurable connections make that transaction impossible.
     */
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
