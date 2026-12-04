<?php

declare(strict_types=1);

namespace Juggernaut\ProviderDashboard\Module\Tests\Unit\CaseLog;

use Juggernaut\ProviderDashboard\Module\Service\CaseLog\CaseLogRowMapper;
use PHPUnit\Framework\TestCase;

final class CaseLogRowMapperTest extends TestCase
{
    private CaseLogRowMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new CaseLogRowMapper();
    }

    public function testResolveActingProviderPrefersBillingLine(): void
    {
        $this->assertSame(10, $this->mapper->resolveActingProviderId(10, 20));
        $this->assertSame(20, $this->mapper->resolveActingProviderId(0, 20));
        $this->assertSame(20, $this->mapper->resolveActingProviderId(null, 20));
        $this->assertSame(0, $this->mapper->resolveActingProviderId(0, 0));
    }

    public function testResolveProcedureDescriptionPrefersBillingThenCatalog(): void
    {
        $this->assertSame(
            'Office visit',
            $this->mapper->resolveProcedureDescription('Office visit', 'Other')
        );
        $this->assertSame(
            'From catalog',
            $this->mapper->resolveProcedureDescription('  ', 'From catalog')
        );
        $this->assertSame(
            '',
            $this->mapper->resolveProcedureDescription(null, null)
        );
    }

    public function testFormatProcedureLabelMarksMissingDescription(): void
    {
        $this->assertSame(
            '99213 — Office/outpatient visit',
            $this->mapper->formatProcedureLabel('99213', 'Office/outpatient visit')
        );
        $this->assertSame(
            '99213-25 — Office/outpatient visit',
            $this->mapper->formatProcedureLabel('99213', 'Office/outpatient visit', '25')
        );
        $this->assertSame(
            '99213 — ' . CaseLogRowMapper::NO_DESCRIPTION_MARKER,
            $this->mapper->formatProcedureLabel('99213', '')
        );
    }

    public function testFormatPersonName(): void
    {
        $this->assertSame('Doe, Jane A', $this->mapper->formatPersonName('Doe', 'Jane', 'A'));
        $this->assertSame('Doe, Jane', $this->mapper->formatPersonName('Doe', 'Jane', ''));
        $this->assertSame('Jane', $this->mapper->formatPersonName('', 'Jane', null));
        $this->assertSame('', $this->mapper->formatPersonName(null, null, null));
    }

    public function testResolveFacilityName(): void
    {
        $this->assertSame('Main Clinic', $this->mapper->resolveFacilityName('Main Clinic', 'Legacy'));
        $this->assertSame('Legacy', $this->mapper->resolveFacilityName('', 'Legacy'));
    }

    public function testMapRawRowBuildsDto(): void
    {
        $mapped = $this->mapper->mapRawRow([
            'date_of_service' => '2026-03-15 09:30:00',
            'encounter' => 42,
            'pid' => 7,
            'pubpid' => 'P7',
            'fname' => 'Pat',
            'lname' => 'Patient',
            'mname' => '',
            'acting_provider_id' => 3,
            'ulname' => 'Smith',
            'ufname' => 'Ann',
            'umname' => '',
            'facility_name' => 'West Wing',
            'facility_text' => '',
            'code_type' => 'CPT4',
            'code' => '99213',
            'modifier' => '25',
            'code_text' => 'Office visit',
            'catalog_code_text' => 'Ignored',
            'units' => 1,
        ]);

        $this->assertSame('2026-03-15', $mapped['date_of_service']);
        $this->assertSame(42, $mapped['encounter']);
        $this->assertSame('Patient, Pat', $mapped['patient_name']);
        $this->assertSame('Smith, Ann', $mapped['acting_provider']);
        $this->assertSame('West Wing', $mapped['facility_name']);
        $this->assertSame('99213-25 — Office visit', $mapped['procedure_label']);
        $this->assertFalse($mapped['missing_description']);
    }

    public function testCsvHeadersAndRowOrder(): void
    {
        $headers = $this->mapper->csvHeaders();
        $this->assertSame('Date of Service', $headers[0]);
        $this->assertSame('Acting Provider', $headers[1]);
        $this->assertSame('Facility', $headers[2]);
        $this->assertSame('Procedure', $headers[3]);

        $mapped = $this->mapper->mapRawRow([
            'date_of_service' => '2026-01-01',
            'encounter' => 1,
            'pid' => 2,
            'pubpid' => 'X',
            'fname' => 'A',
            'lname' => 'B',
            'acting_provider_id' => 1,
            'ulname' => 'Doc',
            'ufname' => 'Z',
            'facility_name' => 'F',
            'code' => '100',
            'code_text' => 'Proc',
            'units' => 2,
        ]);
        $csv = $this->mapper->csvRow($mapped);
        $this->assertCount(count($headers), $csv);
        $this->assertSame('2026-01-01', $csv[0]);
        $this->assertSame('Doc, Z', $csv[1]);
        $this->assertSame('F', $csv[2]);
        $this->assertSame(1, $csv[7]);
    }
}
