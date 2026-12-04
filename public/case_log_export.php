<?php

/**
 * Case log CSV export (POST + CSRF). Prefer export via case_log.php; this endpoint
 * remains for direct/bookmark-friendly POSTs with the same field names.
 *
 * @package OpenEMR
 * @license https://www.gnu.org/licenses/gpl-3.0.html GNU GPL-3.0-only
 */

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

use Juggernaut\ProviderDashboard\Module\Exception\CaseLogException;
use Juggernaut\ProviderDashboard\Module\Service\CaseLog\CaseLogService;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo xlt('Invalid method');
    exit;
}

if (!provider_dashboard_verify_csrf($_POST['csrf_token_form'] ?? null)) {
    http_response_code(403);
    echo xlt('Authentication Error');
    exit;
}

$ctx = provider_dashboard_context();
$userId = (int) $ctx['authUserID'];
$service = new CaseLogService();
$canViewAll = $service->canViewAllProviders($userId);
$defaults = $service->defaultDateRange();

$fromRaw = (string) ($_POST['form_from_date'] ?? '');
$toRaw = (string) ($_POST['form_to_date'] ?? '');
$fromYmd = function_exists('DateToYYYYMMDD') ? DateToYYYYMMDD($fromRaw) : $fromRaw;
$toYmd = function_exists('DateToYYYYMMDD') ? DateToYYYYMMDD($toRaw) : $toRaw;

$input = [
    'from_date' => $fromYmd ?: $defaults['from'],
    'to_date' => $toYmd ?: $defaults['to'],
    'form_facility' => $_POST['form_facility'] ?? 0,
    'form_provider' => $_POST['form_provider'] ?? 0,
    'form_patient' => $_POST['form_patient'] ?? '',
];

try {
    $rows = $service->search($userId, $input, $canViewAll);
} catch (CaseLogException $e) {
    http_response_code(400);
    echo text($e->getMessage());
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo xlt('Could not export case log.');
    exit;
}

$filename = $service->csvFilename($input['from_date'], $input['to_date']);
header('Pragma: public');
header('Expires: 0');
header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$out = fopen('php://output', 'w');
if ($out !== false) {
    $service->writeCsv($out, $rows);
    fclose($out);
}
exit;
