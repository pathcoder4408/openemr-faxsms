<?php
$sessionAllowWrite = true;
require_once __DIR__ . '/../../../globals.php';
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\EtherFaxActions;
use OpenEMR\Modules\FaxSMS\EtherFax\EtherFaxClient;
use OpenEMR\Core\Header;
header('Cache-Control: no-store, private');
$session = SessionWrapperFactory::getInstance()->getActiveSession();
if (!(int)$session->get('authUserID') || !AclMain::aclCheckCore('admin','super') || !AclMain::aclCheckCore('patients','appt') || !AclMain::aclCheckCore('patients','demo')) { http_response_code(403); exit('Access denied'); }
$site = (string)$session->get('site_id');
if ($site === '') { http_response_code(403); exit('Site not established'); }
$native = AppDispatch::getApiService('fax');
if (!$native instanceof EtherFaxActions) { http_response_code(403); exit('etherFAX required'); }
$credentials = $native->getCredentials();
$account = (string)($credentials['account'] ?? '');
if ($account === '') exit('Fax account unavailable');
$subject = 'fax-verified-status-v3';
$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !CsrfUtils::verifyCsrfToken($token,$session,$subject)) { http_response_code(403); exit('Invalid token'); }
    $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$id) { http_response_code(400); exit('Invalid row'); }
    try {
        $row = sqlQuery("SELECT id,job_id,status,JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(details_json),details_json,'{}'),'$.Tag')) AS tag FROM oe_faxsms_queue WHERE id=? AND account=? AND site_id=? AND direction='outbound' AND deleted=0",[$id,$account,$site]);
        if (!$row || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',(string)$row['job_id'])) throw new RuntimeException('Job unavailable');
        $job = (string)$row['job_id'];
        $client = new EtherFaxClient($account,$credentials['username']??null,$credentials['password']??null,$credentials['appKey']??null);
        $client->setTimeout(5);
        $data = $client->getVerifiedStatus($job);
        $outcome = $data ? EtherFaxClient::verifiedOutcome($data,$job) : null;
        if (!$outcome) {
            $message = 'Delivery remains unconfirmed. Provider HTTP: '.(int)$client->getHttpCode().'. No status changed.';
            if ($data) $message .= ' Explicit result: '.(is_numeric($data->FaxResult??null)?(int)$data->FaxResult:'missing').'; completion field: '.(empty($data->CompletedOn)?'missing':'present').'; matching job: '.((string)($data->JobId??'')===$job?'yes':'no').'; pages: '.(is_numeric($data->PagesDelivered??null)?(int)$data->PagesDelivered:'missing').'.';
        } else {
            $state = 'etherfax_verified_'.$outcome;
            // Update only the small status column; never rewrite the PDF-bearing JSON.
            sqlStatement("UPDATE oe_faxsms_queue SET status=? WHERE id=? AND account=? AND site_id=? AND job_id=? AND direction='outbound' AND deleted=0 AND (status IS NULL OR status NOT IN ('etherfax_verified_delivered','etherfax_verified_failed') OR status=?)",[$state,$id,$account,$site,$job,$state]);
            $check = sqlQuery("SELECT status FROM oe_faxsms_queue WHERE id=? AND account=? AND site_id=? AND job_id=? AND direction='outbound' AND deleted=0",[$id,$account,$site,$job]);
            if (($check['status']??'') !== $state) throw new RuntimeException('Status conflict');
            $message = 'Provider confirmed '.$outcome.'. Local queue updated. Result: '.(int)$data->FaxResult.'; completion: '.$data->CompletedOn.'; pages: '.(is_numeric($data->PagesDelivered??null)?(int)$data->PagesDelivered:'not supplied').'.';
            $sync = dirname(__DIR__).'/oe-module-interop/src/FaxLifecycle.php';
            if (preg_match('/^Interop-[a-f0-9]{32}$/D',(string)($row['tag']??''))) {
                try {
                    if (!is_file($sync)) throw new RuntimeException('Interop unavailable');
                    require_once $sync;
                    if (!method_exists(\InteropPreview\FaxLifecycle::class,'syncVerified')) throw new RuntimeException('Interop update required');
                    $ok = \InteropPreview\FaxLifecycle::syncVerified($data,$job,(string)$row['tag'],$state);
                    $message .= $ok ? ' Interop history synchronized.' : ' Interop history not synchronized; check its existing record.';
                } catch (Throwable $e) { $message .= ' Interop history not synchronized; retry this status check after reviewing logs.'; error_log('Verified fax Interop sync failed: '.get_class($e)); }
            }
        }
        if ($data) {
            foreach (['State','ConnectTime','ConnectSpeed','PagesDelivered'] as $field) {
                if (isset($data->$field) && is_numeric($data->$field)) $message .= ' '.$field.': '.(int)$data->$field.'.';
            }
            if (isset($data->FaxResult) && is_numeric($data->FaxResult)) {
                $label = \OpenEMR\Modules\FaxSMS\EtherFax\FaxResult::getFaxResult((int)$data->FaxResult);
                if (is_string($label)) $message .= ' Result description: '.$label.'.';
            }
        }
    } catch (Throwable $e) { $message = 'Status check could not complete; no resend attempted. Review existing queue status before retrying.'; error_log('Verified fax status check failed: '.get_class($e)); }
}
$csrf = CsrfUtils::collectCsrfToken($session,$subject);
$rows = sqlStatement("SELECT id,date,status FROM oe_faxsms_queue WHERE account=? AND site_id=? AND direction='outbound' AND deleted=0 ORDER BY id DESC LIMIT 30",[$account,$site]);
?><!doctype html><html><head><meta charset="utf-8"><title>Check fax delivery</title><?php Header::setupHeader([]); ?></head><body class="container-fluid p-3">
<h3>Check fax delivery</h3><p>One job per request. No faxes are sent or resent. Legacy statuses without verified evidence remain in Outbox.</p>
<?php if ($message !== '') { ?><div class="alert alert-info"><?= text($message) ?></div><?php } ?>
<form method="post" class="form-inline mb-3"><input type="hidden" name="csrf" value="<?= attr($csrf) ?>"><label for="rowid">Queue row ID</label><input id="rowid" class="form-control mx-2" type="number" min="1" name="id" required><button class="btn btn-primary">Check delivery status</button></form>
<table class="table table-sm"><thead><tr><th>Queue ID</th><th>Submitted date</th><th>Verified status</th><th>Action</th></tr></thead><tbody>
<?php while ($r = sqlFetchArray($rows)) { $label = match($r['status']??'') {'etherfax_verified_delivered'=>'Delivered','etherfax_verified_failed'=>'Failed',default=>'Unconfirmed'}; ?><tr><td><?= (int)$r['id'] ?></td><td><?= text($r['date']) ?></td><td><?= text($label) ?></td><td><form method="post"><input type="hidden" name="csrf" value="<?= attr($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-outline-primary">Check</button></form></td></tr><?php } ?>
</tbody></table><p>Refresh the main fax dashboard after checking a job.</p></body></html>
