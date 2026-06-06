<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class ImportJob extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'account_id',
        'vault_id',
        'user_id',
        'filename',
        'file_path',
        'file_hash',
        'file_type',
        'total_rows',
        'processed_rows',
        'failed_rows',
        'status',
        'errors',
        'batch_id',
        'failure_reason',
        'started_at',
        'completed_at',
        'cancelled_at',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'errors' => 'array',
        'total_rows' => 'integer',
        'processed_rows' => 'integer',
        'failed_rows' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /**
     * The table associated with the model.
     */
    protected $table = 'import_jobs';

    /**
     * Get the account that owns the import job.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Get the vault that owns the import job.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Vault, $this>
     */
    public function vault(): BelongsTo
    {
        return $this->belongsTo(Vault::class);
    }

    /**
     * Get the user that initiated the import job.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Mark the import as processing if currently pending.
     */
    public function markProcessingIfPending(): void
    {
        if ($this->status !== self::STATUS_PENDING) {
            return;
        }

        $this->update([
            'status' => self::STATUS_PROCESSING,
            'started_at' => now(),
        ]);
    }

    /**
     * Record the result of a processed batch atomically.
     *
     * @param  array<int, array<string, mixed>>  $errors
     */
    public function recordBatchResult(int $processed, int $failed, array $errors): void
    {
        DB::transaction(function () use ($processed, $failed, $errors) {
            $this->increment('processed_rows', $processed);
            $this->increment('failed_rows', $failed);

            if (! empty($errors)) {
                $existing = $this->fresh()->errors ?? [];
                $this->update(['errors' => array_merge($existing, $errors)]);
            }
        });
    }

    /**
     * Mark the import as completed.
     */
    public function markCompleted(): void
    {
        $status = self::STATUS_COMPLETED;

        $fresh = $this->fresh();
        if ($fresh->processed_rows === 0 && $fresh->failed_rows > 0) {
            $status = self::STATUS_FAILED;
        }

        $this->update([
            'status' => $status,
            'completed_at' => now(),
        ]);
    }

    /**
     * Mark the import as failed.
     */
    public function markFailed(string $reason): void
    {
        $this->update([
            'status' => self::STATUS_FAILED,
            'failure_reason' => $reason,
            'completed_at' => now(),
        ]);
    }

    /**
     * Mark the import as cancelled.
     */
    public function markCancelled(): void
    {
        $this->update([
            'status' => self::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);
    }

    /**
     * Check if the import has been cancelled.
     */
    public function isCancelled(): bool
    {
        return $this->fresh()->status === self::STATUS_CANCELLED;
    }

    /**
     * Estimate remaining processing time in seconds.
     */
    public function estimateRemainingSeconds(): ?int
    {
        if ($this->started_at === null) {
            return null;
        }

        if ($this->processed_rows === 0) {
            return null;
        }

        $elapsedSeconds = now()->diffInSeconds($this->started_at);
        $rowsRemaining = $this->total_rows - $this->processed_rows;
        $secondsPerRow = $elapsedSeconds / $this->processed_rows;

        return (int) ceil($rowsRemaining * $secondsPerRow);
    }
}
