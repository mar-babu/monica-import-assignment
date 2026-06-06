<?php

namespace App\Domains\Vault\ManageImports\Services;

use App\Domains\Vault\ManageImports\Jobs\ProcessImportBatch;
use App\Interfaces\ServiceInterface;
use App\Models\ImportJob;
use App\Services\BaseService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class InitiateImport extends BaseService implements ServiceInterface
{
    private array $data;

    private ImportJob $importJob;

    /**
     * Get the validation rules that apply to the service.
     */
    public function rules(): array
    {
        return [
            'account_id' => 'required|uuid|exists:accounts,id',
            'vault_id' => 'required|uuid|exists:vaults,id',
            'author_id' => 'required|uuid|exists:users,id',
        ];
    }

    /**
     * Get the permissions that apply to the user calling the service.
     */
    public function permissions(): array
    {
        return [
            'author_must_belong_to_account',
            'vault_must_belong_to_account',
            'author_must_be_vault_editor',
        ];
    }

    /**
     * Initiate a CSV import.
     * Accepts the validated data array which must include a 'file' key
     * containing an UploadedFile instance.
     */
    public function execute(array $data): ImportJob
    {
        $this->data = $data;
        $this->validateRules($data);
        $this->validateFeatureEnabled();

        $file = $data['file'];
        $this->validateFile($file);

        $filePath = $this->storeFile($file);
        $fileHash = $this->computeHash($filePath);
        $this->detectDuplicate($fileHash);

        $totalRows = $this->countRows($filePath);
        $this->createImportJob($file, $filePath, $fileHash, $totalRows);
        $this->dispatchBatches($filePath, $totalRows);

        return $this->importJob;
    }

    /**
     * Ensure the import feature is enabled.
     *
     * @throws HttpException
     */
    private function validateFeatureEnabled(): void
    {
        if (! config('import.enabled')) {
            throw new HttpException(501, 'The import feature is not enabled.');
        }
    }

    /**
     * Validate that the uploaded file is a valid CSV within size limits.
     *
     * @throws ValidationException
     */
    private function validateFile(UploadedFile $file): void
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded file is not valid.'],
            ]);
        }

        $maxSizeBytes = config('import.max_file_size_mb') * 1024 * 1024;
        if ($file->getSize() > $maxSizeBytes) {
            throw ValidationException::withMessages([
                'file' => ['The file must not be larger than '.config('import.max_file_size_mb').' MB.'],
            ]);
        }

        $allowedMimes = ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'];
        if (! in_array($file->getMimeType(), $allowedMimes)) {
            throw ValidationException::withMessages([
                'file' => ['The file must be a CSV file.'],
            ]);
        }
    }

    /**
     * Store the uploaded file to the configured disk.
     */
    private function storeFile(UploadedFile $file): string
    {
        $filename = 'imports/'.Str::uuid().'.csv';

        Storage::disk(config('import.disk'))->put($filename, $file->get());

        return $filename;
    }

    /**
     * Compute a SHA-256 hash of the stored file contents.
     */
    private function computeHash(string $filePath): string
    {
        $contents = Storage::disk(config('import.disk'))->get($filePath);

        return hash('sha256', $contents);
    }

    /**
     * Detect duplicate imports by file hash.
     *
     * @throws ValidationException
     */
    private function detectDuplicate(string $fileHash): void
    {
        $exists = ImportJob::where('account_id', $this->data['account_id'])
            ->where('vault_id', $this->data['vault_id'])
            ->where('file_hash', $fileHash)
            ->whereIn('status', [ImportJob::STATUS_PENDING, ImportJob::STATUS_PROCESSING])
            ->exists();

        if (! $exists) {
            return;
        }

        throw ValidationException::withMessages([
            'file' => ['An identical file is already being imported.'],
        ]);
    }

    /**
     * Count the number of data rows in the CSV (excluding the header).
     */
    private function countRows(string $filePath): int
    {
        $contents = Storage::disk(config('import.disk'))->get($filePath);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        $count = 0;
        $isHeader = true;

        while (($row = fgetcsv($handle)) !== false) {
            if ($isHeader) {
                $isHeader = false;

                continue;
            }

            if (array_filter($row) === []) {
                continue;
            }

            $count++;
        }

        fclose($handle);

        return $count;
    }

    /**
     * Create the ImportJob record with status pending.
     */
    private function createImportJob(
        UploadedFile $file,
        string $filePath,
        string $fileHash,
        int $totalRows
    ): void {
        $this->importJob = ImportJob::create([
            'account_id' => $this->data['account_id'],
            'vault_id' => $this->data['vault_id'],
            'user_id' => $this->data['author_id'],
            'filename' => $file->getClientOriginalName(),
            'file_path' => $filePath,
            'file_hash' => $fileHash,
            'file_type' => 'csv',
            'total_rows' => $totalRows,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ]);
    }

    /**
     * Chunk rows into batches and dispatch them via Bus::batch().
     */
    private function dispatchBatches(string $filePath, int $totalRows): void
    {
        $batchSize = config('import.batch_size', 50);
        $jobs = [];

        for ($startRow = 0; $startRow < $totalRows; $startRow += $batchSize) {
            $jobs[] = new ProcessImportBatch(
                $this->importJob,
                $startRow,
                $batchSize
            );
        }

        $importJob = $this->importJob;

        $batch = Bus::batch($jobs)
            ->then(function () use ($importJob) {
                $importJob->markCompleted();
            })
            ->catch(function ($batch, $e) use ($importJob) {
                $importJob->markFailed($e->getMessage());
            })
            ->finally(function () use ($importJob) {
                if (config('import.keep_files')) {
                    return;
                }

                Storage::disk(config('import.disk'))->delete($importJob->file_path);
            })
            ->onQueue(config('import.queue'))
            ->dispatch();

        $this->importJob->update(['batch_id' => $batch->id]);
    }
}
