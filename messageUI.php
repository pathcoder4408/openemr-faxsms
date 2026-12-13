<?php

/**
 * Fax and SMS Module UI Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2018-2024 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

//header("Permissions-Policy: speaker=(self)");
//header("Feature-Policy: speaker 'self'");

$sessionAllowWrite = true;
require_once(__DIR__ . "/../../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Messaging\SendNotificationEvent;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Enums\ServiceType;
use OpenEMR\Modules\FaxSMS\View\MessageUiProfile;

$assetBase = OEGlobalsBag::getInstance()->getWebRoot() . "/interface/modules/custom_modules/oe-module-faxsms/public";

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$faxsmsServiceType = $_REQUEST['type'] ?? null;
// Re-map the request channel to a known literal. This whitelists the value
// AND breaks request taint at the source: $serviceType is now one of four
// compile-time constants, never the raw $_REQUEST value. Everything
// MessageUiProfile builds from it (tab labels, column headers, raw <th>
// markup) is therefore no longer "echoed user input" to the Semgrep
// echoed-request taint rule. Do NOT collapse this back to a pass-through of
// the raw request value (e.g. is_string(...) ? $faxsmsServiceType : '').
$serviceType = match ($faxsmsServiceType) {
    'sms' => 'sms',
    'email' => 'email',
    'fax' => 'fax',
    default => '',
};
$clientApp = AppDispatch::getApiService($serviceType);
$service = $clientApp::getServiceType();
$serviceEnum = ServiceType::fromValue($service);
$title = $serviceEnum->getTranslatedDisplayName();
$tabTitle = $serviceType == "sms" ? xlt('SMS') : ($serviceType == "email" ? xlt('Email') : xlt('FAX'));
// Single source of truth for which tabs/columns this service+channel renders.
$uiTabs = MessageUiProfile::tabs($serviceEnum, $serviceType);
$site_id = $session->get('site_id');
?>
<!DOCTYPE html>
<html>
<head>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo $tabTitle ?? ''; ?></title>
    <link rel="stylesheet" href="<?php echo OEGlobalsBag::getInstance()->getKernel()->getAssetsRelative(); ?>/dropzone/dist/dropzone.css?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>">
    <script src="<?php echo OEGlobalsBag::getInstance()->getKernel()->getAssetsRelative(); ?>/utif2/UTIF.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>
    <?php
    if (!$clientApp->verifyAcl()) {
        die("<h3>" . xlt("Not Authorised!") . "</h3>");
    }
    Header::setupHeader(['opener', 'datetime-picker', 'jspdf']);
    echo "<script>let pid=" . js_escape($pid ?? 0) . ";let portalUrl=" . js_escape($clientApp->portalUrl ?? '') .
        ";let currentService=" . js_escape($service) . ";let serviceType=" . js_escape($serviceType) . ";let csrfToken=" . js_escape(CsrfUtils::collectCsrfToken($session, 'contact-form')) . "</script>";
    echo ServiceType::renderJsConstants();
    ?>
    <script type="text/javascript" src="<?php echo OEGlobalsBag::getInstance()->getKernel()->getAssetsRelative(); ?>/dropzone/dist/dropzone.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>
    <script type="text/javascript" src="<?php echo $assetBase; ?>/js/messageUI.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>&amp;faxrev=senthistory3"></script>

    <script>
        $(function () {
            $('.datepicker').datetimepicker({
                <?php
                $datetimepicker_timepicker = false;
                $datetimepicker_showseconds = false;
                $datetimepicker_formatInput = false;
                require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php');
                ?>
            })
            let dateRange = new Date(new Date().setDate(new Date().getDate() - 1))
            $('#fromdate').val(dateRange.toJSON().slice(0, 10))
            $('#todate').val(new Date().toJSON().slice(0, 10))

            // Action anchors now use href="#" as a focusable/pointer affordance
            // only; their behavior lives in onclick. Cancel the navigation
            // default so a click never jumps the page. Tab links use
            // href="#<id>" (a fragment) and are not matched by a[href="#"].
            $(document).on('click', 'a[href="#"]', function (e) {
                e.preventDefault()
            })

            retrieveMsgs()
            $('#received').tab('show')
        })

        <?php
        $param = [
            'is_universal' => 1,
            'modal_size' => 'modal-mlg',
            'modal_height' => 775,
            'modal_size_height' => 'full',
            'type' => 'email'
        ];
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(
            new SendNotificationEvent($pid ?? 0, $param),
            SendNotificationEvent::JAVASCRIPT_READY_NOTIFICATION_POST
        );
        ?>

    </script>

<!-- fax-row-ocr-v1 -->
<?php if ($serviceEnum === ServiceType::ETHERFAX && \OpenEMR\Common\Acl\AclMain::aclCheckCore('admin', 'super')) {
    $ocrSession = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getCoreSession();
    $ocrToken = $ocrSession->get('ocr_csrf');
    if (!is_string($ocrToken) || $ocrToken === '') {
        $ocrToken = bin2hex(random_bytes(32));
        $ocrSession->set('ocr_csrf', $ocrToken);
    }
?>
<script>
$(function () {
    const token = <?php echo js_escape($ocrToken); ?>;
    const endpoint = '../oe-module-ocr-import-services/public/fax_ocr.php';
    const pane = document.getElementById('received');
    if (!pane) return;
    function addOcrActions() {
        pane.querySelectorAll('tr').forEach(row => {
            const check = row.querySelector('input.delete-fax-checkbox');
            const view = Array.from(row.querySelectorAll('a[onclick]')).find(a => a.querySelector('.fa-file-pdf'));
            if (!check || !view || row.querySelector('.fax-row-ocr')) return;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-link p-0 mr-2 text-success fax-row-ocr';
            button.title = 'OCR Read & File';
            button.setAttribute('aria-label', button.title);
            const icon = document.createElement('i');
            icon.className = 'fa fa-file-alt';
            icon.setAttribute('aria-hidden', 'true');
            button.appendChild(icon);
            button.addEventListener('click', () => {
                const form = document.createElement('form');
                form.method = 'POST'; form.action = endpoint; form.target = '_blank';
                form.setAttribute('rel', 'noopener');
                for (const [name,value] of Object.entries({csrf_token:token, fax_row_job:check.value, fax_row_id:check.dataset.faxRowId || ""})) {
                    const field = document.createElement('input'); field.type = 'hidden'; field.name = name; field.value = value; form.appendChild(field);
                }
                document.body.appendChild(form); form.submit(); form.remove();
            });
            view.after(button);
        });
    }
    // FAX_OCR_INBOX_REFRESH_V1
    // Receive only a generic same-origin notification after verified filing.
    // Refresh via the existing inbox UI using its current date filters.
    try {
        const faxRefreshChannel = new BroadcastChannel('openemr-etherfax-inbox-refresh-v1');
        let faxRefreshTimer;
        faxRefreshChannel.addEventListener('message', event => {
            if (event.data !== 'refresh' || typeof retrieveMsgs !== 'function') return;
            clearTimeout(faxRefreshTimer);
            faxRefreshTimer = setTimeout(() => retrieveMsgs(), 300);
        });
        window.addEventListener('pagehide', () => {
            clearTimeout(faxRefreshTimer);
            faxRefreshChannel.close();
        }, {once:true});
    } catch (_) { /* Manual inbox refresh remains available. */ }
    new MutationObserver(addOcrActions).observe(pane, {childList:true,subtree:true});
    addOcrActions();
});
</script>
<?php } ?>

