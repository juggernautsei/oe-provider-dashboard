<?php

/**
 * Lightweight unit runner for environments missing PHPUnit XML extensions.
 *
 * Usage: php tests/run_unit_tests.php
 *
 * @package OpenEMR
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Juggernaut\ProviderDashboard\Module\Exception\CaseLogException;
use Juggernaut\ProviderDashboard\Module\Service\BulkEsignService;
use Juggernaut\ProviderDashboard\Module\Service\CaseLog\CaseLogRepository;
use Juggernaut\ProviderDashboard\Module\Service\CaseLog\CaseLogRowMapper;
use Juggernaut\ProviderDashboard\Module\Service\CaseLog\CaseLogService;
use Juggernaut\ProviderDashboard\Module\Service\MissingDocumentationEvaluator;
use Juggernaut\ProviderDashboard\Module\Service\MissingDocumentationService;

$failures = 0;
$passes = 0;

function assert_true(bool $cond, string $msg): void
{
    global $failures, $passes;
    if ($cond) {
        ++$passes;
        echo "  PASS  $msg\n";
        return;
    }
    ++$failures;
    echo "  FAIL  $msg\n";
}

function assert_same(mixed $expected, mixed $actual, string $msg): void
{
    assert_true($expected === $actual, $msg . ' (expected ' . var_export($expected, true) . ' got ' . var_export($actual, true) . ')');
}

echo "MissingDocumentationEvaluator\n";
$ev = new MissingDocumentationEvaluator();
assert_true($ev->shouldSurface(true, false, false), 'surface signature gap');
assert_true(!$ev->shouldSurface(false, false, false), 'hide complete encounter');
assert_same(2, count($ev->filterUnsignedForms([
    ['id' => 1, 'is_signed' => true],
    ['id' => 2, 'is_signed' => false],
    ['id' => 3],
])), 'filter unsigned forms');
assert_true($ev->needsDocumentation([]), 'needs documentation when no forms');
assert_true($ev->needsCoding(''), 'needs coding when empty');
assert_same('Needs signature', $ev->resolveStatus(false, true, false), 'status needs signature');
assert_same('Unsigned / uncoded', $ev->resolveStatus(false, true, true), 'status unsigned/uncoded');
assert_same(['A', 'B'], $ev->uniqueSignerNames([
    ['is_signed' => true, 'signers' => 'A / B'],
    ['is_signed' => true, 'signers' => 'A'],
]), 'unique signers');
$payloads = $ev->collectUnsignedFormPayloads([
    ['encounter' => 9, 'pid' => 1, 'unsigned_forms' => [['id' => 4, 'formdir' => 'vitals', 'form_name' => 'V']]],
]);
assert_same(1, count($payloads), 'collect payloads count');
assert_same(4, $payloads[0]['id'], 'collect payloads id');
assert_same([1, 2, 3], $ev->mergeProviderIds([1, 0], [2, 3], [1]), 'merge provider ids');

echo "BulkEsignService\n";
$bulk = new BulkEsignService();
$r = $bulk->signForms([], 1, '', static fn (): bool => false, static function (): void {
});
assert_same(BulkEsignService::STATUS_SUCCESS, $r['status'], 'empty list success');
assert_same(0, $r['signed'], 'empty list signed 0');

$r = $bulk->signForms(
    [['id' => 1, 'formdir' => 'vitals', 'encounter' => 1, 'form_name' => 'V']],
    0,
    '',
    static fn (): bool => false,
    static function (): void {
    }
);
assert_same(BulkEsignService::STATUS_FAILURE, $r['status'], 'missing user fails');

$signed = [];
$r = $bulk->signForms(
    [
        ['id' => 1, 'formdir' => 'vitals', 'encounter' => 10, 'form_name' => 'V'],
        ['id' => 2, 'formdir' => 'notes', 'encounter' => 10, 'form_name' => 'N'],
    ],
    5,
    'amend',
    static fn (int $id): bool => $id === 2,
    static function (int $id, string $dir, int $enc, int $uid, string $note) use (&$signed): void {
        $signed[] = [$id, $uid, $note];
    }
);
assert_same(BulkEsignService::STATUS_SUCCESS, $r['status'], 'partial skip success');
assert_same(1, $r['signed'], 'one signed');
assert_same(1, $r['skipped'], 'one skipped');
assert_same([[1, 5, 'amend']], $signed, 'signer args');

$r = $bulk->signForms(
    [
        ['id' => 1, 'formdir' => 'vitals', 'encounter' => 10, 'form_name' => 'Ok'],
        ['id' => 2, 'formdir' => 'vitals', 'encounter' => 10, 'form_name' => 'Bad'],
    ],
    1,
    '',
    static fn (): bool => false,
    static function (int $id): void {
        if ($id === 2) {
            throw new RuntimeException('boom');
        }
    }
);
assert_same(BulkEsignService::STATUS_SUCCESS, $r['status'], 'partial error still success if any signed');
assert_same(1, $r['signed'], 'partial signed');
assert_same(1, $r['errors'], 'partial errors');

$r = $bulk->signForms(
    [['id' => 0, 'formdir' => 'x', 'encounter' => 1, 'form_name' => 'Bad']],
    1,
    '',
    static fn (): bool => false,
    static function (): void {
    }
);
assert_same(BulkEsignService::STATUS_FAILURE, $r['status'], 'all errors fail');

echo "CaseLogRowMapper\n";
$mapper = new CaseLogRowMapper();
assert_same(10, $mapper->resolveActingProviderId(10, 20), 'acting provider prefers billing');
assert_same(20, $mapper->resolveActingProviderId(0, 20), 'acting provider falls back to encounter');
assert_same('Office', $mapper->resolveProcedureDescription('Office', 'Cat'), 'description prefers billing text');
assert_same('Cat', $mapper->resolveProcedureDescription('  ', 'Cat'), 'description falls back to catalog');
assert_same(
    '99213 — ' . CaseLogRowMapper::NO_DESCRIPTION_MARKER,
    $mapper->formatProcedureLabel('99213', ''),
    'label marks missing description'
);
$mapped = $mapper->mapRawRow([
    'date_of_service' => '2026-03-15 09:00:00',
    'encounter' => 5,
    'pid' => 1,
    'pubpid' => 'P1',
    'fname' => 'Ann',
    'lname' => 'Patient',
    'acting_provider_id' => 2,
    'ulname' => 'Doc',
    'ufname' => 'Bob',
    'facility_name' => 'Main',
    'code' => '99213',
    'code_text' => 'Visit',
    'units' => 1,
]);
assert_same('2026-03-15', $mapped['date_of_service'], 'map truncates DOS');
assert_same('99213 — Visit', $mapped['procedure_label'], 'map procedure label');
assert_same('Doc, Bob', $mapped['acting_provider'], 'map provider name');

echo "CaseLogService\n";
$svc = new CaseLogService(
    new class extends CaseLogRepository {
        public function findProcedureLines(array $filters): array
        {
            return [[
                'date_of_service' => '2026-01-05',
                'encounter' => 1,
                'pid' => 1,
                'pubpid' => 'X',
                'fname' => 'P',
                'lname' => 'L',
                'acting_provider_id' => 1,
                'ulname' => 'D',
                'ufname' => 'R',
                'facility_name' => 'F',
                'code' => '100',
                'code_text' => 'Proc',
                'units' => 1,
            ]];
        }
    },
    new CaseLogRowMapper(),
    new class extends MissingDocumentationService {
        public function getProviderScope(int $authUserId): array
        {
            return $authUserId > 0 ? [$authUserId] : [];
        }
    }
);
$range = $svc->defaultDateRange('2026-03-15');
assert_same('2026-03-01', $range['from'], 'default from is month start');
assert_same('2026-03-15', $range['to'], 'default to is today');
assert_same([7], $svc->resolveProviderFilter(7, null, false), 'scope filter');
assert_same(null, $svc->resolveProviderFilter(7, null, true), 'elevated all providers');
$rows = $svc->search(1, ['from_date' => '2026-01-01', 'to_date' => '2026-01-31'], false);
assert_same(1, count($rows), 'search maps one row');
assert_same('100 — Proc', $rows[0]['procedure_label'], 'search procedure label');
assert_same('case_log_20260101_20260131.csv', $svc->csvFilename('2026-01-01', '2026-01-31'), 'csv filename');

$threw = false;
try {
    $svc->normalizeFilters(['from_date' => '2026-02-10', 'to_date' => '2026-02-01']);
} catch (CaseLogException $e) {
    $threw = true;
}
assert_true($threw, 'normalize rejects inverted dates');

echo "\n$passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
