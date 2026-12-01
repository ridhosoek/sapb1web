<?php

namespace App\Integration\Sap\MasterData;

use App\Exceptions\SapSubmissionException;
use App\Integration\Sap\SapServiceLayerClient;

class UnitOfMeasurementGroupGateway
{
    public function __construct(private readonly SapServiceLayerClient $client) {}

    /** @return array<string, mixed> */
    public function find(int $groupEntry): array
    {
        $group = $this->client->request('GET', "/UnitOfMeasurementGroups({$groupEntry})")->json();

        if (! is_array($group) || (int) ($group['AbsEntry'] ?? 0) !== $groupEntry) {
            throw new SapSubmissionException("Grup satuan SAP {$groupEntry} tidak dapat dibaca. PR tidak dikirim.");
        }

        return $group;
    }

    public function isManual(array $group): bool
    {
        $code = mb_strtoupper(trim((string) ($group['Code'] ?? '')));
        $name = mb_strtoupper(trim((string) ($group['Name'] ?? '')));

        if ($code === '' && $name === '') {
            throw new SapSubmissionException('Nama grup satuan SAP tidak tersedia. PR tidak dikirim.');
        }

        return $code === 'MANUAL' || $name === 'MANUAL';
    }

    /** @return list<array{code: string, entry: int, alternate_quantity: float, base_quantity: float}> */
    public function activeUnits(array $group): array
    {
        $definitions = $group['UoMGroupDefinitionCollection'] ?? null;

        if (! is_array($definitions)) {
            throw new SapSubmissionException('Definisi konversi satuan SAP tidak tersedia. PR tidak dikirim.');
        }

        $activeDefinitions = collect($definitions)
            ->filter(fn (mixed $definition): bool => is_array($definition)
                && ($definition['Active'] ?? null) === 'tYES'
                && is_numeric($definition['AlternateUoM'] ?? null))
            ->keyBy(fn (array $definition): int => (int) $definition['AlternateUoM']);

        if ($activeDefinitions->isEmpty()) {
            throw new SapSubmissionException('Satuan aktif dalam grup SAP tidak tersedia. PR tidak dikirim.');
        }

        $codes = collect();

        foreach ($activeDefinitions->keys()->chunk(20) as $entries) {
            $filter = $entries->map(fn (int $entry): string => "AbsEntry eq {$entry}")->implode(' or ');
            $rows = $this->client->request('GET', '/UnitOfMeasurements', [
                'headers' => ['Prefer' => 'odata.maxpagesize=20'],
                'query' => [
                    '$select' => 'AbsEntry,Code',
                    '$filter' => $filter,
                    '$top' => 20,
                ],
            ])->json('value');

            if (! is_array($rows)) {
                throw new SapSubmissionException('Kode satuan SAP tidak dapat dibaca. PR tidak dikirim.');
            }

            foreach ($rows as $row) {
                if (is_array($row) && is_numeric($row['AbsEntry'] ?? null) && filled($row['Code'] ?? null)) {
                    $codes->put((int) $row['AbsEntry'], (string) $row['Code']);
                }
            }
        }

        if ($codes->count() !== $activeDefinitions->count()) {
            throw new SapSubmissionException('Sebagian kode satuan SAP tidak tersedia. PR tidak dikirim.');
        }

        return $activeDefinitions->map(fn (array $definition, int $entry): array => [
            'code' => $codes->get($entry),
            'entry' => $entry,
            'alternate_quantity' => (float) ($definition['AlternateQuantity'] ?? 0),
            'base_quantity' => (float) ($definition['BaseQuantity'] ?? 0),
        ])->values()->all();
    }

    public function entryForCode(array $group, string $uomCode): int
    {
        $escapedCode = str_replace("'", "''", $uomCode);
        $rows = $this->client->request('GET', '/UnitOfMeasurements', [
            'query' => [
                '$select' => 'AbsEntry,Code',
                '$filter' => "Code eq '{$escapedCode}'",
                '$top' => 2,
            ],
        ])->json('value');

        if (! is_array($rows) || count($rows) !== 1 || ! is_numeric($rows[0]['AbsEntry'] ?? null)
            || ($rows[0]['Code'] ?? null) !== $uomCode) {
            throw new SapSubmissionException("Satuan {$uomCode} tidak ditemukan di SAP. PR tidak dikirim.");
        }

        $entry = (int) $rows[0]['AbsEntry'];
        $definitions = $group['UoMGroupDefinitionCollection'] ?? null;

        if (! is_array($definitions)) {
            throw new SapSubmissionException('Definisi konversi satuan SAP tidak tersedia. PR tidak dikirim.');
        }

        foreach ($definitions as $definition) {
            if (is_array($definition)
                && (int) ($definition['AlternateUoM'] ?? 0) === $entry
                && ($definition['Active'] ?? null) === 'tYES') {
                return $entry;
            }
        }

        throw new SapSubmissionException("Satuan {$uomCode} tidak aktif dalam grup item di SAP. PR tidak dikirim.");
    }
}