</head>
<body class="body_top">
    <!--<iframe src="library/rc_phone_widget.php" style="width: 100%; height: 100%;"></iframe>-->
    <div class="sticky-top">
        <nav class="navbar navbar-expand-xl navbar-light bg-light">
            <div class="container">
                <a class="navbar-brand" href="#"><h4><?php echo $title; ?><i class="brand ml-1" id="brand-top"></i></h4></a>
                <button type="button" class="bg-primary navbar-toggler mr-auto" data-toggle="collapse" data-target="#nav-header-collapse">
                    <span class="navbar-toggler-icon"></span>
                </button>
                <div class="collapse navbar-collapse" id="nav-header-collapse">
                    <form class="navbar-form navbar-left form-inline" method="GET" role="search">
                        <div class="form-group">
                            <label for="fromdate" class="mx-1 font-weight-bolder" for="formdate"><?php echo xlt('Activities From Date') ?>:</label>
                            <input type="text" id="fromdate" name="fromdate" class="form-control input-sm datepicker" placeholder="YYYY-MM-DD" value=''>
                        </div>
                        <div class="form-group">
                            <label class="mx-1 font-weight-bolder" for="todate"><?php echo xlt('To Date') ?>:</label>
                            <input type="text" id="todate" name="todate" class="form-control input-sm datepicker" placeholder="YYYY-MM-DD" value=''>
                        </div>
                        <div class="form-group">
                            <button type="button" class="btn btn-primary btn-search" onclick="retrieveMsgs(event,this)" title="<?php echo xla('Click to get current history.') ?>"></button>
                        </div>
                        <?php if ($serviceType === 'fax' && $clientApp instanceof \OpenEMR\Modules\FaxSMS\Controller\EtherFaxActions) { ?>
                            <label class="ml-2"><input type="checkbox" id="fax-sent-history" class="mr-1"> <?php echo xlt('Filter Sent by dates'); ?></label>
                            <small class="ml-2 text-muted"><?php echo xlt('Sent: last 7 days by default'); ?></small>
                        <?php } ?>
                    </form>
                    <?php if ($clientApp->verifyAcl('patients', 'appt')) { ?>
                        <div class="nav-item dropdown ml-auto">
                            <button class="btn btn-lg btn-link dropdown-toggle" data-toggle="dropdown" role="button" aria-expanded="false">
                                <?php echo xlt('Account Actions'); ?><span class="caret"></span>
                            </button>
                            <div class="dropdown-menu" role="menu">
                                <a class="dropdown-item" href="#" onclick="doSetup(event)"><?php echo xlt('Account Credentials'); ?></a>
                                <?php if ($serviceType == 'sms') { ?>
                                    <a class="dropdown-item" href="#" onclick="popNotify('', './library/rc_sms_notification.php?dryrun=1&type=sms&site=<?php echo attr($site_id) ?>')"><?php echo xlt('Test SMS Reminders'); ?></a>
                                    <a class="dropdown-item" href="#" onclick="popNotify('live', './library/rc_sms_notification.php?type=sms&site=<?php echo attr($site_id) ?>')"><?php echo xlt('Send SMS Reminders'); ?></a>
                                <?php } ?>
                                <?php if ($serviceType == 'email') { ?>
                                    <a class="dropdown-item" href="#" onclick="popNotify('', './library/rc_sms_notification.php?dryrun=1&type=email&site=<?php echo attr($site_id) ?>')"><?php echo xlt('Test Email Reminders'); ?></a>
                                    <a class="dropdown-item" href="#" onclick="popNotify('live', './library/rc_sms_notification.php?type=email&site=<?php echo attr($site_id) ?>')"><?php echo xlt('Send Email Reminders'); ?></a>
                                <?php } ?>
                                <?php if ($serviceEnum === ServiceType::ETHERFAX) { ?>
                                    <a class="dropdown-item" href="#" onclick="docInfo(event, portalUrl)"><?php echo xlt('Portal Gateway'); ?></a>
                                <?php } ?>
                            </div>
                            <?php if ($serviceEnum === ServiceType::ETHERFAX && \OpenEMR\Common\Acl\AclMain::aclCheckCore('admin','super')) { ?>
                                <a class="btn btn-outline-primary" href="verified_status.php" target="_blank" rel="noopener">Check Delivery Status</a>
                            <?php } ?>
                            <?php if ($serviceEnum === ServiceType::ETHERFAX) { ?>
                                <button type="button" class="nav-item btn btn-secondary btn-transmit" onclick="docInfo(event, portalUrl)"><?php echo xlt('Account Portal'); ?>
                                </button>
                            <?php } ?>
                        </div>
                    <?php } ?>
                </div><!-- /.navbar-collapse -->
        </nav>
    </div>
    <div class="container-fluid main-container mt-3">
