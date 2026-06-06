<?php

namespace App\Domains\Vault\ManageImports\Services;

use App\Interfaces\ServiceInterface;
use App\Models\ImportJob;
use App\Services\BaseService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;

class CancelImport extends BaseService implements ServiceInterface
{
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
            'import_job_id' => 'required|integer|exists:import_jobs,id',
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
     * Cancel a running import job.
     */
    public function execute(array $data): ImportJob
    {
        $this->validateRules($data);

        $this->importJob = $this->findImportJob($data);
        $this->validateCancellable();
        $this->cancelBatch();
        $this->importJob->markCancelled();

        return $this->importJob;
    }

    /**
     * Find the import job and verify it belongs to the vault.
     */
    private function findImportJob(array $data): ImportJob
    {
        return ImportJob::where('vault_id', $data['vault_id'])
            ->where('account_id', $data['account_id'])
            ->findOrFail($data['import_job_id']);
    }

    /**
     * Ensure the import job is in a cancellable state.
     *
     * @throws ValidationException
     */
    private function validateCancellable(): void
    {
        $cancellableStatuses = [
            ImportJob::STATUS_PENDING,
            ImportJob::STATUS_PROCESSING,
        ];

        if (in_array($this->importJob->status, $cancellableStatuses)) {
            return;
        }

        throw ValidationException::withMessages([
            'import_job_id' => ['This import can no longer be cancelled.'],
        ]);
    }

    /**
     * Cancel the underlying bus batch if it exists.
     */
    private function cancelBatch(): void
    {
        if (! $this->importJob->batch_id) {
            return;
        }

        Bus::findBatch($this->importJob->batch_id)?->cancel();
    }
}
