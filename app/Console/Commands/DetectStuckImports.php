<?php

namespace App\Console\Commands;

use App\Models\ImportJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class DetectStuckImports extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'imports:detect-stuck
                            {--dry-run : List stuck imports without taking action}';

    /**
     * The console command description.
     */
    protected $description = 'Detect and mark stuck imports as failed';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $threshold = config('import.stuck_threshold_minutes', 30);

        $stuck = ImportJob::where('status', ImportJob::STATUS_PROCESSING)
            ->where('updated_at', '<', now()->subMinutes($threshold))
            ->get();

        if ($stuck->isEmpty()) {
            $this->info('No stuck imports found.');

            return self::SUCCESS;
        }

        $this->warn("Found {$stuck->count()} stuck import(s).");

        foreach ($stuck as $job) {
            $this->processStuckJob($job);
        }

        return self::SUCCESS;
    }

    /**
     * Handle a single stuck import job.
     */
    private function processStuckJob(ImportJob $job): void
    {
        $minutes = now()->diffInMinutes($job->updated_at);
        $this->line("  Import #{$job->id} — stuck for {$minutes} minutes (vault: {$job->vault_id})");

        if ($this->option('dry-run')) {
            return;
        }

        Log::warning('Stuck import detected and marked as failed.', [
            'import_job_id' => $job->id,
            'vault_id' => $job->vault_id,
            'stuck_minutes' => $minutes,
        ]);

        $job->markFailed('stuck_timeout');
        $this->info('  → Marked as failed.');
    }
}
