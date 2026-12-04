<?php

/**
 * SQL access for Case Log procedure lines.
 *
 * @package OpenEMR
 * @license https://www.gnu.org/licenses/gpl-3.0.html GNU GPL-3.0-only
 */

declare(strict_types=1);

namespace Juggernaut\ProviderDashboard\Module\Service\CaseLog;

use Juggernaut\ProviderDashboard\Module\Exception\CaseLogException;

class CaseLogRepository
{
    /**
     * Fetch active procedure charge lines for the case log.
     *
     * @param array{
     *   from_date:string,
     *   to_date:string,
     *   facility_id?:int|null,
     *   provider_ids?:list<int>|null,
     *   pid?:int|null,
     *   patient_search?:string|null
     * } $filters
     * @return list<array<string, mixed>>
     */
    public function findProcedureLines(array $filters): array
    {
        $from = $filters['from_date'] ?? '';
        $to = $filters['to_date'] ?? '';
        if ($from === '' || $to === '') {
            throw new CaseLogException('from_date and to_date are required');
        }

        $sql = "SELECT
                    fe.date AS date_of_service,
                    fe.encounter,
                    fe.pid,
                    p.fname,
                    p.mname,
                    p.lname,
                    p.pubpid,
                    b.provider_id AS billing_provider_id,
                    fe.provider_id AS encounter_provider_id,
                    COALESCE(NULLIF(b.provider_id, 0), fe.provider_id) AS acting_provider_id,
                    u.lname AS ulname,
                    u.fname AS ufname,
                    u.mname AS umname,
                    fe.facility_id,
                    fac.name AS facility_name,
                    fe.facility AS facility_text,
                    b.code_type,
                    b.code,
                    b.modifier,
                    b.code_text,
                    b.units,
                    b.fee,
                    c.code_text AS catalog_code_text
                FROM form_encounter fe
                INNER JOIN billing b
                    ON b.pid = fe.pid
                   AND b.encounter = fe.encounter
                   AND b.activity = 1
                   AND b.code_type <> 'COPAY'
                   AND b.code_type <> 'TAX'
                LEFT JOIN code_types ct
                    ON ct.ct_key = b.code_type
                LEFT JOIN users u
                    ON u.id = COALESCE(NULLIF(b.provider_id, 0), fe.provider_id)
                LEFT JOIN facility fac
                    ON fac.id = fe.facility_id
                LEFT JOIN patient_data p
                    ON p.pid = fe.pid
                LEFT JOIN codes c
                    ON c.code = b.code
                   AND ct.ct_id IS NOT NULL
                   AND c.code_type = ct.ct_id
                WHERE fe.date >= ?
                  AND fe.date <= ?
                  AND (ct.ct_id IS NULL OR ct.ct_fee = 1)";

        $binds = [$from . ' 00:00:00', $to . ' 23:59:59'];

        $facilityId = isset($filters['facility_id']) ? (int) $filters['facility_id'] : 0;
        if ($facilityId > 0) {
            $sql .= ' AND fe.facility_id = ?';
            $binds[] = $facilityId;
        }

        $providerIds = $filters['provider_ids'] ?? null;
        if (is_array($providerIds)) {
            $providerIds = array_values(array_unique(array_filter(
                array_map('intval', $providerIds),
                static fn (int $id): bool => $id > 0
            )));
            if ($providerIds === []) {
                return [];
            }
            $placeholders = implode(',', array_fill(0, count($providerIds), '?'));
            $sql .= " AND COALESCE(NULLIF(b.provider_id, 0), fe.provider_id) IN ($placeholders)";
            foreach ($providerIds as $id) {
                $binds[] = $id;
            }
        }

        $pid = isset($filters['pid']) ? (int) $filters['pid'] : 0;
        if ($pid > 0) {
            $sql .= ' AND fe.pid = ?';
            $binds[] = $pid;
        }

        $patientSearch = trim((string) ($filters['patient_search'] ?? ''));
        if ($patientSearch !== '' && $pid <= 0) {
            if (ctype_digit($patientSearch)) {
                $sql .= ' AND (fe.pid = ? OR p.pubpid = ?)';
                $binds[] = (int) $patientSearch;
                $binds[] = $patientSearch;
            } else {
                $like = '%' . $patientSearch . '%';
                $sql .= " AND (
                    p.lname LIKE ?
                    OR p.fname LIKE ?
                    OR p.pubpid LIKE ?
                    OR CONCAT(p.lname, ', ', p.fname) LIKE ?
                )";
                $binds[] = $like;
                $binds[] = $like;
                $binds[] = $like;
                $binds[] = $like;
            }
        }

        $sql .= ' ORDER BY fe.date, u.lname, u.fname, fe.encounter, b.code';

        $res = sqlStatement($sql, $binds);
        $rows = [];
        while ($row = sqlFetchArray($res)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Active facilities for filter dropdown.
     *
     * @return list<array{id:int,name:string}>
     */
    public function listFacilities(): array
    {
        $res = sqlStatement(
            "SELECT id, name FROM facility WHERE service_location = 1 ORDER BY name"
        );
        $out = [];
        while ($row = sqlFetchArray($res)) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
            ];
        }

        // Fallback if service_location flag unused
        if ($out === []) {
            $res = sqlStatement('SELECT id, name FROM facility ORDER BY name');
            while ($row = sqlFetchArray($res)) {
                $out[] = [
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                ];
            }
        }

        return $out;
    }

    /**
     * Providers for filter dropdown.
     *
     * @param list<int>|null $limitToIds null = all authorized users
     * @return list<array{id:int,name:string}>
     */
    public function listProviders(?array $limitToIds = null): array
    {
        $sql = 'SELECT id, lname, fname, mname FROM users WHERE authorized = 1 AND active = 1';
        $binds = [];

        if (is_array($limitToIds)) {
            $limitToIds = array_values(array_unique(array_filter(
                array_map('intval', $limitToIds),
                static fn (int $id): bool => $id > 0
            )));
            if ($limitToIds === []) {
                return [];
            }
            $placeholders = implode(',', array_fill(0, count($limitToIds), '?'));
            $sql .= " AND id IN ($placeholders)";
            $binds = $limitToIds;
        }

        $sql .= ' ORDER BY lname, fname';

        $res = $binds === []
            ? sqlStatement($sql)
            : sqlStatement($sql, $binds);

        $mapper = new CaseLogRowMapper();
        $out = [];
        while ($row = sqlFetchArray($res)) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => $mapper->formatPersonName(
                    (string) ($row['lname'] ?? ''),
                    (string) ($row['fname'] ?? ''),
                    (string) ($row['mname'] ?? '')
                ),
            ];
        }

        return $out;
    }
}
