<?php
// CLI-only inbound recovery. No sending or patient assignment.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!function_exists('posix_geteuid') || posix_geteuid() === 0 || posix_getpwuid(posix_geteuid())['name'] !== 'www-data') { fwrite(STDERR, "Run as www-data.\n"); exit(1); }
ini_set('display_errors','0');
ob_start();
use OpenEMR\Modules\FaxSMS\EtherFax\EtherFaxClient;
use OpenEMR\Modules\FaxSMS\EtherFax\FaxResult;
use OpenEMR\Modules\FaxSMS\Service\CredentialsRepository;
use OpenEMR\Modules\FaxSMS\Enums\ServiceType;
use OpenEMR\Core\OEGlobalsBag;
$dir='/var/lib/openemr-fax-status';
try {
    umask(0077);
    if (!is_dir($dir) || is_link($dir) || fileowner($dir)!==posix_geteuid() || (fileperms($dir)&0077)) throw new RuntimeException('Unsafe worker state directory');
    $lock=fopen($dir.'/inbound.lock','c+'); if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { echo "Already running.\n"; exit(0); }
    // CLI-only bootstrap, no impersonation of a clinical user.
    fwrite(STDERR, "Loading OpenEMR CLI context.\n");
    $ignoreAuth=true;
    $_GET['site']='default'; $_REQUEST['site']='default';
    $workerHost = getenv('OPENEMR_FAX_HOST');

    if (!$workerHost || !preg_match('/^[A-Za-z0-9.-]+$/D', $workerHost)) {
        fwrite(STDERR, "Set OPENEMR_FAX_HOST to your OpenEMR hostname.\n");
        exit(1);
    }

    $_SERVER['HTTP_HOST'] = $workerHost;
    $_SERVER['HTTPS'] = 'on';
    require_once dirname(__DIR__,3).'/globals.php';
    require_once __DIR__.'/src/Enums/ServiceType.php';
    require_once __DIR__.'/src/Service/CredentialsRepository.php';
    require_once __DIR__.'/src/EtherFax/EtherFaxClient.php';
    require_once __DIR__.'/src/EtherFax/FaxResult.php';
    $bag=OEGlobalsBag::getInstance();
    $session=\OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
    if ($session->get('site_id') !== 'default') throw new RuntimeException('Wrong site');
    if ((int)$bag->get('oefax_enable_fax') !== ServiceType::ETHERFAX->value) throw new RuntimeException('etherFAX not enabled');
    $vendor=ServiceType::ETHERFAX->getVendorKey();
    $owner=0;
    if ((bool)$bag->get('oerestrict_users')) throw new RuntimeException('Shared-account mode required');
    $cfg=(new CredentialsRepository())->loadSetup($vendor,0);
    $account=$cfg['account']??''; $key=$cfg['appKey']??''; $user=$cfg['username']??''; $password=$cfg['password']??'';
    if (!is_string($account)||$account===''||strlen($account)>63||($key===''&&($user===''||$password===''))) throw new RuntimeException('Existing configuration incomplete');
    $client=new EtherFaxClient($account,$user,$password,$key);
    $client->setTimeout(6);
    unset($cfg,$key,$user,$password);
    require dirname(__DIR__,4).'/sites/default/sqlconf.php';
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $db=new mysqli($host,$login,$pass,$dbase,(int)($port?:3306));
    $db->set_charset('utf8mb4');
    $db->query('SET SESSION max_statement_time=5');
    $db->query('SET SESSION innodb_lock_wait_timeout=3');
    $db->autocommit(true);
    $site='default';
    $args=array_slice($argv,1);
    if ($args!==[] && $args!==['--dry-run'] && $args!==['--apply']) throw new RuntimeException('Use --dry-run or --apply');
    $dry=$args!==['--apply'];
    // Validate schema before contacting the provider. Missing failure table is a hard stop.
    $db->query("SELECT id FROM oe_faxsms_inbound_failures_v2 LIMIT 0");
    $index=$db->query("SHOW INDEX FROM oe_faxsms_queue WHERE Key_name='uniq_account_job_direction_v3' AND Non_unique=0")->fetch_all(MYSQLI_ASSOC);
    usort($index,static fn($a,$b)=>(int)$a['Seq_in_index']<=>(int)$b['Seq_in_index']);
    $newIndex=array_column($index,'Column_name')===['account','job_id','direction'];
    echo 'Direction-aware index: '.($newIndex?'active':'not active').PHP_EOL;
    $list=$client->getUnreadFaxList();
    if (!$client->isOK() || !is_array($list)) throw new RuntimeException('Unread list unavailable');
    echo 'Unread at provider: '.count($list).PHP_EOL;
    $jobs=[];
    foreach ($list as $entry) {
        $job=is_object($entry)?($entry->JobId??null):(is_array($entry)?($entry['JobId']??null):null);
        if (is_string($job)&&preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$job)) $jobs[$job]=$job;
    }
    $jobs=array_values($jobs); sort($jobs,SORT_STRING);
    $cursorFile=$dir.'/inbound.cursor';
    $cursor=is_file($cursorFile)?trim((string)file_get_contents($cursorFile)):'';
    if (!$dry) {
        $jobs=array_merge(array_values(array_filter($jobs,fn($j)=>strcmp($j,$cursor)>0)),array_values(array_filter($jobs,fn($j)=>strcmp($j,$cursor)<=0)));
        $req=$db->prepare("SELECT job_id FROM oe_faxsms_inbound_failures_v2 WHERE account=? AND site_id=? AND resolved_at IS NULL AND retry_requested_at IS NOT NULL ORDER BY retry_requested_at,id LIMIT 5");
        $req->bind_param('ss',$account,$site); $req->execute();
        $wanted=array_column($req->get_result()->fetch_all(MYSQLI_ASSOC),'job_id'); $req->close();
        $wanted=array_values(array_intersect($wanted,$jobs));
        $jobs=array_values(array_unique(array_merge($wanted,$jobs)));
    }
    $stored=0; $acked=0; $errors=0; $n=0; $started=microtime(true);
    foreach (array_slice($jobs,0,5) as $job) {
        if (microtime(true)-$started>35) break;
        ++$n; $stage='download'; $related=0; $lookup=null; $insert=null;
        try {
            if (!$dry) file_put_contents($cursorFile,$job,LOCK_EX);
            $fax=$client->getFax($job);
            if (!$client->isOK() || !$fax || ($fax->JobId??null)!==$job) throw new RuntimeException('Download or identity failure');
            $stage='validate';
            $image=$fax->FaxImage??null;
            if (!is_string($image)||$image===''||strlen($image)>140000000) throw new RuntimeException('Invalid image');
            $binary=base64_decode($image,true);
            if ($binary===false||strlen($binary)<8||!str_starts_with($binary,'%PDF-')) throw new RuntimeException('Invalid PDF');
            $digest=hash('sha256',$binary); $bytes=strlen($binary); unset($binary);
            $stamp=$fax->ReceivedOn??null;
            if (!is_string($stamp)||$stamp===''||($received=strtotime($stamp.' UTC'))===false) throw new RuntimeException('Invalid timestamp');
            $received=date('Y-m-d H:i:s',$received);
            $stage='lookup';
            $lookup=$db->prepare("SELECT id,direction,site_id,details_json FROM oe_faxsms_queue WHERE account=? AND job_id=? AND direction='inbound' LIMIT 2");
            $lookup->bind_param('ss',$account,$job); $lookup->execute(); $rows=$lookup->get_result()->fetch_all(MYSQLI_ASSOC);
            if (count($rows)>1) throw new RuntimeException('Duplicate inbound rows');
            // Detect a legacy index collision without exposing any phone number or document.
            $check=$db->prepare("SELECT id FROM oe_faxsms_queue WHERE account=? AND job_id=? AND site_id=? AND direction='outbound' LIMIT 1");
            $check->bind_param('sss',$account,$job,$site); $check->execute();
            $other=$check->get_result()->fetch_assoc(); $check->close();
            $related=(int)($other['id']??0);
            if (!$rows && $related && !$newIndex) {
                $stage='lookup';
                throw new RuntimeException('Legacy unique index collision with outbound fax');
            }
            if (!$rows && !$dry) {
                $stage='insert';
                $uid=0; // Shared system inbox; native insertFaxQueue also defaults to 0.
                $from=(string)($fax->CallingNumber??''); $to=(string)($fax->CalledNumber??'');
                $mime='application/pdf';
                if (!is_object($fax->DocumentParams??null)) $fax->DocumentParams=new stdClass();
                $fax->DocumentParams->Type=$mime;
                $fax->DocumentParams->Length=$bytes;
                $json=json_encode($fax,JSON_THROW_ON_ERROR);
                $insert=$db->prepare("INSERT INTO oe_faxsms_queue (uid,account,job_id,date,receive_date,calling_number,called_number,mime,details_json,direction,site_id) VALUES (?,?,?,CURRENT_TIMESTAMP(),?,?,?,?,?,'inbound',?)");
                $insert->bind_param('issssssss',$uid,$account,$job,$received,$from,$to,$mime,$json,$site);
                try { $insert->execute(); } catch (mysqli_sql_exception $e) { if ($e->getCode()!==1062) throw $e; }
                $insert->close(); $insert=null; unset($json);
                $stage='readback'; $lookup->execute(); $rows=$lookup->get_result()->fetch_all(MYSQLI_ASSOC);
            }
            $lookup->close(); $lookup=null;
            if (!$rows && $dry) { echo "Document $n: valid PDF ($bytes bytes); new inbound record".($related?"; corresponding outbound queue #$related":"")."; dry run only.\n"; continue; }
            if (!$rows && $related) throw new RuntimeException('Legacy unique index collision with outbound fax');
            $stage='verify';
            if (count($rows)!==1 || $rows[0]['direction']!=='inbound'||$rows[0]['site_id']!==$site) throw new RuntimeException('Row scope conflict');
            $saved=json_decode($rows[0]['details_json'],false,512,JSON_THROW_ON_ERROR);
            $savedImage=$saved->FaxImage??null;
            $savedBinary=is_string($savedImage)?base64_decode($savedImage,true):false;
            if (($saved->JobId??null)!==$job||$savedBinary===false||!hash_equals($digest,hash('sha256',$savedBinary))) throw new RuntimeException('Readback mismatch');
            ++$stored; $id=(int)$rows[0]['id'];
            unset($saved,$savedImage,$savedBinary,$rows,$fax,$image);
            if ($dry) { echo "Document $n: queue $id verified; dry run only.\n"; continue; }
            $stage='acknowledge';
            if (!$client->setFaxReceived($job)) throw new RuntimeException('Acknowledgement failed');
            ++$acked;
            $stage='resolve';
            $done=$db->prepare("UPDATE oe_faxsms_inbound_failures_v2 SET resolved_at=NOW(), queue_id=?, retry_requested_at=NULL WHERE account=? AND site_id=? AND job_id=? AND resolved_at IS NULL");
            $done->bind_param('isss',$id,$account,$site,$job); $done->execute(); $done->close();
            echo "Document $n: queue $id stored, verified and acknowledged.\n";
        } catch (Throwable $e) {
            ++$errors;
            $allowed=['Download or identity failure','Invalid image','Invalid PDF','Invalid timestamp','Duplicate inbound rows','Row scope conflict','Readback mismatch','Legacy unique index collision with outbound fax','Acknowledgement failed'];
            $reason=in_array($e->getMessage(),$allowed,true)?$e->getMessage():('Processing error at '.$stage.' ('.get_class($e).', '.(int)$e->getCode().')');
            if ($stage==='resolve') $reason='Fax acknowledged; failure history resolution failed';
            echo "Document $n: $stage failed; ".$reason.PHP_EOL;
            if (!$dry && $stage!=='resolve') {
                try {
                    $fail=$db->prepare("INSERT INTO oe_faxsms_inbound_failures_v2 (account,site_id,job_id,first_failed,last_failed,attempts,stage,reason,related_queue_id) VALUES (?,?,?,NOW(),NOW(),1,?,?,NULLIF(?,0)) ON DUPLICATE KEY UPDATE last_failed=NOW(),attempts=attempts+1,stage=VALUES(stage),reason=VALUES(reason),related_queue_id=VALUES(related_queue_id),resolved_at=NULL,retry_requested_at=NULL");
                    $fail->bind_param('sssssi',$account,$site,$job,$stage,$reason,$related); $fail->execute(); $fail->close();
                } catch (Throwable $logError) { echo 'Failure tracking unavailable; provider acknowledgement withheld unless already completed.'.PHP_EOL; }
            }
        } finally {
            if ($lookup instanceof mysqli_stmt) $lookup->close();
            if ($insert instanceof mysqli_stmt) $insert->close();
            unset($rows,$fax,$image,$binary,$json,$saved,$savedImage,$savedBinary);
        }
    }
    echo "Processed=$n verified=$stored acknowledged=$acked errors=$errors dry_run=".($dry?'yes':'no').PHP_EOL;
    $db->close(); exit($errors?1:0);
} catch (Throwable $e) { fwrite(STDERR,'Inbound worker stopped: '.get_class($e).' at line '.$e->getLine().PHP_EOL); exit(1); }
