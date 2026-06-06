<?php

namespace App\Domains\Vault\ManageImports\Api\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ImportJobResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $progressPct = 0;
        if ($this->total_rows > 0) {
            $progressPct = (int) round(($this->processed_rows / $this->total_rows) * 100);
        }

        return [
            'id' => $this->id,
            'filename' => $this->filename,
            'total_rows' => $this->total_rows,
            'processed_rows' => $this->processed_rows,
            'failed_rows' => $this->failed_rows,
            'status' => $this->status,
            'progress_pct' => $progressPct,
            'errors' => $this->when(
                $request->routeIs('api.vaults.imports.show'),
                collect($this->errors ?? [])->take(10)->values()
            ),
            'estimated_remaining_sec' => $this->when(
                $request->routeIs('api.vaults.imports.show'),
                fn () => $this->estimateRemainingSeconds()
            ),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
