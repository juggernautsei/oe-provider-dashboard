<?php

declare(strict_types=1);

namespace Juggernaut\ProviderDashboard\Module\Tests\Unit\CaseLog;

use Juggernaut\ProviderDashboard\Module\Exception\CaseLogException;
use Juggernaut\ProviderDashboard\Module\Service\CaseLog\CaseLogRepository;
use Juggernaut\ProviderDashboard\Module\Service\CaseLog\CaseLogRowMapper;
use Juggernaut\ProviderDashboard\Module\Service\CaseLog\CaseLogService;
use Juggernaut\ProviderDashboard\Module\Service\MissingDocumentationService;
use PHPUnit\Framework\TestCase;

final class CaseLogServiceTest extends TestCase
{
    public function testDefaultDateRangeIsMonthToDate(): void
    {
        $service = new CaseLogService(
            $this->createMock(CaseLogRepository::class),
            new CaseLogRowMapper(),
            $this->createMock(MissingDocumentationService::class)
        );

        $range = $service->defaultDateRange('2026-03-15');
        $this->assertSame('2026-03-01', $range['from']);
        $this->assertSame('2026-03-15', $range['to']);
    }

    public function testNormalizeFiltersRejectsInvertedDates(): void
    {
        $service = new CaseLogService(
            $this->createMock(CaseLogRepository::class),
            new CaseLogRowMapper(),
            $this->createMock(MissingDocumentationService::class)
        );

        $this->expectException(CaseLogException::class);
        $service->normalizeFilters([
            'from_date' => '2026-03-10',
            'to_date' => '2026-03-01',
        ]);
    }

    public function testNormalizeFiltersUsesDefaultsAndPidFromSearch(): void
    {
        $service = new CaseLogService(
            $this->createMock(CaseLogRepository::class),
            new CaseLogRowMapper(),
            $this->createMock(MissingDocumentationService::class)
        );

        $filters = $service->normalizeFilters([
            'form_patient' => '55',
            'form_facility' => '3',
            'form_provider' => '9',
        ], '2026-04-10');

        $this->assertSame('2026-04-01', $filters['from_date']);
        $this->assertSame('2026-04-10', $filters['to_date']);
        $this->assertSame(55, $filters['pid']);
        $this->assertSame(3, $filters['facility_id']);
        $this->assertSame(9, $filters['provider_id']);
    }

    public function testResolveProviderFilterAllowsAllWhenElevated(): void
    {
        $md = $this->createMock(MissingDocumentationService::class);
        $md->expects($this->never())->method('getProviderScope');

        $service = new CaseLogService(
            $this->createMock(CaseLogRepository::class),
            new CaseLogRowMapper(),
            $md
        );

        $this->assertNull($service->resolveProviderFilter(1, null, true));
        $this->assertSame([8], $service->resolveProviderFilter(1, 8, true));
    }

    public function testResolveProviderFilterUsesScopeWhenNotElevated(): void
    {
        $md = $this->createMock(MissingDocumentationService::class);
        $md->method('getProviderScope')->with(5)->willReturn([5, 6]);

        $service = new CaseLogService(
            $this->createMock(CaseLogRepository::class),
            new CaseLogRowMapper(),
            $md
        );

        $this->assertSame([5, 6], $service->resolveProviderFilter(5, null, false));
        $this->assertSame([6], $service->resolveProviderFilter(5, 6, false));
    }

    public function testResolveProviderFilterRejectsOutOfScopeSelection(): void
    {
        $md = $this->createMock(MissingDocumentationService::class);
        $md->method('getProviderScope')->willReturn([1, 2]);

        $service = new CaseLogService(
            $this->createMock(CaseLogRepository::class),
            new CaseLogRowMapper(),
            $md
        );

        $this->expectException(CaseLogException::class);
        $service->resolveProviderFilter(1, 99, false);
    }

    public function testResolveProviderFilterEmptyScopeReturnsEmptyList(): void
    {
        $md = $this->createMock(MissingDocumentationService::class);
        $md->method('getProviderScope')->willReturn([]);

        $service = new CaseLogService(
            $this->createMock(CaseLogRepository::class),
            new CaseLogRowMapper(),
            $md
        );

        $this->assertSame([], $service->resolveProviderFilter(0, null, false));
    }

    public function testSearchMapsRepositoryRows(): void
    {
        $repo = $this->createMock(CaseLogRepository::class);
        $repo->expects($this->once())
            ->method('findProcedureLines')
            ->with($this->callback(static function (array $f): bool {
                return $f['from_date'] === '2026-01-01'
                    && $f['to_date'] === '2026-01-31'
                    && $f['provider_ids'] === [1]
                    && $f['facility_id'] === 2;
            }))
            ->willReturn([
                [
                    'date_of_service' => '2026-01-05 10:00:00',
                    'encounter' => 11,
                    'pid' => 2,
                    'pubpid' => 'P2',
                    'fname' => 'Pat',
                    'lname' => 'Lee',
                    'acting_provider_id' => 1,
                    'ulname' => 'Doc',
                    'ufname' => 'One',
                    'facility_name' => 'Clinic',
                    'code' => '99213',
                    'code_text' => 'Visit',
                    'units' => 1,
                ],
            ]);

        $md = $this->createMock(MissingDocumentationService::class);
        $md->method('getProviderScope')->willReturn([1]);

        $service = new CaseLogService($repo, new CaseLogRowMapper(), $md);
        $rows = $service->search(1, [
            'from_date' => '2026-01-01',
            'to_date' => '2026-01-31',
            'facility_id' => 2,
        ], false);

        $this->assertCount(1, $rows);
        $this->assertSame('99213 — Visit', $rows[0]['procedure_label']);
        $this->assertSame('Doc, One', $rows[0]['acting_provider']);
    }

    public function testSearchReturnsEmptyWhenScopeEmptyWithoutHittingRepository(): void
    {
        $repo = $this->createMock(CaseLogRepository::class);
        $repo->expects($this->never())->method('findProcedureLines');

        $md = $this->createMock(MissingDocumentationService::class);
        $md->method('getProviderScope')->willReturn([]);

        $service = new CaseLogService($repo, new CaseLogRowMapper(), $md);
        $this->assertSame([], $service->search(1, [
            'from_date' => '2026-01-01',
            'to_date' => '2026-01-31',
        ], false));
    }

    public function testWriteCsvAndFilename(): void
    {
        $service = new CaseLogService(
            $this->createMock(CaseLogRepository::class),
            new CaseLogRowMapper(),
            $this->createMock(MissingDocumentationService::class)
        );

        $this->assertSame(
            'case_log_20260101_20260131.csv',
            $service->csvFilename('2026-01-01', '2026-01-31')
        );

        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        $service->writeCsv($stream, [
            (new CaseLogRowMapper())->mapRawRow([
                'date_of_service' => '2026-01-02',
                'encounter' => 9,
                'pid' => 1,
                'pubpid' => 'A',
                'fname' => 'F',
                'lname' => 'L',
                'acting_provider_id' => 1,
                'ulname' => 'P',
                'ufname' => 'R',
                'facility_name' => 'Fac',
                'code' => '1',
                'code_text' => 'Desc',
                'units' => 1,
            ]),
        ]);
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);

        $this->assertNotFalse($content);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringContainsString('Date of Service', $content);
        $this->assertStringContainsString('2026-01-02', $content);
        $this->assertStringContainsString('1 — Desc', $content);
    }
}
