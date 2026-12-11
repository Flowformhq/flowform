<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ConditionEvaluator;
use App\Services\ConditionResolver;
use App\Services\WizardPath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class Submission extends Model
{
    protected $fillable = [
        'form_id',
        'user_id',
        'uuid',
        'status',
        'is_encrypted',
        'current_step',
        'step_history',
        'data',
        'meta',
    ];

    protected $casts = [
        'is_encrypted' => 'boolean',
        'meta' => 'array',
        'step_history' => 'array',
    ];

    /**
     * Transparently decrypt AES-256 encrypted submission data on access.
     */
    public function getDataAttribute($value): ?array
    {
        if (empty($value)) {
            return [];
        }

        if ($this->is_encrypted) {
            try {
                $decrypted = Crypt::decryptString($value);

                return json_decode($decrypted, true) ?: [];
            } catch (\Throwable $e) {
                return ['_encrypted' => true, '_notice' => 'Encrypted PII at rest (AES-256)'];
            }
        }

        if (is_string($value)) {
            return json_decode($value, true) ?: [];
        }

        return is_array($value) ? $value : [];
    }

    /**
     * Transparently encrypt data payload with AES-256 before saving to database.
     */
    public function setDataAttribute($value): void
    {
        $shouldEncrypt = $this->is_encrypted || ($this->relationLoaded('form') && $this->form?->is_encrypted);

        if ($shouldEncrypt) {
            $this->attributes['is_encrypted'] = true;
            $json = is_string($value) ? $value : json_encode($value);
            $this->attributes['data'] = Crypt::encryptString($json);
        } else {
            $this->attributes['data'] = is_array($value) ? json_encode($value) : $value;
        }
    }

    protected static function booted(): void
    {
        static::creating(function (Submission $submission) {
            if (empty($submission->uuid)) {
                $submission->uuid = Str::uuid()->toString();
            }
        });

        static::deleting(function (Submission $submission) {
            $submission->deleteUploadedFiles();
        });
    }

    public function isUploadDescriptor(mixed $value): bool
    {
        return is_array($value)
            && is_string($value['name'] ?? null)
            && is_string($value['path'] ?? null)
            && preg_match('#^submissions/'.preg_quote((string) $this->uuid, '#').'/[A-Za-z0-9]{40}\.[a-z0-9]+$#', $value['path']) === 1;
    }

    /** @return list<array{name: string, path: string, size?: int, mime?: string}> */
    public function getUploadedFiles(): array
    {
        $files = [];

        foreach ($this->data ?? [] as $value) {
            $candidates = $this->isUploadDescriptor($value) ? [$value] : (is_array($value) ? $value : []);

            foreach ($candidates as $candidate) {
                if ($this->isUploadDescriptor($candidate)) {
                    $files[] = $candidate;
                }
            }
        }

        return $files;
    }

    /** @return array<array-key, mixed> */
    public function getDataWithSignedUrls(): array
    {
        $index = 0;
        $sign = function (array $file) use (&$index): array {
            return Arr::except($file, 'path') + [
                'url' => URL::temporarySignedRoute(
                    'admin.submissions.files.download',
                    now()->addDay(),
                    ['submission' => $this->id, 'index' => $index++]
                ),
            ];
        };

        return collect($this->data ?? [])
            ->map(function ($value) use ($sign) {
                if ($this->isUploadDescriptor($value)) {
                    return $sign($value);
                }

                return is_array($value)
                    ? array_map(fn ($item) => $this->isUploadDescriptor($item) ? $sign($item) : $item, $value)
                    : $value;
            })
            ->all();
    }

    public function deleteUploadedFiles(): void
    {
        if (filled($this->uuid)) {
            Storage::disk(config('flowform.uploads.disk'))->deleteDirectory("submissions/{$this->uuid}");
        }
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<SubmissionValue, $this> */
    public function values(): HasMany
    {
        return $this->hasMany(SubmissionValue::class);
    }

    public function entityRecords(): HasMany
    {
        return $this->hasMany(EntityRecord::class);
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function currentStep(): ?Step
    {
        return Step::where('form_id', $this->form_id)
            ->where('step_number', $this->current_step)
            ->first();
    }

    public function branchPath(): WizardPath
    {
        $this->loadMissing(['form.steps', 'values.field']);
        $answers = $this->values->filter(fn (SubmissionValue $value): bool => $value->field !== null)
            ->mapWithKeys(fn (SubmissionValue $value): array => [$value->field->code => $value->value])
            ->all();
        $history = $this->step_history ?? $this->form->steps
            ->where('step_number', '<=', $this->current_step)->pluck('id')->values()->all();

        return new WizardPath($this->form, $answers, $history);
    }

    public function advanceStep(): bool
    {
        $path = $this->branchPath();
        $path->validateVisited();
        if (! $path->next) {
            return false;
        }

        $this->update([
            'step_history' => [...$path->stepIds, $path->next->id],
            'current_step' => $path->next->step_number,
        ]);

        return true;
    }

    public function retreatStep(): bool
    {
        $history = $this->branchPath()->stepIds;
        if (count($history) < 2) {
            return false;
        }

        array_pop($history);
        $this->update([
            'step_history' => $history,
            'current_step' => $this->form->steps->firstWhere('id', end($history))->step_number,
        ]);

        return true;
    }

    /** Rewinds the visited path to the steps that still match the answers and drops answers that are off the path. */
    public function syncBranchPath(): void
    {
        $this->load('values.field');
        if ($this->form->steps->isEmpty()) {
            return;
        }

        $path = $this->branchPath();
        $this->values()->whereNotIn('field_id', $path->answerFieldIds)->delete();
        $this->update(['step_history' => $path->stepIds, 'current_step' => $path->currentStepNumber()]);
        $this->unsetRelation('values');
    }

    public function isOnLastStep(): bool
    {
        $current = $this->currentStep();

        return $current ? $current->isLastStep() : false;
    }

    public function progressPercentage(): int
    {
        $totalSteps = $this->form->stepCount();
        if ($totalSteps === 0) {
            return 0;
        }

        return (int) round(($this->current_step / $totalSteps) * 100);
    }

    public function evaluateConditions(): array
    {
        $this->loadMissing(['form.fields.conditions', 'values']);

        $resolver = new ConditionResolver(new ConditionEvaluator);
        $result = [];

        foreach ($this->form->fields as $field) {
            $result[$field->id] = $resolver->resolve($field, $this);
        }

        return $result;
    }
}
