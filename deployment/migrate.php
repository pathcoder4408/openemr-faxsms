<?php
// Local maintenance only. Never output credentials or fax content.
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) exit(2);
$mode=$argv[1]??'';
if (!in_array($mode,['--check','--prepare','--migrate'],true)) exit(2);
try {
    require dirname(__DIR__,5).'/sites/default/sqlconf.php';
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $db=new mysqli($host,$login,$pass,$dbase,(int)($port?:3306));
    $db->set_charset('utf8mb4');
    $db->query('SET SESSION lock_wait_timeout=10');
    $db->query('SET SESSION max_statement_time=30');
    function indexMap(mysqli $db,string $table): array {
        $out=[];
        foreach ($db->query("SHOW INDEX FROM `$table` WHERE Non_unique=0")->fetch_all(MYSQLI_ASSOC) as $r) {
            if ($r['Sub_part']!==null) throw new RuntimeException('Unexpected prefix unique index');
            $out[$r['Key_name']][(int)$r['Seq_in_index']]=$r['Column_name'];
        }
        foreach ($out as &$v) { ksort($v); $v=array_values($v); } unset($v);
        return $out;
    }
    $idx=indexMap($db,'oe_faxsms_queue');
    $legacy=[]; foreach (['uniq_account_job_id','uniq_account_job_id_v2'] as $k) { if (isset($idx[$k])) { if ($idx[$k]!==['account','job_id']) throw new RuntimeException('Unexpected legacy index'); $legacy[]=$k; } }
    $old=count($legacy)>0;
    $new=isset($idx['uniq_account_job_direction_v3']) && $idx['uniq_account_job_direction_v3']===['account','job_id','direction'];
    if (($old&&$new)||($idx['PRIMARY']??null)!==['id']||count($idx)!==1+count($legacy)+(int)$new) throw new RuntimeException('Unexpected unique index layout');
    $engine=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='oe_faxsms_queue'")->fetch_assoc();
    if (strtoupper((string)($engine['ENGINE']??''))!=='INNODB') throw new RuntimeException('Queue must be InnoDB');
    $dupes=(int)$db->query("SELECT COUNT(*) AS n FROM (SELECT account,job_id,direction FROM oe_faxsms_queue GROUP BY account,job_id,direction HAVING COUNT(*)>1) d")->fetch_assoc()['n'];
    $bad=(int)$db->query("SELECT COUNT(*) AS n FROM oe_faxsms_queue WHERE direction IS NULL OR direction NOT IN ('inbound','outbound')")->fetch_assoc()['n'];
    echo 'Queue unique index: '.($new?'direction-aware':($old?'legacy':'missing')).PHP_EOL.'Duplicate groups: '.$dupes.PHP_EOL.'Unknown directions: '.$bad.PHP_EOL;
    if ($dupes||$bad) throw new RuntimeException('Queue preflight failed');
    $table='oe_faxsms_inbound_failures_v2';
    $exists=(int)$db->query("SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'")->fetch_assoc()['n']===1;
    if (!$exists && $mode==='--prepare') {
        $db->query("CREATE TABLE `$table` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            account VARCHAR(63) NOT NULL,
            site_id VARCHAR(63) NOT NULL,
            job_id VARCHAR(128) NOT NULL,
            first_failed DATETIME NOT NULL,
            last_failed DATETIME NOT NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 1,
            stage VARCHAR(32) NOT NULL,
            reason VARCHAR(255) NOT NULL,
            related_queue_id INT NULL,
            queue_id INT NULL,
            resolved_at DATETIME NULL,
            retry_requested_at DATETIME NULL,
            PRIMARY KEY(id), UNIQUE KEY uniq_inbound_exception(account,site_id,job_id),
            KEY idx_scope_open(account,site_id,resolved_at,last_failed),
            KEY idx_retry(account,site_id,resolved_at,retry_requested_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $exists=true;
        echo 'Failure history table created.'.PHP_EOL;
    }
    if ($exists) {
        $cols=array_column($db->query("SHOW COLUMNS FROM `$table`")->fetch_all(MYSQLI_ASSOC),'Field');
        $required=['id','account','site_id','job_id','first_failed','last_failed','attempts','stage','reason','related_queue_id','queue_id','resolved_at','retry_requested_at'];
        $fi=indexMap($db,$table);
        if (array_diff($required,$cols)||($fi['uniq_inbound_exception']??[])!==['account','site_id','job_id']||($fi['PRIMARY']??[])!==['id']) throw new RuntimeException('Unexpected failure table schema');
    }
    echo 'Failure table: '.($exists?'ready':'not created').PHP_EOL;
    if ($mode==='--migrate') {
        if (!$exists) throw new RuntimeException('Install failure table first');
        if (!$new) {
            $ddl="ALTER TABLE oe_faxsms_queue ADD UNIQUE INDEX uniq_account_job_direction_v3 (account,job_id,direction)";
            foreach ($legacy as $k) $ddl.=", DROP INDEX `$k`";
            $db->query($ddl);
        }
        $all=$db->query("SHOW INDEX FROM oe_faxsms_queue")->fetch_all(MYSQLI_ASSOC);
        $map=[]; foreach ($all as $r) $map[$r['Key_name']][(int)$r['Seq_in_index']]=$r['Column_name'];
        foreach (['idx_fax_job_id'=>['job_id'],'idx_fax_active_queue'=>['direction','deleted','site_id','account','id']] as $name=>$cols) {
            if (isset($map[$name])) { ksort($map[$name]); if (array_values($map[$name])!==$cols) throw new RuntimeException('Unexpected performance index layout'); }
            else $db->query("ALTER TABLE oe_faxsms_queue ADD INDEX `$name` (`".implode('`,`',$cols)."`)");
        }
        $idx=indexMap($db,'oe_faxsms_queue');
        if (($idx['uniq_account_job_direction_v3']??[])!==['account','job_id','direction']||isset($idx['uniq_account_job_id_v2'])||isset($idx['uniq_account_job_id'])) throw new RuntimeException('Post-migration index verification failed');
        echo 'SUCCESS: Direction-aware unique index verified.'.PHP_EOL;
    }
    $db->close();
} catch (Throwable $e) {
    // Controlled errors are safe. Do not dump SQL or connector exception messages.
    fwrite(STDERR,'DB maintenance stopped: '.get_class($e).' at line '.$e->getLine().' code='.(int)$e->getCode().PHP_EOL);
    if (get_class($e)==='RuntimeException') fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
}
