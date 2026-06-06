<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\ImportJob;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ImportJob>
 */
class ImportJobFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = ImportJob::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'vault_id' => Vault::factory(),
            'user_id' => User::factory(),
            'filename' => 'contacts.csv',
            'file_path' => 'imports/test.csv',
            'file_hash' => hash('sha256', fake()->text()),
            'file_type' => 'csv',
            'total_rows' => 100,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
            'errors' => null,
            'batch_id' => null,
            'failure_reason' => null,
            'started_at' => null,
            'completed_at' => null,
            'cancelled_at' => null,
        ];
    }

    /**
     * Indicate the import is processing.
     */
    public function processing(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => now(),
        ]);
    }

    /**
     * Indicate the import is completed.
     */
    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ImportJob::STATUS_COMPLETED,
            'started_at' => now()->subMinutes(5),
            'completed_at' => now(),
            'processed_rows' => $attributes['total_rows'] ?? 100,
        ]);
    }

    /**
     * Indicate the import has failed.
     */
    public function failed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ImportJob::STATUS_FAILED,
            'started_at' => now()->subMinutes(5),
            'completed_at' => now(),
            'failure_reason' => 'all rows failed validation',
        ]);
    }

    /**
     * Indicate the import has been cancelled.
     */
    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ImportJob::STATUS_CANCELLED,
            'started_at' => now()->subMinutes(2),
            'cancelled_at' => now(),
        ]);
    }
}
