<?php

namespace App\Domains\Vault\ManageImports\Jobs;

use App\Domains\Vault\ManageImports\Services\ProcessImportRow;
use App\Models\ImportJob;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessImportBatch implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 3;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    /**
     * The number of seconds the job can run before timing out.
     */
    public int $timeout = 120;

    /**
     * Create a new job instance.
     */
    public function __construct(
        private ImportJob $importJob,
        private int $startRow,
        private int $batchSize
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        if ($this->importJob->isCancelled()) {
            return;
        }

        $this->importJob->markProcessingIfPending();

        $rows = $this->readRows();
        $processed = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $rowNumber => $row) {
            if ($this->batch()?->cancelled()) {
                break;
            }

            try {
                (new ProcessImportRow)->execute([
                    'account_id' => $this->importJob->account_id,
                    'vault_id' => $this->importJob->vault_id,
                    'author_id' => $this->importJob->user_id,
                    'row' => $row,
                ]);
                $processed++;
            } catch (Throwable $e) {
                $failed++;
                $errors[] = [
                    'row' => $rowNumber,
                    'message' => $e->getMessage(),
                    'original_data' => $row,
                ];
            }
        }

        $this->importJob->recordBatchResult($processed, $failed, $errors);
    }

    /**
     * Read the CSV rows for this batch from the stored file.
     *
     * Row indices are 0-based data rows (header is skipped).
     * Returns an associative array keyed by the absolute row number
     * (1-based, counting the header as row 0).
     *
     * @return array<int, array<string, string>>
     */
    private function readRows(): array
    {
        $contents = Storage::disk(config('import.disk'))->get($this->importJob->file_path);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        $headers = fgetcsv($handle);
        if ($headers === false) {
            fclose($handle);

            return [];
        }

        $headers = array_map('trim', $headers);
        $headers = array_map('strtolower', $headers);

        $currentDataRow = 0;
        $endRow = $this->startRow + $this->batchSize;
        $rows = [];

        while (($line = fgetcsv($handle)) !== false) {
            if ($currentDataRow >= $endRow) {
                break;
            }

            if ($currentDataRow >= $this->startRow) {
                if (array_filter($line) !== []) {
                    $absoluteRowNumber = $currentDataRow + 1;
                    $rows[$absoluteRowNumber] = array_combine($headers, $line);
                }
            }

            $currentDataRow++;
        }

        fclose($handle);

        return $rows;
    }
}
