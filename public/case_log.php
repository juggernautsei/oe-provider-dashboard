<?php

/**
 * Case log — procedure lines by acting provider, DOS, facility, and description.
 *
 * @package OpenEMR
 * @license https://www.gnu.org/licenses/gpl-3.0.html GNU GPL-3.0-only
 */

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

use Juggernaut\ProviderDashboard\Module\Exception\CaseLogException;
use Juggernaut\ProviderDashboard\Module\Service\CaseLog\CaseLogService;

$ctx = provider_dashboard_context();
$assetBase = rtrim($ctx['moduleWebPath'], '/');
$webroot = rtrim((string) $ctx['webroot'], '/');
$userId = (int) $ctx['authUserID'];
$csrfToken = provider_dashboard_csrf_token();
$title = 'Case log';

$service = new CaseLogService();
$canViewAll = $service->canViewAllProviders($userId);
$defaults = $service->defaultDateRange();

$errorMessage = '';
$rows = [];
$ran = false;

$displayFrom = $defaults['from'];
$displayTo = $defaults['to'];
$facilityId = 0;
$providerId = 0;
$patientSearch = '';

if (!empty($_POST['form_refresh']) || !empty($_POST['form_csvexport'])) {
    if (!provider_dashboard_verify_csrf($_POST['csrf_token_form'] ?? null)) {
        $errorMessage = xl('Authentication Error');
    } else {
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

        $displayFrom = $input['from_date'];
        $displayTo = $input['to_date'];
        $facilityId = (int) $input['form_facility'];
        $providerId = (int) $input['form_provider'];
        $patientSearch = (string) $input['form_patient'];

        try {
            $rows = $service->search($userId, $input, $canViewAll);
            $ran = true;

            if (!empty($_POST['form_csvexport'])) {
                $filename = $service->csvFilename($displayFrom, $displayTo);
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
            }
        } catch (CaseLogException $e) {
            $errorMessage = $e->getMessage();
        } catch (Throwable $e) {
            $errorMessage = xl('Could not load case log.') . ' ' . $e->getMessage();
        }
    }
}

$facilities = [];
$providers = [];
try {
    $facilities = $service->facilitiesForFilter();
    $providers = $service->providersForFilter($userId, $canViewAll);
} catch (Throwable $e) {
    if ($errorMessage === '') {
        $errorMessage = xl('Could not load filter lists.');
    }
}

