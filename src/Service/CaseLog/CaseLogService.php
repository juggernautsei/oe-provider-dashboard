<?php

/**
 * Case Log business logic: filters, scope, mapped rows, CSV.
 *
 * @package OpenEMR
 * @license https://www.gnu.org/licenses/gpl-3.0.html GNU GPL-3.0-only
 */

declare(strict_types=1);

namespace Juggernaut\ProviderDashboard\Module\Service\CaseLog;

use Juggernaut\ProviderDashboard\Module\Exception\CaseLogException;
use Juggernaut\ProviderDashboard\Module\Service\MissingDocumentationService;
use OpenEMR\Common\Acl\AclMain;

class CaseLogService
{
    private CaseLogRepository $repository;
    private CaseLogRowMapper $mapper;
    private MissingDocumentationService $missingDocumentationService;

    public function __construct(
        ?CaseLogRepository $repository = null,
        ?CaseLogRowMapper $mapper = null,
        ?MissingDocumentationService $missingDocumentationService = null
    ) {
        $this->repository = $repository ?? new CaseLogRepository();
        $this->mapper = $mapper ?? new CaseLogRowMapper();
        $this->missingDocumentationService = $missingDocumentationService ?? new MissingDocumentationService();
    }

    public function getMapper(): CaseLogRowMapper
    {
        return $this->mapper;
    }

    /**
     * Default window: first day of current month through today (Y-m-d).
     *
     * @return array{from:string,to:string}
     */
    public function defaultDateRange(?string $today = null): array
    {
        $today = $today ?: date('Y-m-d');
        $from = date('Y-m-01', strtotime($today) ?: time());

        return ['from' => $from, 'to' => $today];
    }

    /**
     * Whether the user may view all providers (coding / billing / admin).
     */
    public function canViewAllProviders(int $authUserId = 0): bool
    {
        unset($authUserId);

        if (!class_exists(AclMain::class)) {
            return false;
        }

        return AclMain::aclCheckCore('encounters', 'coding_a')
            || AclMain::aclCheckCore('acct', 'bill')
            || AclMain::aclCheckCore('admin', 'super');
    }

    /**
     * Resolve provider id list for the query (null = no provider restriction).
     *
     * @return list<int>|null
     */
    public function resolveProviderFilter(
        int $authUserId,
        ?int $selectedProviderId,
        bool $canViewAll
    ): ?array {
        $selectedProviderId = $selectedProviderId !== null ? (int) $selectedProviderId : 0;

        if ($canViewAll) {
            if ($selectedProviderId > 0) {
                return [$selectedProviderId];
            }

            // All providers
            return null;
        }

        $scope = $this->missingDocumentationService->getProviderScope($authUserId);
        if ($scope === []) {
            return [];
        }

        if ($selectedProviderId > 0) {
            if (!in_array($selectedProviderId, $scope, true)) {
                throw new CaseLogException('Selected provider is outside your scope');
            }

            return [$selectedProviderId];
        }

        return $scope;
    }

    /**
     * Normalize and validate filter input from request.
     *
     * @param array<string, mixed> $input
     * @return array{
     *   from_date:string,
     *   to_date:string,
     *   facility_id:int,
     *   provider_id:int,
     *   patient_search:string,
     *   pid:int
     * }
     */
    public function normalizeFilters(array $input, ?string $today = null): array
    {
        $defaults = $this->defaultDateRange($today);

        $from = trim((string) ($input['form_from_date'] ?? $input['from_date'] ?? $defaults['from']));
        $to = trim((string) ($input['form_to_date'] ?? $input['to_date'] ?? $defaults['to']));

        // Accept OE display dates if already Y-m-d; pages should convert before call when needed.
        if ($from === '') {
            $from = $defaults['from'];
        }
        if ($to === '') {
            $to = $defaults['to'];
        }

        if ($from > $to) {
            throw new CaseLogException('From date must be on or before To date');
        }

        $patientSearch = trim((string) ($input['form_patient'] ?? $input['patient_search'] ?? ''));
        $pid = (int) ($input['form_pid'] ?? $input['pid'] ?? 0);
        if ($pid <= 0 && $patientSearch !== '' && ctype_digit($patientSearch)) {
            $pid = (int) $patientSearch;
        }

        return [
            'from_date' => $from,
            'to_date' => $to,
            'facility_id' => (int) ($input['form_facility'] ?? $input['facility_id'] ?? 0),
            'provider_id' => (int) ($input['form_provider'] ?? $input['provider_id'] ?? 0),
            'patient_search' => $patientSearch,
            'pid' => $pid,
        ];
    }

    /**
     * @param array<string, mixed> $input Request-like filters (Y-m-d dates)
     * @return list<array<string, mixed>> Mapped rows
     */
    public function search(int $authUserId, array $input, ?bool $canViewAll = null): array
    {
        $filters = $this->normalizeFilters($input);
        $canViewAll ??= $this->canViewAllProviders($authUserId);

        $providerIds = $this->resolveProviderFilter(
            $authUserId,
            $filters['provider_id'] > 0 ? $filters['provider_id'] : null,
            $canViewAll
        );

        if (is_array($providerIds) && $providerIds === []) {
            return [];
        }

        $repoFilters = [
            'from_date' => $filters['from_date'],
            'to_date' => $filters['to_date'],
            'facility_id' => $filters['facility_id'] > 0 ? $filters['facility_id'] : null,
            'provider_ids' => $providerIds,
            'pid' => $filters['pid'] > 0 ? $filters['pid'] : null,
            'patient_search' => $filters['patient_search'] !== '' ? $filters['patient_search'] : null,
        ];

        $raw = $this->repository->findProcedureLines($repoFilters);

        return $this->mapper->mapRawRows($raw);
    }

    /**
     * Providers available in the filter dropdown for this user.
     *
     * @return list<array{id:int,name:string}>
     */
    public function providersForFilter(int $authUserId, ?bool $canViewAll = null): array
    {
        $canViewAll ??= $this->canViewAllProviders($authUserId);
        if ($canViewAll) {
            return $this->repository->listProviders(null);
        }

        $scope = $this->missingDocumentationService->getProviderScope($authUserId);

        return $this->repository->listProviders($scope);
    }

    /**
     * @return list<array{id:int,name:string}>
     */
    public function facilitiesForFilter(): array
    {
        return $this->repository->listFacilities();
    }

    /**
     * Write CSV to an open stream (e.g. php://output).
     *
     * @param resource $stream
     * @param list<array<string, mixed>> $mappedRows
     */
    public function writeCsv($stream, array $mappedRows): void
    {
        // UTF-8 BOM for Excel
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $this->mapper->csvHeaders());
        foreach ($mappedRows as $row) {
            fputcsv($stream, $this->mapper->csvRow($row));
        }
    }

    public function csvFilename(string $fromDate, string $toDate): string
    {
        $from = preg_replace('/\D+/', '', $fromDate) ?: 'start';
        $to = preg_replace('/\D+/', '', $toDate) ?: 'end';

        return 'case_log_' . $from . '_' . $to . '.csv';
    }
}
