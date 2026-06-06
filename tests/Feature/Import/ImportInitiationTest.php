<?php

namespace Tests\Feature\Import;

use App\Models\Vault;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportInitiationTest extends TestCase
{
    use DatabaseTransactions;

    /** @test */
    public function it_initiates_a_csv_import(): void
    {
        Storage::fake('local');
        Bus::fake();

        $user = $this->createUser();
        $vault = $this->createVault($user->account);
        $vault = $this->setPermissionInVault($user, Vault::PERMISSION_EDIT, $vault);

        $csvContent = "first_name,last_name\nJohn,Doe\nJane,Smith";
        $csv = UploadedFile::fake()->createWithContent('contacts.csv', $csvContent);

        $response = $this->postJson("/api/vaults/{$vault->id}/imports", [
            'file' => $csv,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.filename', 'contacts.csv')
            ->assertJsonPath('data.total_rows', 2)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.processed_rows', 0);

        $this->assertDatabaseHas('import_jobs', [
            'vault_id' => $vault->id,
            'status' => 'pending',
            'filename' => 'contacts.csv',
        ]);
    }

    /** @test */
    public function it_returns_501_when_feature_disabled(): void
    {
        config(['import.enabled' => false]);

        $user = $this->createUser();
        $vault = $this->createVault($user->account);
        $vault = $this->setPermissionInVault($user, Vault::PERMISSION_EDIT, $vault);

        $csv = UploadedFile::fake()->createWithContent('contacts.csv', "name\nJohn");

        $response = $this->postJson("/api/vaults/{$vault->id}/imports", [
            'file' => $csv,
        ]);

        $response->assertStatus(501);
    }
}
