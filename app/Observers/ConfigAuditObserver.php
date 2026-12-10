<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

// Records changed attribute names only, never values: several audited columns hold secrets.
class ConfigAuditObserver
{
    private const IGNORED = ['created_at', 'updated_at', 'failure_count', 'last_used_at'];

    public function created(Model $model): void
    {
        $this->record($model, 'created');
    }

    public function updated(Model $model): void
    {
        $changed = array_values(array_diff(array_keys($model->getChanges()), self::IGNORED));

        if ($changed !== []) {
            $this->record($model, 'updated', ['changed' => $changed]);
        }
    }

    public function deleted(Model $model): void
    {
        $this->record($model, 'deleted');
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(Model $model, string $event, array $details = []): void
    {
        AuditLog::record(Str::snake(class_basename($model)).'.'.$event, $model, $details);
    }
}
