<?php

namespace App\Domains\Vault\ManageImports\Services;

use App\Domains\Contact\ManageContact\Services\CreateContact;
use App\Interfaces\ServiceInterface;
use App\Models\Contact;
use App\Services\BaseService;

class ProcessImportRow extends BaseService implements ServiceInterface
{
    private array $data;

    /**
     * Get the validation rules that apply to the service.
     */
    public function rules(): array
    {
        return [
            'account_id' => 'required|uuid|exists:accounts,id',
            'vault_id' => 'required|uuid|exists:vaults,id',
            'author_id' => 'required|uuid|exists:users,id',
            'row' => 'required|array',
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
     * Process a single CSV row into a Contact.
     */
    public function execute(array $data): Contact
    {
        $this->data = $data;
        $this->validateRules($data);

        $names = $this->resolveNames($data['row']);

        return (new CreateContact)->execute([
            'account_id' => $data['account_id'],
            'vault_id' => $data['vault_id'],
            'author_id' => $data['author_id'],
            'first_name' => $names['first_name'],
            'last_name' => $names['last_name'],
            'listed' => true,
        ]);
    }

    /**
     * Resolve first and last name from the CSV row.
     *
     * Supports three scenarios:
     * 1. Row has explicit 'first_name' key → use it directly
     * 2. Row has only 'name' → split on first space
     * 3. Neither → use null values (CreateContact allows nullable names)
     *
     * @return array{first_name: ?string, last_name: ?string}
     */
    private function resolveNames(array $row): array
    {
        if (! empty($row['first_name'])) {
            return [
                'first_name' => trim($row['first_name']),
                'last_name' => isset($row['last_name']) ? trim($row['last_name']) : null,
            ];
        }

        if (empty($row['name'])) {
            return [
                'first_name' => null,
                'last_name' => null,
            ];
        }

        return $this->splitFullName(trim($row['name']));
    }

    /**
     * Split a full name into first and last name on the first space.
     *
     * @return array{first_name: string, last_name: ?string}
     */
    private function splitFullName(string $fullName): array
    {
        $spacePos = strpos($fullName, ' ');

        if ($spacePos === false) {
            return [
                'first_name' => $fullName,
                'last_name' => null,
            ];
        }

        return [
            'first_name' => substr($fullName, 0, $spacePos),
            'last_name' => substr($fullName, $spacePos + 1),
        ];
    }
}
