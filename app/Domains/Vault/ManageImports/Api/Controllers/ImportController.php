<?php

namespace App\Domains\Vault\ManageImports\Api\Controllers;

use App\Domains\Vault\ManageImports\Api\Resources\ImportJobResource;
use App\Domains\Vault\ManageImports\Services\CancelImport;
use App\Domains\Vault\ManageImports\Services\InitiateImport;
use App\Http\Controllers\Controller;
use App\Models\ImportJob;
use App\Models\Vault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends Controller
{
    /**
     * Upload a CSV file and initiate an import.
     *
     * POST /api/vaults/{vault}/imports
     */
    public function store(Request $request, Vault $vault): JsonResponse
    {
        $this->abortIfDisabled();

        $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:csv,txt',
                'max:'.(config('import.max_file_size_mb') * 1024),
            ],
        ]);

        $importJob = (new InitiateImport)->execute([
            'account_id' => $request->user()->account_id,
            'vault_id' => $vault->id,
            'author_id' => $request->user()->id,
            'file' => $request->file('file'),
        ]);

        return (new ImportJobResource($importJob))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * List recent imports for the vault (paginated).
     *
     * GET /api/vaults/{vault}/imports
     */
    public function index(Request $request, Vault $vault): JsonResponse
    {
        $this->abortIfDisabled();

        $perPage = $request->integer('per_page', 10);
        $perPage = min($perPage, 100);

        $imports = ImportJob::where('account_id', $request->user()->account_id)
            ->where('vault_id', $vault->id)
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return ImportJobResource::collection($imports)->response();
    }

    /**
     * Get detailed import status.
     *
     * GET /api/vaults/{vault}/imports/{importJob}
     */
    public function show(Request $request, Vault $vault, ImportJob $importJob): JsonResponse
    {
        $this->abortIfDisabled();
        $this->authorizeImportAccess($request, $vault, $importJob);

        return (new ImportJobResource($importJob))->response();
    }

    /**
     * Cancel a running import.
     *
     * POST /api/vaults/{vault}/imports/{importJob}/cancel
     */
    public function cancel(Request $request, Vault $vault, ImportJob $importJob): JsonResponse
    {
        $this->abortIfDisabled();

        (new CancelImport)->execute([
            'account_id' => $request->user()->account_id,
            'vault_id' => $vault->id,
            'author_id' => $request->user()->id,
            'import_job_id' => $importJob->id,
        ]);

        return (new ImportJobResource($importJob->fresh()))->response();
    }

    /**
     * List per-row errors (paginated).
     *
     * GET /api/vaults/{vault}/imports/{importJob}/errors
     */
    public function errors(Request $request, Vault $vault, ImportJob $importJob): JsonResponse
    {
        $this->abortIfDisabled();
        $this->authorizeImportAccess($request, $vault, $importJob);

        $errors = collect($importJob->errors ?? []);
        $perPage = $request->integer('per_page', 20);
        $page = $request->integer('page', 1);

        $paginated = $errors->forPage($page, $perPage)->values();

        return response()->json([
            'data' => $paginated,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $errors->count(),
                'last_page' => (int) ceil($errors->count() / $perPage),
            ],
        ]);
    }

    /**
     * Download error CSV with original row data plus error column.
     *
     * GET /api/vaults/{vault}/imports/{importJob}/errors.csv
     */
    public function errorsCsv(Request $request, Vault $vault, ImportJob $importJob): StreamedResponse
    {
        $this->abortIfDisabled();
        $this->authorizeImportAccess($request, $vault, $importJob);

        $errors = collect($importJob->errors ?? []);

        return response()->streamDownload(function () use ($errors) {
            $handle = fopen('php://output', 'w');

            $headers = $this->buildErrorCsvHeaders($errors);
            fputcsv($handle, $headers);

            foreach ($errors as $error) {
                $row = $this->buildErrorCsvRow($error, $headers);
                fputcsv($handle, $row);
            }

            fclose($handle);
        }, 'import-errors.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * Build CSV headers from error data.
     *
     * @param  \Illuminate\Support\Collection<int, mixed>  $errors
     * @return array<int, string>
     */
    private function buildErrorCsvHeaders($errors): array
    {
        $first = $errors->first();
        if (! $first || ! isset($first['original_data'])) {
            return ['row', 'error'];
        }

        $dataHeaders = array_keys($first['original_data']);

        return array_merge($dataHeaders, ['error']);
    }

    /**
     * Build a single CSV row from error data.
     *
     * @param  array<string, mixed>  $error
     * @param  array<int, string>  $headers
     * @return array<int, mixed>
     */
    private function buildErrorCsvRow(array $error, array $headers): array
    {
        $row = [];
        $originalData = $error['original_data'] ?? [];

        foreach ($headers as $header) {
            if ($header === 'error') {
                $row[] = $error['message'] ?? '';

                continue;
            }
            $row[] = $originalData[$header] ?? '';
        }

        return $row;
    }

    /**
     * Abort with 501 if import feature is disabled.
     */
    private function abortIfDisabled(): void
    {
        if (! config('import.enabled')) {
            abort(Response::HTTP_NOT_IMPLEMENTED, 'Import feature is disabled.');
        }
    }

    /**
     * Authorize that the import job belongs to the vault and user account.
     */
    private function authorizeImportAccess(Request $request, Vault $vault, ImportJob $importJob): void
    {
        if ($importJob->vault_id !== $vault->id) {
            abort(404);
        }

        if ($importJob->account_id !== $request->user()->account_id) {
            abort(404);
        }
    }
}
