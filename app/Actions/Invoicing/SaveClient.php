<?php

declare(strict_types=1);

namespace App\Actions\Invoicing;

use App\Models\Client;
use App\Models\Company;
use App\Models\User;
use App\Services\Security\FieldCrypto;
use Illuminate\Validation\ValidationException;

/**
 * Creates or updates a client (D165). The GSTIN is sealed with a blind index beside it, which
 * is how a second client with the same GSTIN is caught.
 */
final class SaveClient
{
    public function __construct(private readonly FieldCrypto $crypto) {}

    /** @param array<string, mixed> $fields */
    public function save(Company $company, ?Client $client, array $fields, User $by): Client
    {
        $gstin = is_string($fields['gstin'] ?? null) ? $fields['gstin'] : null;
        $index = $gstin === null ? null : $this->crypto->blindIndex($company->id, $gstin, 'clients.gstin');

        if ($index !== null && Client::query()->where('gstin_index', $index)->when($client !== null, fn ($q) => $q->whereKeyNot($client?->id))->exists()) {
            throw ValidationException::withMessages(['gstin' => 'Another client already has this GSTIN.']);
        }

        $client ??= new Client(['company_id' => $company->id, 'created_by' => $by->id]);
        $client->fill([...$fields, 'gstin_index' => $index]);
        $client->save();

        return $client;
    }
}
