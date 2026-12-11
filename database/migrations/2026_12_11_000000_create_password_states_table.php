<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Simtabi\Laranail\Package\Tools\Attributes\Destructive;

return new #[Destructive(consequence: 'this drops the password state, including every forced-change flag')] class extends Migration
{
    public function up(): void
    {
        $name = $this->table();
        $schema = Schema::connection($this->connection());

        // Created only when absent, so running this twice, or on a database that already has the
        // table, is safe.
        if ($schema->hasTable($name)) {
            return;
        }

        $schema->create(
            $name,
            function (Blueprint $table): void {
                $table->id();

                // A morph, not a foreign key: several authenticatable models share the table, and
                // the deletion purge is the trait's job (a morph cannot cascade).
                $table->morphs('user');

                // One row per account. The unique index IS the cardinality -- the store upserts
                // against it rather than checking first, because a check is a race.
                //
                // `tenant_id` is deliberately NOT in this index. NULL is not equal to NULL in a
                // unique index (standard SQL; MySQL has no NULLS NOT DISTINCT, PostgreSQL only
                // since 15), so including the nullable column would accept unlimited duplicate
                // rows for the default, non-tenant installation -- the common case, and the one
                // nobody would think to test. Measured 2026-12-11: three identical inserts with a
                // NULL tenant were all accepted by UNIQUE (tenant_id, user_type, user_id).
                //
                // The store's upsert names ('user_type', 'user_id') as its conflict target, so this
                // index and that call site must agree. On sqlite and pgsql they are forced to:
                // changing this index makes every write fail loudly with "ON CONFLICT clause does
                // not match any PRIMARY KEY or UNIQUE constraint" (verified 2026-12-11 by making
                // exactly that change). On MySQL it is NOT forced -- `ON DUPLICATE KEY UPDATE`
                // ignores the stated columns and uses whatever unique keys exist -- so there the
                // same mistake would silently duplicate rows instead of failing. That asymmetry is
                // why the index is pinned by a test rather than left to the driver.
                $table->unique(['user_type', 'user_id']);

                // Metadata, stamped on write, never a lookup key for this package's own queries.
                // Length is a literal, not read from config: a migration is frozen history and
                // must not take a type from code that can change under it. 64 covers a uuid (36),
                // a ulid (26), an integer key or a slug, and keeps a composite index well inside
                // InnoDB's 3072-byte limit.
                $table->string('tenant_id', 64)->nullable()->index();

                // When the CURRENT password was set, and where it came from. Null = unknown, which
                // is what a legacy or backfilled account is.
                $table->timestamp('set_at')->nullable();
                $table->string('origin', 16)->nullable();

                // The forced-change flag, and why. The reason used to be announced in an event and
                // then thrown away.
                $table->timestamp('change_required_at')->nullable();
                $table->string('change_required_reason')->nullable();

                $table->timestamps();
            },
        );
    }

    public function down(): void
    {
        Schema::connection($this->connection())->dropIfExists($this->table());
    }

    private function table(): string
    {
        $table = config('laranail.password-history.states_table', 'password_states');

        return is_string($table) ? $table : 'password_states';
    }

    private function connection(): ?string
    {
        $connection = config('laranail.password-history.connection');

        return is_string($connection) ? $connection : null;
    }
};
