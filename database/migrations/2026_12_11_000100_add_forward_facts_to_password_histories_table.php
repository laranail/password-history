<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Simtabi\Laranail\Package\Tools\Attributes\Destructive;

/**
 * The archive table keeps its meaning -- one row per password that has STOPPED being current -- and
 * gains the two facts about the password each row holds, copied off the state row as that password
 * is superseded. Each row then reads: this hash was set at `set_at`, origin `origin`, and replaced
 * at `created_at` -- a complete per-password lifetime.
 *
 * The hashes stay backward. A forward-recording ledger would make this table a mirror of the LIVE
 * credential, and the package's standing claim that it "adds no new secret material" is true only
 * because the current hash is never in it.
 *
 * Every column is nullable, so existing rows stay valid and this is purely additive.
 */
return new #[Destructive(consequence: 'this drops when each remembered password was replaced, where it came from, and its tenant')] class extends Migration
{
    /** @var list<string> */
    private const array COLUMNS = ['set_at', 'origin', 'tenant_id'];

    public function up(): void
    {
        $name = $this->table();
        $schema = Schema::connection($this->connection());

        if (! $schema->hasTable($name)) {
            return;
        }

        // Each column added only when absent, so this is safe to run twice and safe on a table an
        // application created itself.
        $missing = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => ! $schema->hasColumn($name, $column),
        ));

        if ($missing === []) {
            return;
        }

        $schema->table($name, function (Blueprint $table) use ($missing): void {
            if (in_array('set_at', $missing, true)) {
                $table->timestamp('set_at')->nullable();
            }

            if (in_array('origin', $missing, true)) {
                $table->string('origin', 16)->nullable();
            }

            if (in_array('tenant_id', $missing, true)) {
                $table->string('tenant_id', 64)->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        $name = $this->table();
        $schema = Schema::connection($this->connection());

        if (! $schema->hasTable($name)) {
            return;
        }

        $present = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => $schema->hasColumn($name, $column),
        ));

        if ($present === []) {
            return;
        }

        // The index on tenant_id is dropped in its own statement, BEFORE the column.
        // sqlite refuses the drop otherwise -- "error in index
        // password_histories_tenant_id_index after drop column" -- because it rebuilds the
        // table and re-checks every index against the new column set. MySQL and pgsql drop
        // a column's index with the column, so this is the strictest driver dictating the
        // order rather than a preference. Guarded by hasIndex, since an application that
        // added its own tenant_id column need not have indexed it.
        if (in_array('tenant_id', $present, true) && $schema->hasIndex($name, ['tenant_id'])) {
            $schema->table($name, static function (Blueprint $table): void {
                $table->dropIndex(['tenant_id']);
            });
        }

        $schema->table($name, static function (Blueprint $table) use ($present): void {
            $table->dropColumn($present);
        });
    }

    private function table(): string
    {
        $table = config('laranail.password-history.table', 'password_histories');

        return is_string($table) ? $table : 'password_histories';
    }

    private function connection(): ?string
    {
        $connection = config('laranail.password-history.connection');

        return is_string($connection) ? $connection : null;
    }
};
