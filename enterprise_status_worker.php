<?php
// CLI-only, outbound status checks. Never send, receive, acknowledge, or change Interop audit records.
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
    $lock=fopen($dir.'/worker.lock','c+'); if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { echo "Already running.\n"; exit(0); }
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
    if ((bool)$bag->get('oerestrict_users')) {
        if (!(bool)$bag->get('oeenable_users_permissions')) throw new RuntimeException('Restricted account requires explicit owner selection');
        $owners=[]; $res=sqlStatementNoLog("SELECT DISTINCT setting_user FROM user_settings WHERE setting_label='module_faxsms_primary_user' AND setting_value='1' LIMIT 2"); while ($row=sqlFetchArray($res)) $owners[]=$row;
        if (count($owners)!==1 || (int)$owners[0]['setting_user']<1) throw new RuntimeException('No unique primary owner');
        $owner=(int)$owners[0]['setting_user'];
    }
    echo "Reading existing credential owner $owner.\n";
    $cfg=(new CredentialsRepository())->loadSetup($vendor,$owner);
    $account=$cfg['account']??''; $key=$cfg['appKey']??''; $user=$cfg['username']??''; $password=$cfg['password']??'';
    if (!is_string($account)||$account===''||strlen($account)>63||($key===''&&($user===''||$password===''))) throw new RuntimeException('Existing configuration incomplete');
    $auth=$key!==''?'Bearer '.$key:'Basic '.base64_encode($account.'/'.$user.':'.$password);
    if (preg_match('/[\r\n]/',$auth)) throw new RuntimeException('Invalid credentials');
    unset($cfg,$key,$user,$password);
    echo 'Using existing etherFAX configuration; owner='.$owner.PHP_EOL;
    require dirname(__DIR__,4).'/sites/default/sqlconf.php';
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $db=new mysqli($host,$login,$pass,$dbase,(int)($port?:3306));
    $db->query('SET SESSION max_statement_time=5'); $db->query('SET SESSION innodb_lock_wait_timeout=3');
    $site='default'; $args=array_values(array_filter(array_slice($argv,1),static fn($v)=>$v!=='--dry-run'));
    $single=count($args)===1;
    if (count($args)>1 || ($single && !preg_match('/^[1-9][0-9]*$/D',$args[0]))) throw new RuntimeException('Invalid row ID');
    $dry=in_array('--dry-run',$argv,true);
    $cursorFile=$dir.'/cursor'; $cursor=is_file($cursorFile)?max(0,(int)file_get_contents($cursorFile)):0;
    $sql="SELECT id,job_id,status FROM oe_faxsms_queue WHERE account=? AND site_id=? AND direction='outbound' AND deleted=0";
    if ($single) { $stmt=$db->prepare($sql.' AND id=?'); $id=(int)$args[0]; $stmt->bind_param('ssi',$account,$site,$id); }
    else { $stmt=$db->prepare($sql." AND (status IS NULL OR status NOT IN ('etherfax_verified_delivered','etherfax_verified_failed')) ORDER BY (id<=?),id LIMIT 5"); $stmt->bind_param('ssi',$account,$site,$cursor); }
    $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    echo 'Eligible jobs: '.count($rows).PHP_EOL;
    foreach ($rows as $r) {
        $id=(int)$r['id']; $job=(string)$r['job_id'];
        if (!$single && !$dry) file_put_contents($cursorFile,(string)$id,LOCK_EX);
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$job)) { echo "Queue $id invalid job ID; unchanged.\n"; continue; }
        $ch=curl_init(EtherFaxClient::EFAX_API_URL.'/status?id='.rawurlencode($job));
        $body='';
        curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: '.$auth],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>1048576)return 0;$body.=$chunk;return strlen($chunk);}]);
        $ok=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
        $data=$ok&&$http>=200&&$http<300?EtherFaxClient::selectVerifiedStatus(json_decode($body),$job):null;
        $outcome=$data?EtherFaxClient::verifiedOutcome($data,$job):null;
        $code=$data&&is_numeric($data->FaxResult??null)?(string)(int)$data->FaxResult:'unknown';
        $pages=$data&&is_numeric($data->PagesDelivered??null)?(string)(int)$data->PagesDelivered:'unknown';
        echo "Queue $id HTTP=$http result=$code pages=$pages outcome=".($outcome??'unconfirmed');
        if ($outcome && !$dry) {
            $status='etherfax_verified_'.$outcome;
            $u=$db->prepare("UPDATE oe_faxsms_queue SET status=? WHERE id=? AND account=? AND site_id=? AND job_id=? AND direction='outbound' AND deleted=0 AND (status IS NULL OR status NOT IN ('etherfax_verified_delivered','etherfax_verified_failed') OR status=?)");
            $u->bind_param('sissss',$status,$id,$account,$site,$job,$status); $u->execute(); echo ' updated='.$u->affected_rows; $u->close();
        }
        echo PHP_EOL;
    }
    $db->close();
} catch (Throwable $e) { fwrite(STDERR,"Status worker stopped; check existing configuration, CLI bootstrap and DB connectivity. Error class: ".get_class($e).PHP_EOL); exit(1); }
