<?php
$sessionAllowWrite=true;
require_once __DIR__.'/../../../globals.php';
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\EtherFaxActions;
use OpenEMR\Core\Header;
header('Cache-Control: no-store, private');
$session=SessionWrapperFactory::getInstance()->getActiveSession();
if (!(int)$session->get('authUserID') || !AclMain::aclCheckCore('patients','appt')) { http_response_code(403); exit('Access denied'); }
$native=AppDispatch::getApiService('fax');
if (!$native instanceof EtherFaxActions) { http_response_code(403); exit('etherFAX required'); }
$cfg=$native->getCredentials(); $account=(string)($cfg['account']??''); unset($cfg);
$site=(string)$session->get('site_id');
if ($account===''||$site==='') { http_response_code(403); exit('Fax scope unavailable'); }
$subject='fax-inbound-exceptions-v2'; $message='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $token=$_POST['csrf']??'';
    if (!is_string($token)||!CsrfUtils::verifyCsrfToken($token,$session,$subject)) { http_response_code(403); exit('Invalid token'); }
    $id=filter_var($_POST['retry_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (($_POST['retry_all']??'')==='1') {
        sqlStatement("UPDATE oe_faxsms_inbound_failures_v2 SET retry_requested_at=NOW() WHERE account=? AND site_id=? AND resolved_at IS NULL",[$account,$site]);
    } elseif ($id) {
        sqlStatement("UPDATE oe_faxsms_inbound_failures_v2 SET retry_requested_at=NOW() WHERE id=? AND account=? AND site_id=? AND resolved_at IS NULL",[$id,$account,$site]);
    } else { http_response_code(400); exit('Invalid selection'); }
    $message='Retry requested. The inbound worker will prioritize the request on its next run. No fax was sent.';
}
$csrf=CsrfUtils::collectCsrfToken($session,$subject);
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$sql="SELECT id,first_failed,last_failed,attempts,stage,reason,related_queue_id,queue_id,resolved_at,retry_requested_at FROM oe_faxsms_inbound_failures_v2 WHERE account=? AND site_id=?";
$args=[$account,$site]; if ($id) { $sql.=' AND id=?'; $args[]=$id; }
$sql.=' ORDER BY resolved_at IS NOT NULL,last_failed DESC,id DESC LIMIT 500';
$rows=sqlStatement($sql,$args);
?><!doctype html><html><head><meta charset="utf-8"><title><?=text(xlt('Inbound fax processing exceptions'))?></title><?php Header::setupHeader([]); ?></head><body class="container-fluid p-3">
<h3><?=text(xlt('Inbound fax processing exceptions'))?></h3><p><?=text(xlt('Unresolved inbound failures are separate from outbound delivery results. Retry requests do not resend faxes or acknowledge documents. A running inbound worker is required.'))?></p>
<?php if ($message!=='') { ?><div class="alert alert-info"><?=text($message)?></div><?php } ?>
<p><a href="inbound_failures.php"><?=text(xlt('All inbound exceptions and recovery history'))?></a></p>
<form method="post" class="mb-3"><input type="hidden" name="csrf" value="<?=attr($csrf)?>"><button class="btn btn-primary" name="retry_all" value="1"><?=text(xlt('Retry all unresolved imports'))?></button></form>
<div class="table-responsive"><table class="table table-striped table-sm"><thead><tr><?php foreach (['Exception','Status','Reason','First failure','Last failure','Attempts','Related outbound','Recovered inbox','Action'] as $label) { ?><th><?=text(xlt($label))?></th><?php } ?></tr></thead><tbody>
<?php while ($r=sqlFetchArray($rows)) { ?><tr><td>#<?=(int)$r['id']?></td><td><?=text($r['resolved_at']?'Recovered':($r['retry_requested_at']?'Retry requested':'Unresolved'))?></td><td><?=text($r['reason'])?></td><td><?=text($r['first_failed'])?></td><td><?=text($r['last_failed'])?></td><td><?=(int)$r['attempts']?></td><td><?=empty($r['related_queue_id'])?'—':'#'.(int)$r['related_queue_id']?></td><td><?=empty($r['queue_id'])?'—':'#'.(int)$r['queue_id']?></td><td><?php if (!$r['resolved_at']) { ?><form method="post"><input type="hidden" name="csrf" value="<?=attr($csrf)?>"><button class="btn btn-sm btn-outline-primary" name="retry_id" value="<?=(int)$r['id']?>"><?=text(xlt('Retry'))?></button></form><?php } else { echo text($r['resolved_at']); } ?></td></tr><?php } ?>
</tbody></table></div></body></html>
