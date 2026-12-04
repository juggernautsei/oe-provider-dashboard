<?php

/**
 * Pure row shaping for Case Log report lines.
 *
 * @package OpenEMR
 * @license https://www.gnu.org/licenses/gpl-3.0.html GNU GPL-3.0-only
 */

declare(strict_types=1);

namespace Juggernaut\ProviderDashboard\Module\Service\CaseLog;

final class CaseLogRowMapper
{
    public const NO_DESCRIPTION_MARKER = '(no description)';

    /**
     * Prefer billing line provider, else encounter provider.
     */
    public function resolveActingProviderId(mixed $billingProviderId, mixed $encounterProviderId): int
    {
        $billing = (int) ($billingProviderId ?? 0);
        if ($billing > 0) {
            return $billing;
        }

        return (int) ($encounterProviderId ?? 0);
    }

    /**
     * Prefer charge-time text, then code catalog text.
     */
    public function resolveProcedureDescription(?string $billingCodeText, ?string $catalogCodeText): string
    {
        $billing = trim((string) ($billingCodeText ?? ''));
        if ($billing !== '') {
            return $billing;
        }

        $catalog = trim((string) ($catalogCodeText ?? ''));
        if ($catalog !== '') {
            return $catalog;
        }

        return '';
    }

    /**
     * Display string always includes code; marks missing descriptions explicitly.
     */
    public function formatProcedureLabel(string $code, string $description, ?string $modifier = null): string
    {
        $code = trim($code);
        $description = trim($description);
        $modifier = trim((string) ($modifier ?? ''));

        $label = $code;
        if ($modifier !== '') {
            $label .= '-' . $modifier;
        }

        if ($description === '') {
            $label .= ' — ' . self::NO_DESCRIPTION_MARKER;
        } else {
            $label .= ' — ' . $description;
        }

        return $label;
    }

    /**
     * OpenEMR-style "Last, First Middle".
     */
    public function formatPersonName(?string $lname, ?string $fname, ?string $mname = null): string
    {
        $last = trim((string) ($lname ?? ''));
        $first = trim((string) ($fname ?? ''));
        $middle = trim((string) ($mname ?? ''));

        if ($last === '' && $first === '' && $middle === '') {
            return '';
        }

        $given = trim($first . ($middle !== '' ? ' ' . $middle : ''));
        if ($last === '') {
            return $given;
        }
        if ($given === '') {
            return $last;
        }

        return $last . ', ' . $given;
    }

    public function resolveFacilityName(?string $facilityName, ?string $facilityText): string
    {
        $name = trim((string) ($facilityName ?? ''));
        if ($name !== '') {
            return $name;
        }

        return trim((string) ($facilityText ?? ''));
    }

    /**
     * Map a raw SQL associative row into a view/CSV DTO.
     *
     * @param array<string, mixed> $row
     * @return array{
     *   date_of_service:string,
     *   encounter:int,
     *   pid:int,
     *   pubpid:string,
     *   patient_name:string,
     *   acting_provider_id:int,
     *   acting_provider:string,
     *   facility_name:string,
     *   code_type:string,
     *   code:string,
     *   modifier:string,
     *   procedure_description:string,
     *   procedure_label:string,
     *   units:float|int|string,
     *   missing_description:bool
     * }
     */
    public function mapRawRow(array $row): array
    {
        $code = trim((string) ($row['code'] ?? ''));
        $modifier = trim((string) ($row['modifier'] ?? ''));
        $description = $this->resolveProcedureDescription(
            isset($row['code_text']) ? (string) $row['code_text'] : null,
            isset($row['catalog_code_text']) ? (string) $row['catalog_code_text'] : null
        );

        $actingId = isset($row['acting_provider_id'])
            ? (int) $row['acting_provider_id']
            : $this->resolveActingProviderId($row['billing_provider_id'] ?? 0, $row['encounter_provider_id'] ?? 0);

        $dos = (string) ($row['date_of_service'] ?? $row['date'] ?? '');
        if (strlen($dos) >= 10) {
            $dos = substr($dos, 0, 10);
        }

        return [
            'date_of_service' => $dos,
            'encounter' => (int) ($row['encounter'] ?? 0),
            'pid' => (int) ($row['pid'] ?? 0),
            'pubpid' => (string) ($row['pubpid'] ?? ''),
            'patient_name' => $this->formatPersonName(
                isset($row['lname']) ? (string) $row['lname'] : null,
                isset($row['fname']) ? (string) $row['fname'] : null,
                isset($row['mname']) ? (string) $row['mname'] : null
            ),
            'acting_provider_id' => $actingId,
            'acting_provider' => $this->formatPersonName(
                isset($row['ulname']) ? (string) $row['ulname'] : null,
                isset($row['ufname']) ? (string) $row['ufname'] : null,
                isset($row['umname']) ? (string) $row['umname'] : null
            ),
            'facility_name' => $this->resolveFacilityName(
                isset($row['facility_name']) ? (string) $row['facility_name'] : null,
                isset($row['facility_text']) ? (string) $row['facility_text'] : null
            ),
            'code_type' => (string) ($row['code_type'] ?? ''),
            'code' => $code,
            'modifier' => $modifier,
            'procedure_description' => $description,
            'procedure_label' => $this->formatProcedureLabel($code, $description, $modifier),
            'units' => $row['units'] ?? '',
            'missing_description' => $description === '',
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function mapRawRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->mapRawRow($row);
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public function csvHeaders(): array
    {
        return [
            'Date of Service',
            'Acting Provider',
            'Facility',
            'Procedure',
            'Code',
            'Modifier',
            'Description',
            'Encounter',
            'Patient',
            'Patient ID',
            'Units',
        ];
    }

    /**
     * @param array<string, mixed> $mapped
     * @return list<string|int|float>
     */
    public function csvRow(array $mapped): array
    {
        return [
            (string) ($mapped['date_of_service'] ?? ''),
            (string) ($mapped['acting_provider'] ?? ''),
            (string) ($mapped['facility_name'] ?? ''),
            (string) ($mapped['procedure_label'] ?? ''),
            (string) ($mapped['code'] ?? ''),
            (string) ($mapped['modifier'] ?? ''),
            (string) ($mapped['procedure_description'] ?? ''),
            (int) ($mapped['encounter'] ?? 0),
            (string) ($mapped['patient_name'] ?? ''),
            (string) ($mapped['pubpid'] ?? ''),
            $mapped['units'] ?? '',
        ];
    }
}
