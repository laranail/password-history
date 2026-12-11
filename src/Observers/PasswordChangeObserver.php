<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Observers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * OPT-IN (config `record_on_save`): snapshots the OLD password hash when
 * the column actually changes. Explicit `recordPassword()` at the point
 * of change remains the recommended path — this observer exists for the
 * application that cannot touch its reset flow.
 *
 * The old hash is captured at `updating` (the only moment both values
 * are visible) and recorded at `updated` (only once the change is real).
 * A save that touches other columns records nothing.
 */
final class PasswordChangeObserver
{
    /** @var array<string, string> spl_object_hash => old hash */
    private array $pending = [];

    public function updating(Model $model): void
    {
        $column = $this->column($model);

        if (! $model->isDirty($column)) {
            return;
        }

        $original = $model->getOriginal($column);

        if (is_string($original) && $original !== '') {
            $this->pending[spl_object_hash($model)] = $original;
        }
    }

    public function updated(Model $model): void
    {
        $key = spl_object_hash($model);
        $old = $this->pending[$key] ?? null;
        unset($this->pending[$key]);

        if ($old === null || ! $model instanceof Authenticatable) {
            return;
        }

        if (method_exists($model, 'recordPassword')) {
            $model->recordPassword($old);
        }
    }

    /**
     * The password column, from the Authenticatable contract rather than configuration.
     *
     * `getAuthPasswordName()` is declared on `Illuminate\Contracts\Auth\Authenticatable`, so
     * every user model answers it and a renamed column needs no configuration. A model that is
     * not Authenticatable has no password to archive; `password` keeps the old reading for one.
     */
    private function column(Model $model): string
    {
        return $model instanceof Authenticatable ? $model->getAuthPasswordName() : 'password';
    }
}