<!-- etherfax-ocr-expansion -->
<?php if ($serviceEnum === ServiceType::ETHERFAX && \OpenEMR\Common\Acl\AclMain::aclCheckCore('admin', 'super')) { ?>
<div class="mb-2"><a class="btn btn-primary" href="../oe-module-ocr-import-services/public/fax_ocr.php" target="_blank" rel="noopener">Fax OCR &amp; Filing</a></div>
<?php } ?>

        <div class="row">
            <div class="col-md-10 offset-md-1 content">
                <h3><?php echo xlt("Activities") ?><i class="brand ml-1" id="brand"></i></h3>
                <!-- FAX OCR BRIDGE V1 -->
<?php if ($serviceType === 'fax' && \OpenEMR\Common\Acl\AclMain::aclCheckCore('admin', 'super') && $clientApp->verifyAcl('patients', 'docs')) { ?>
<div class="alert alert-info mb-2">
    <strong>Fax OCR &amp; Filing</strong>
    <p>Download the complete received fax using the existing fax controls, then upload it for OCR and patient review. Verify the patient and category before filing.</p>
    <a class="btn btn-primary" href="../oe-module-ocr-import-services/public/upload.php">Read fax PDF with OCR</a>
    <a class="btn btn-secondary" href="../oe-module-ocr-import-services/public/review_assign.php">Review OCR documents</a>
</div>
<?php } ?>
<div id="dashboard" class="card">
                    <!-- Nav tabs -->
                    <ul id="tab-menu" class="nav nav-pills mb-1" role="tablist">
                        <?php $faxsmsFirstTab = true; ?>
                        <?php foreach ($uiTabs as $faxsmsTab) {
                            $faxsmsId = is_string($faxsmsTab['id'] ?? null) ? $faxsmsTab['id'] : '';
                            $faxsmsLabel = is_string($faxsmsTab['navLabel'] ?? null) ? $faxsmsTab['navLabel'] : '';
                            $faxsmsRefresh = is_string($faxsmsTab['refresh'] ?? null) ? $faxsmsTab['refresh'] : '';
                            ?>
                            <li class="nav-item" role="tab">
                                <a class="nav-link<?php echo $faxsmsFirstTab ? ' active' : ''; ?>" href="#<?php echo attr($faxsmsId); ?>" aria-controls="<?php echo attr($faxsmsId); ?>" role="tab" data-toggle="tab"><?php echo $faxsmsLabel; ?>
                                    <?php if ($faxsmsId === 'failed' && $clientApp instanceof \OpenEMR\Modules\FaxSMS\Controller\EtherFaxActions) { ?>
                                        <span id="fax-failed-count" class="badge badge-secondary ml-1"><?php echo (int)$clientApp->failedQueueCount(); ?></span>
                                    <?php } ?>
                                    <?php if ($faxsmsRefresh !== '') { ?>
                                        <span class="fa fa-redo ml-1" onclick="<?php echo attr($faxsmsRefresh); ?>"
                                            title="<?php echo xla('Click to refresh using current date range. Refreshing just this tab.'); ?>"></span>
                                    <?php } ?>
                                </a>
                            </li>
                            <?php $faxsmsFirstTab = false; ?>
                        <?php } ?>
                        <?php if ($serviceType == 'email') {
                            $param = ['is_universal' => 1, 'type' => 'email'];
                            OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(
                                new SendNotificationEvent($pid ?? 0, $param),
                                SendNotificationEvent::ACTIONS_RENDER_NOTIFICATION_POST
                            );
                        } ?>
                    </ul>
                    <!-- Tab panes -->
                    <div class="tab-content">
                        <?php $faxsmsFirstPane = true; ?>
                        <?php
                        $localOutbound = [];
                        if ($serviceType === 'fax' && $clientApp instanceof \OpenEMR\Modules\FaxSMS\Controller\EtherFaxActions) {
                            try { $localOutbound = $clientApp->localOutboundRows(); }
                            catch (\Throwable $e) { error_log('Fax local outbound view failed: ' . get_class($e)); }
                        }
                        foreach ($uiTabs as $faxsmsTab) {
                            $faxsmsId = is_string($faxsmsTab['id'] ?? null) ? $faxsmsTab['id'] : '';
                            $faxsmsType = is_string($faxsmsTab['type'] ?? null) ? $faxsmsTab['type'] : 'table';
                            $faxsmsTableId = is_string($faxsmsTab['tableId'] ?? null) ? $faxsmsTab['tableId'] : '';
                            $faxsmsCols = is_array($faxsmsTab['columns'] ?? null) ? $faxsmsTab['columns'] : [];
                            ?>
                            <div role="tabpanel" class="container-fluid tab-pane fade<?php echo $faxsmsFirstPane ? ' show active' : ''; ?>" id="<?php echo attr($faxsmsId); ?>">
                                <?php if ($faxsmsType === 'dropzone') { ?>
                                    <div class="panel container-fluid">
                                        <div id="fax-queue-container">
                                            <div id="fax-queue">
                                                <form id="faxQueue" method="post" enctype="multipart/form-data" class="dropzone"></form>
                                            </div>
                                        </div>
                                    </div>
                                <?php } else { ?>
                                    <div class="table-responsive">
                                        <table class="table table-sm table-striped" id="<?php echo attr($faxsmsTableId); ?>">
                                            <thead>
                                            <tr>
                                                <?php foreach ($faxsmsCols as $faxsmsCol) {
                                                    if (is_array($faxsmsCol) && isset($faxsmsCol['raw'])) {
                                                        echo is_string($faxsmsCol['raw']) ? $faxsmsCol['raw'] : ''; // Controlled <th> markup from MessageUiProfile (attr()/xlt()-built); untainted via the $serviceType whitelist above.
                                                    } else {
                                                        echo '<th>' . (is_string($faxsmsCol) ? $faxsmsCol : '') . '</th>'; // xlt()-escaped column label from MessageUiProfile; untainted via the $serviceType whitelist above.
                                                    }
                                                } ?>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            <?php if (!empty($localOutbound[$faxsmsId])) { echo $localOutbound[$faxsmsId]; } else { ?>
                                            <tr>
                                                <td><?php echo xlt("No Items Try Refresh"); ?></td>
                                            </tr>
                                            <?php } ?>
                                            </tbody>
                                        </table>
                                    </div>
                                    <?php if ($faxsmsId === 'sent' && $serviceType === 'fax' && $clientApp instanceof \OpenEMR\Modules\FaxSMS\Controller\EtherFaxActions) { ?>
                                        <div class="d-flex align-items-center my-2" id="fax-sent-pagination">
                                            <button type="button" class="btn btn-sm btn-outline-secondary mr-2" id="fax-sent-prev" disabled><?php echo xlt('Previous'); ?></button>
                                            <span class="mr-2"><?php echo xlt('Page'); ?> <span id="fax-sent-page">1</span> · <?php echo xlt('25 per page'); ?></span>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" id="fax-sent-next" <?php echo empty($localOutbound['sentMore']) ? 'disabled' : ''; ?>><?php echo xlt('Next'); ?></button>
                                        </div>
                                    <?php } ?>
                                <?php } ?>
                            </div>
                            <?php $faxsmsFirstPane = false; ?>
                        <?php } ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    </div><!-- /.navbar-container -->
</body>
</html>