$formatDate = static function (string $ymd) {
    if ($ymd === '') {
        return '';
    }
    return function_exists('oeFormatShortDate') ? oeFormatShortDate($ymd) : $ymd;
};
?>
<!doctype html>
<html>
<?php require_once dirname(__DIR__) . '/resources/header_common.php'; ?>
<style>
    @media print {
        #sidebar, .cl-filters, .cl-actions, .custom-menu { display: none !important; }
        #content { padding: 0 !important; }
    }
    .cl-filters .form-control { max-width: 14rem; }
    .cl-missing-desc { color: #b00020; font-style: italic; }
    .cl-count { font-size: 0.9rem; color: #666; }
    .btn-search-primary {
        background: #28a745;
        border-color: #28a745;
        color: #fff;
    }
    .btn-search-primary:hover { color: #fff; opacity: 0.92; }
</style>
<body>
<div class="wrapper d-flex align-items-stretch">
    <nav id="sidebar">
        <div class="custom-menu">
            <button type="button" id="sidebarCollapse" class="btn btn-primary">
                <i class="fa fa-bars"></i>
                <span class="sr-only">Toggle Menu</span>
            </button>
        </div>
        <?php require_once dirname(__DIR__) . '/resources/menu_common.php'; ?>
        <div class="footer"><p>by Juggernaut Systems Express</p></div>
    </nav>

    <div id="content" class="p-4 p-md-5 pt-5">
        <div class="mb-3">
            <h2 class="mb-1"><?php echo xlt('Case log'); ?></h2>
            <p class="text-muted mb-0">
                <?php echo xlt('Procedures by acting provider, date of service, and facility for case documentation. Procedure codes always include descriptions.'); ?>
            </p>
        </div>

        <?php if ($errorMessage !== '') { ?>
            <div class="alert alert-danger" role="alert"><?php echo text($errorMessage); ?></div>
        <?php } ?>

        <form method="post" action="case_log.php" id="case_log_form" class="cl-filters mb-4" onsubmit="return top.restoreSession ? top.restoreSession() : true;">
            <input type="hidden" name="csrf_token_form" value="<?php echo attr($csrfToken); ?>" />
            <input type="hidden" name="form_refresh" id="form_refresh" value="" />
            <input type="hidden" name="form_csvexport" id="form_csvexport" value="" />

            <div class="form-row align-items-end">
                <div class="form-group col-md-2">
                    <label for="form_from_date"><?php echo xlt('From'); ?></label>
                    <input type="text" class="form-control" name="form_from_date" id="form_from_date"
                           value="<?php echo attr($formatDate($displayFrom)); ?>" />
                </div>
                <div class="form-group col-md-2">
                    <label for="form_to_date"><?php echo xlt('To{{Range}}'); ?></label>
                    <input type="text" class="form-control" name="form_to_date" id="form_to_date"
                           value="<?php echo attr($formatDate($displayTo)); ?>" />
                </div>
                <div class="form-group col-md-3">
                    <label for="form_facility"><?php echo xlt('Facility'); ?></label>
                    <select name="form_facility" id="form_facility" class="form-control">
                        <option value=""><?php echo xlt('All'); ?></option>
                        <?php foreach ($facilities as $fac) { ?>
                            <option value="<?php echo attr((string) $fac['id']); ?>"
                                <?php echo $facilityId === (int) $fac['id'] ? ' selected' : ''; ?>>
                                <?php echo text($fac['name']); ?>
                            </option>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-group col-md-3">
                    <label for="form_provider"><?php echo xlt('Acting provider'); ?></label>
                    <select name="form_provider" id="form_provider" class="form-control">
                        <option value=""><?php echo xlt($canViewAll ? 'All' : 'My scope'); ?></option>
                        <?php foreach ($providers as $prov) { ?>
                            <option value="<?php echo attr((string) $prov['id']); ?>"
                                <?php echo $providerId === (int) $prov['id'] ? ' selected' : ''; ?>>
                                <?php echo text($prov['name']); ?>
                            </option>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-group col-md-2">
                    <label for="form_patient"><?php echo xlt('Patient'); ?></label>
                    <input type="text" class="form-control" name="form_patient" id="form_patient"
                           placeholder="<?php echo xla('Name, PID, or ID'); ?>"
                           value="<?php echo attr($patientSearch); ?>" />
                </div>
            </div>

            <div class="cl-actions mt-2">
                <button type="button" class="btn btn-search-primary btn-sm"
                        onclick="document.getElementById('form_refresh').value='true'; document.getElementById('form_csvexport').value=''; document.getElementById('case_log_form').submit();">
                    <i class="fa fa-search"></i> <?php echo xlt('Search'); ?>
                </button>
                <?php if ($ran) { ?>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="window.print();">
                        <i class="fa fa-print"></i> <?php echo xlt('Print'); ?>
                    </button>
                    <button type="button" class="btn btn-secondary btn-sm"
                            onclick="document.getElementById('form_refresh').value=''; document.getElementById('form_csvexport').value='true'; document.getElementById('case_log_form').submit();">
                        <i class="fa fa-download"></i> <?php echo xlt('CSV Export'); ?>
                    </button>
                <?php } ?>
            </div>
        </form>

        <?php if ($ran) { ?>
            <p class="cl-count mb-2">
                <?php echo xlt('Rows'); ?>: <strong><?php echo text((string) count($rows)); ?></strong>
                · <?php echo xlt('Date range'); ?>:
                <?php echo text($formatDate($displayFrom) . ' – ' . $formatDate($displayTo)); ?>
            </p>

            <?php if ($rows === []) { ?>
                <div class="alert alert-info"><?php echo xlt('No procedure lines found for these filters.'); ?></div>
            <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-striped table-sm" id="mymaintable">
                        <thead class="thead-light">
                        <tr>
                            <th><?php echo xlt('Date of service'); ?></th>
                            <th><?php echo xlt('Acting provider'); ?></th>
                            <th><?php echo xlt('Facility'); ?></th>
                            <th><?php echo xlt('Procedure'); ?></th>
                            <th><?php echo xlt('Encounter'); ?></th>
                            <th><?php echo xlt('Patient'); ?></th>
                            <th><?php echo xlt('ID'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $row) { ?>
                            <tr>
                                <td><?php echo text($formatDate((string) $row['date_of_service'])); ?></td>
                                <td><?php echo text((string) $row['acting_provider']); ?></td>
                                <td><?php echo text((string) $row['facility_name']); ?></td>
                                <td class="<?php echo !empty($row['missing_description']) ? 'cl-missing-desc' : ''; ?>">
                                    <?php echo text((string) $row['procedure_label']); ?>
                                </td>
                                <td>
                                    <button type="button" class="btn btn-link btn-sm p-0"
                                            onclick="toEncounter(<?php echo attr((string) (int) $row['pid']); ?>, <?php echo attr((string) (int) $row['encounter']); ?>);">
                                        <?php echo text((string) (int) $row['encounter']); ?>
                                    </button>
                                </td>
                                <td><?php echo text((string) $row['patient_name']); ?></td>
                                <td><?php echo text((string) $row['pubpid']); ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        <?php } ?>
    </div>
</div>

<script src="https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.min.js"></script>
<?php require_once dirname(__DIR__) . '/resources/footer_common.php'; ?>
<script>
    function toEncounter(newpid, enc) {
        top.restoreSession();
        top.RTop.location = <?php echo js_escape($webroot); ?> +
            "/interface/patient_file/summary/demographics.php?set_pid=" + encodeURIComponent(newpid) +
            "&set_encounterid=" + encodeURIComponent(enc);
    }
</script>
</body>
</html>
