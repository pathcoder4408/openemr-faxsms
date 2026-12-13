<?php

/**
 * Fax SMS Module Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023-2025 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General public License 3
 */

namespace OpenEMR\Modules\FaxSMS\Controller;

use Document;
use Exception;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\FaxSMS\Contracts\FaxChannelInterface;
use OpenEMR\Modules\FaxSMS\Contracts\FaxDocumentDisposalInterface;
use OpenEMR\Modules\FaxSMS\EtherFax\EtherFaxClient;
use OpenEMR\Modules\FaxSMS\EtherFax\FaxResult;
use OpenEMR\Modules\FaxSMS\Service\FaxMailer;
use OpenEMR\Modules\FaxSMS\Service\FaxUploadStaging;
use OpenEMR\Services\ImageUtilities\HandleImageService;

class EtherFaxActions extends AppDispatch implements FaxChannelInterface, FaxDocumentDisposalInterface
{
    use FaxDocumentDisposalTrait;

    public static $timeZone;
    protected string $baseDir = '';
    protected $uriDir;
    protected $serverUrl;
    protected $credentials;
    public string $portalUrl;
    protected CryptoInterface $crypto;
    private readonly EtherFaxClient $client;
    private readonly FaxUploadStaging $uploadStaging;
    private mixed $appSecret;
    private mixed $sid;
    private mixed $appKey;

    public function __construct()
    {
        if (empty(OEGlobalsBag::getInstance()->get('oefax_enable_fax') ?? null)) {
            throw new \Exception(xlt("Access denied! Module not enabled"));
        }

        $this->crypto = ServiceContainer::getCrypto();
        $this->uploadStaging = FaxUploadStaging::create();
        $this->baseDir = OEGlobalsBag::getInstance()->getString('temporary_files_dir');
        $this->uriDir = OEGlobalsBag::getInstance()->get('OE_SITE_WEBROOT');
        $this->credentials = $this->getCredentials();
        $this->client = new EtherFaxClient();
        $this->client->setCredentials(
            $this->credentials['account'] ?? '',
            $this->credentials['username'] ?? '',
            $this->credentials['password'] ?? '',
            $this->credentials['appKey'] ?? ''
        );
        $this->portalUrl = "https://clients.connect.etherfax.net/Account/Login";
        parent::__construct();
    }

    /**
     * @return mixed
     */
    public function getCredentials(): mixed
    {
        $credentials = AppDispatch::getSetup();

        $this->sid = $credentials['username'] ?? '';
        $this->appKey = $credentials['appKey'] ?? '';
        $this->appSecret = $credentials['appSecret'] ?? '';
        $this->serverUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'];
        $this->uriDir = $this->serverUrl . $this->uriDir;

        return $credentials;
    }

    /**
     * Count of inbound faxes waiting to be read, for the main menu badge.
     *
     * Read live from the EtherFax inbox (unread), the same thing the other
     * fax vendors report, so the count is current without downloading the
     * faxes. If the account cannot be reached or the inbox request fails,
     * the count of received faxes still in the local queue is returned
     * instead (sent faxes are not counted).
     * A real unread count of 0 is returned as 0.
     */
    public function fetchReminderCount(): string
    {
        // FAX_BADGE_LOCAL_INBOX_V2
        // Match the default inbox date range.
        $sql = "SELECT COUNT(DISTINCT job_id) AS count
                FROM oe_faxsms_queue
                WHERE deleted = 0
                  AND direction = 'inbound'
                  AND receive_date >= CURDATE() - INTERVAL 1 DAY
                  AND receive_date < CURDATE() + INTERVAL 1 DAY
                  AND account = ? AND site_id = ?";

        $row = sqlQuery($sql,[(string)($this->credentials['account']??''),(string)SessionWrapperFactory::getInstance()->getActiveSession()->get('site_id')]);

        return (string)($row['count'] ?? 0);
    }

    /**
     * @return int
     */
    public function pollAndInsertAllPendingFax(): int
    {
        // Inbound Recovery v2: the scheduled CLI worker is the exclusive poller.
        // Dashboard requests must never retrieve or acknowledge provider documents.
        return 0;
    }

    /**
     * @return string
     */
    public function faxProcessUploads(): string
    {
        $upload = $_FILES['fax'] ?? null;
        return is_array($upload)
            ? $this->uploadStaging->processUpload($this->baseDir, $upload)
            : '';
    }

    /**
     * TODO: decrypt document
     *
     * @return string
     * @throws \PHPMailer\PHPMailer\Exception
     */
    public function sendFax(): string
    {
        if (!$this->authenticate()) {
            return $this->authErrorDefault;
        }
        $isContent = $this->getRequest('isContent');
        $file = $this->getRequest('file');
        $docId = $this->getRequest('docid');
        $phone = $this->formatPhone($this->getRequest('phone'));
        $isDocuments = (bool)$this->getRequest('isDocuments');
        $email = $this->getRequest('email');
        $hasEmail = $this->validEmail($email);
        $smtpEnabled = !empty(OEGlobalsBag::getInstance()->getString('SMTP_PASS') ?? null) && !empty(OEGlobalsBag::getInstance()->getString('SMTP_USER') ?? null);

        $user = $this::getLoggedInUser();
        $facility = substr((string)($user['facility'] ?? ''), 0, 20);
        $csid = $this->formatPhone($this->credentials['phone'] ?? '');
        $tag = $user['username'] ?? '';
        $fileName = '';

        // Validate file path if not content
        $allowedTempDir = realpath($this->baseDir . '/send/');
        if (empty($isContent)) {
            if (str_starts_with((string)$file, 'file://')) {
                $file = substr((string)$file, 7);
            }
            $realPath = realpath((string)$file);
            if ($realPath !== false) {
                $allowedRoot = $allowedTempDir !== false
                    ? rtrim($allowedTempDir, DIRECTORY_SEPARATOR)
                    : false;
                // Require an exact match or a true child path; a bare prefix
                // check would let a sibling like ".../send_evil" slip through.
                $withinAllowed = $allowedRoot !== false
                    && ($realPath === $allowedRoot
                        || str_starts_with($realPath, $allowedRoot . DIRECTORY_SEPARATOR));
                if (!$withinAllowed) {
                    error_log("Path traversal blocked: " . $realPath);
                    return xlt('Error: Invalid file location');
                }
                $file = str_replace("\\", "/", $realPath);
                $fileName = pathinfo((string)$file, PATHINFO_BASENAME);
            } else {
                return xlt('Error: No Fax content');
            }
        }

        // Decrypt the staged upload to a per-request plaintext tempnam
        // and continue with that as $file. Pattern guard scopes the
        // cleanup we'll do below to files this controller staged via
        // FaxUploadStaging, leaving caller-managed temp files alone.
        $stagedPath = null;
        $plainStagePath = null;
        if (
            empty($isContent)
            && !$isDocuments
            && is_string($file)
            && is_file($file)
            && $this->uploadStaging->isStagedUploadPath($file)
        ) {
            $plainStagePath = $this->uploadStaging->decryptStagedToTemp($file);
            if ($plainStagePath === null) {
                return xlt('Error: Failed to read fax content');
            }
            $stagedPath = $file;
            $file = $plainStagePath;
            $fileName = pathinfo($file, PATHINFO_BASENAME);
        }

        // If document mode, load from Document table instead
        if ($isDocuments) {
            $doc = new Document($docId);
            $file = $doc->get_data();
            $fileName = $doc->get_name() ?? 'document';
        }

        // Optional email copy. $file is raw bytes when either the
        // patient-document branch above set it from Document::get_data
        // ($isDocuments) or the caller indicated the payload is already
        // content ($isContent). The staged-upload branch left $file
        // pointing at a plaintext path, so the else branch in
        // mailUploadedDocument sends it directly.
        $emailPath = null;
        if ($hasEmail && $smtpEnabled) {
            $payloadIsContent = $isDocuments || !empty($isContent);
            $emailPath = FaxMailer::mailUploadedDocument(
                $email,
                '',
                $file,
                $user,
                $payloadIsContent,
            );
        }

        try {
            $submission = $this->submitNativeFax($phone, $file, $isDocuments || !empty($isContent), $fileName, $tag);
            if ($submission['state'] !== 'submitted') {
                return $submission['state'] === 'uncertain'
                    ? xlt('Error: Fax submission uncertain. Check provider status before resending.')
                    : xlt('Error: Fax submission rejected before sending');
            }
        } catch (\Throwable $e) {
            return xlt('Error: Fax submission uncertain. Check provider status before resending.');
        } finally {
            $this->uploadStaging->removeStagedArtifacts(
                $stagedPath,
                $plainStagePath,
                $emailPath
            );
        }
        return json_encode(FaxResult::getFaxResult(FaxResult::InProgress));
    }

    /** Shared native submission. Callers must authenticate and authorize their source document first. */
    public function submitNativeFax(string $phone, string $file, bool $isContent, string $fileName, string $tag): array
    {
        if (!$this->verifyAcl('patients', 'appt')) {
            return ['state' => 'failed', 'job' => null];
        }
        $phone = $this->formatPhone($phone);
        if ($phone === '' || $file === '' || (!$isContent && !is_file($file))) {
            return ['state' => 'failed', 'job' => null];
        }
        $user = $this::getLoggedInUser();
        $facility = substr((string)($user['facility'] ?? ''), 0, 20);
        $csid = $this->formatPhone((string)($this->credentials['phone'] ?? ''));
        $job = null;
        try {
            // Same provider call and default page behavior as the native drag/drop sender.
            $status = $this->client->etherFaxSend($phone, $file, null, $facility, $csid, $tag, $isContent, $fileName);
            $candidate = $status->JobId ?? null;
            if ((is_string($candidate) || is_int($candidate)) && trim((string)$candidate) !== '' && strlen((string)$candidate) <= 128) {
                $job = (string)$candidate;
            }
            if (!$this->client->isOK() || $job === null) {
                return ['state' => 'uncertain', 'job' => $job];
            }
            if ($this->insertSentFaxQueue($status, $phone, $csid, $tag, $fileName) < 1) {
                return ['state' => 'uncertain', 'job' => $job];
            }
            return ['state' => 'submitted', 'job' => $job];
        } catch (\Throwable $e) {
            // Never retry an ambiguous submission. Do not log provider payloads.
            return ['state' => 'uncertain', 'job' => $job];
        }
    }

    /**
     * @param $acl
     * @return int
     */
    public function authenticate($acl = ['patients', 'appt']): int
    {
        if (empty($this->credentials)) {
            $this->credentials = $this->getCredentials();
        }

        if (!$this->client->getFaxAccount()) {
            return 0;
        }

        self::$timeZone = $this->client->getFaxAccount()->TimeZone ?? null;

        return $this->verifyAcl($acl[0], $acl[1]);
    }

    /**
     * @param $n
     * @return bool
     */
    public function validatePhone($n): bool
    {
        return preg_match("/^\+[1-9]\d{10,14}$/", (string)$n);
    }

    /**
     * @return string
     * @throws \PHPMailer\PHPMailer\Exception
     */
    public function forwardFax(): string
    {
        $jobId = $this->getRequest('docid');
        $email = $this->getRequest('email');
        $faxNumber = $this->formatPhone($this->getRequest('phone'));
        $hasEmail = $this->validEmail($email);
        $smtpEnabled = !empty(OEGlobalsBag::getInstance()->getString('SMTP_HOST') ?? null);
        $user = $this::getLoggedInUser();
        $facility = substr((string)$user['facility'], 0, 20);
        $csid = $this->formatPhone($this->credentials['phone']);
        $tag = xlt("Forwarded");
        $statusMsg = xlt("Forwarding Requests") . "<br />";

        if (!$hasEmail && empty($faxNumber)) {
            return js_escape(xlt("Error: Nothing to forward. Try again."));
        }

        $fax = ctype_digit((string)$jobId) ? $this->fetchFaxFromQueue(null, (int)$jobId) : $this->fetchFaxFromQueue($jobId);
        if (empty($fax->FaxImage)) {
            return js_escape('Error: ' . xlt("Fax fetch failed."));
        }

        $content = $fax->FaxImage;
        $c_header = (string)$fax->DocumentParams->Type;
        $stagedPath = $this->uploadStaging->stageInternalPayload(
            $this->baseDir,
            base64_decode((string)$content),
            (string)$jobId,
            $c_header
        );
        if ($stagedPath === '') {
            return js_escape('Error: ' . xlt('Failed to stage fax payload for forwarding'));
        }

        $plainPath = null;
        try {
            $plainPath = $this->uploadStaging->decryptStagedToTemp($stagedPath);
            if ($plainPath === null) {
                return js_escape('Error: ' . xlt('Failed to prepare fax payload for forwarding'));
            }

            if ($hasEmail && $smtpEnabled && is_string($email)) {
                $statusMsg .= FaxMailer::send($email, (string)$this->getRequest('comments'), $plainPath, $user) . "<br />";
            }

            if ($faxNumber) {
                try {
                    $fax = $this->client->etherFaxSend($faxNumber, $plainPath, null, $facility, $csid, $tag, false);
                    if (!$fax->FaxResult) {
                        return js_escape('Error: ' . $fax->Message . ' ' . FaxResult::getFaxResult($fax->Result));
                    }
                    if ($fax->FaxResult == FaxResult::InProgress) {
                        while (true) {
                            $status = $this->client->getFaxStatus($fax->JobId);
                            if (!$status || $status->FaxResult != FaxResult::InProgress) {
                                break;
                            }
                            sleep(5);
                        }
                    }
                    $statusMsg .= xlt("Successfully forwarded fax to") . ' ' . text($faxNumber) . "<br />";
                } catch (\Throwable $e) {
                    error_log('EtherFaxActions: ' . $e->getMessage());
                    return js_escape('Error: ' . xlt('fax operation failed'));
                }
            }
        } finally {
            $this->uploadStaging->removeStagedArtifacts($stagedPath, $plainPath);
        }

        return js_escape($statusMsg);
    }

    /**
     * Rest Endpoint
     */
    public function getPending(): string
    {
        if (!$this->verifyAcl('patients', 'appt')) {
            return $this->authErrorDefault;
        }

        $this->pollAndInsertAllPendingFax();
        // Outbound reconciliation must not run during dashboard requests.
        $dateFrom = date("Y-m-d H:i:s", strtotime($this->getRequest('datefrom') . 'T00:00:00'));
        $dateTo = date("Y-m-d H:i:s", strtotime($this->getRequest('dateto') . 'T23:59:59'));
        $page = max(1, min(100000, (int)($_POST['fax_sent_page'] ?? 1)));
        $history = ($_POST['fax_sent_history'] ?? '') === '1';
        // FAX_OUTBOUND_AUTOREFRESH_V1: database-only status snapshot.
        if (($_POST['fax_outbound_only'] ?? '') === '1') {
            $html = $this->localOutboundRows($dateFrom, $dateTo, $history, $page);
            echo json_encode(['outbox' => $html['outbox'], 'sent' => $html['sent'],
                'failed' => $html['failed'], 'failedCount' => $this->failedQueueCount(), 'sentPage' => $html['sentPage'], 'sentMore' => $html['sentMore']]);
            exit();
        }
        $faxStore = $this->fetchFaxQueue($dateFrom, $dateTo, false, $history, false);

        $responseMsg = [0 => '', 1 => '', 2 => '', 3 => '', 4 => ''];

        foreach ($faxStore as $faxDetails) {
            $id = $faxDetails->JobId;
            $record_id = $faxDetails->RecordId;
            $faxDate = strtotime(($faxDetails->ReceivedOn ?? $faxDetails->QueueReceiveDate ?? '') . ' UTC');
            $formattedDate = date('M j, Y g:i:sa T', $faxDate);
            $docLen = round(($faxDetails->DocumentParams->Length ?? 0) / 1000, 2) . "KB";
            // FAX_OCR_V3: database direction is authoritative for inbox membership.
            $direction = $faxDetails->QueueDirection ?? '';
            if (!in_array($direction, ['inbound', 'outbound'], true)) { continue; }
            $transaction = $direction === 'outbound' ? 1 : 0;
            if ($transaction === 1) {
                $faxDate = strtotime(($faxDetails->SentOn ?? $faxDetails->QueueReceiveDate ?? '') . ' UTC');
                $formattedDate = date('M j, Y g:i:sa T', $faxDate);
            }
            $transactionType = $this->getTransactionTypeWord($transaction);
            if ($direction === 'outbound') {
                $state = $faxDetails->QueueStatus ?? '';
                $transaction = $state === 'etherfax_verified_delivered' ? 1 : ($state === 'etherfax_verified_failed' ? 4 : 3);
                $transactionType = $transaction === 1 ? xlt('Delivered') : ($transaction === 4 ? xlt('Failed (provider confirmed)') : xlt('Pending / awaiting confirmation'));
                // Interop audit synchronization is deliberately excluded from dashboard reads.
            }

            $recognizeResult = $faxDetails->AnalyzeFormResult->AnalyzeResult->DocumentResults ?? [];
            $form = $this->generateFaxForm($id, $recognizeResult);

            $pid_assumed = $this->getAssumedPatientId($recognizeResult);

            $actionLinks = $this->generateActionLinks($id, $record_id, $pid_assumed);
            $detailLink = $this->generateDetailLink($id, $recognizeResult);

            if ($transaction == 0) {
                $faxRow = "<tr>
                <td>" . text($formattedDate) . "</td>
                <td>" . text($faxDetails->CallingNumber) . "</td>
                <td>" . text($faxDetails->RemoteId) . "</td>
                <td>" . text($faxDetails->CalledNumber) . "</td>
                <td>" . text($faxDetails->PagesReceived ?? 0) . "</td>
                <td>" . text($docLen) . "</td>
                <td>" . text($transactionType) . "</td>
                <td class='text-left'>" . $detailLink . "</td>
                <td class='text-center'>" . text($pid_assumed) . "</td>
                <td class='text-left'>" . $actionLinks . "</td>
                <td class='text-center'><input type='checkbox' class='delete-fax-checkbox' data-fax-row-id='" . attr($record_id) . "' value='" . attr($id) . "'></td></tr>";
            } else {
                $faxRow = "<tr>
                <td>" . text($formattedDate) . "</td>
                <td>" . text($faxDetails->CallingNumber) . "</td>
                <td>" . text($faxDetails->RemoteId) . "</td>
                <td>" . text($faxDetails->CalledNumber) . "</td>
                <td>" . text(xlt("Check status")) . "</td>
                <td>" . text($faxDetails->DocumentParams->Name ?? '') . "</td>
                <td>" . text($transactionType) . "</td>
                <td class='text-left'>" . $actionLinks . "</td>
                <td class='text-center'><input type='checkbox' class='delete-fax-checkbox' data-fax-row-id='" . attr($record_id) . "' value='" . attr($id) . "'></td></tr>";
            }
            $responseMsg[$transaction] .= $faxRow . $form;
        }

        if (empty($responseMsg[0])) {
            $responseMsg[0] = xlt("Currently inbox is empty.");
        }

        $outbound = $this->localOutboundRows($dateFrom, $dateTo, $history, $page);
        $responseMsg[1] = $outbound['sent'];
        $responseMsg[3] = $outbound['outbox'];
        $responseMsg[4] = $outbound['failed'];
        $responseMsg[6] = ['sentPage'=>$outbound['sentPage'], 'sentMore'=>$outbound['sentMore']];
        $responseMsg[5] = $this->failedQueueCount();
        echo json_encode($responseMsg);
        exit();
    }

    // Local-only initial outbound view. Never authenticates against the provider or polls.
    public function localOutboundRows(?string $start = null, ?string $end = null, bool $history = false, int $page = 1): array
    {
        $page = max(1, min(100000, $page));
        $html = ['outbox' => '', 'sent' => '', 'failed' => '', 'sentPage' => $page, 'sentMore' => false];
        $sentCount = 0;
        if (!$this->verifyAcl('patients', 'appt')) return $html;
        $account = (string)($this->credentials['account'] ?? '');
        $site = (string)SessionWrapperFactory::getInstance()->getActiveSession()->get('site_id');
        if ($account === '' || $site === '') return $html;
        $rows = $this->outboundDashboardQuery($account, $site, $start, $end, $history, $page);
        while ($r = sqlFetchArray($rows)) {
            $status = $r['status'] ?? '';
            $tab = match ($status) {'etherfax_verified_delivered'=>'sent','etherfax_verified_failed'=>'failed',default=>'outbox'};
            if ($tab === 'sent' && ++$sentCount > 25) { $html['sentMore'] = true; continue; }
            $label = match ($tab) {'sent'=>xlt('Delivered'),'failed'=>xlt('Failed (provider confirmed)'),default=>xlt('Pending / awaiting confirmation')};
            $id = (string)$r['job_id']; $recordId = (int)$r['id'];
            $links = $this->generateActionLinks($id, $recordId, 'No');
            $html[$tab] .= "<tr><td>" . text($r['date']) . "</td><td>" . text($r['calling_number']) . "</td><td></td><td>" . text($r['called_number']) . "</td><td>" . xlt('Check status') . "</td><td>" . xlt('Queue') . " #" . $recordId . "</td><td>" . $label . "</td><td>" . $links . "</td><td class='text-center'><input type='checkbox' class='delete-fax-checkbox' data-fax-row-id='" . attr($recordId) . "' value='" . attr($id) . "'></td></tr>";
        }
        $html['failed'] .= $this->localInboundFailureRows();
        return $html;
    }

    // One consistent query for initial, manual and automatic dashboard refreshes.
    private function outboundDashboardQuery(string $account, string $site, ?string $start, ?string $end, bool $history, ?int $page = null)
    {
        $columns = 'id,job_id,date,receive_date,direction,status,calling_number,called_number';
        $scope = " FROM oe_faxsms_queue WHERE account=? AND site_id=? AND direction='outbound' AND deleted=0";
        $pending = "SELECT $columns" . $scope . " AND (status IS NULL OR status <> 'etherfax_verified_delivered')";
        $sent = "SELECT $columns" . $scope . " AND status='etherfax_verified_delivered'";
        $params = [$account,$site,$account,$site];
        // Preserve the previous non-dashboard fetchFaxQueue contract.
        if ($page === null) {
            if ($history && $start !== null && $end !== null) {
                $sent .= ' AND date>=? AND date<=?';
                $params[] = $start; $params[] = $end;
            } else {
                $sent .= ' ORDER BY id DESC LIMIT 100';
            }
            return sqlStatement("($pending) UNION ALL ($sent) ORDER BY id DESC", $params);
        }
        if (!$history || $start === null || $end === null) {
            $start = date('Y-m-d 00:00:00', strtotime('-6 days'));
            $end = date('Y-m-d 23:59:59');
        }
        $sent .= ' AND date>=? AND date<=?';
        $params[] = $start; $params[] = $end;
        $offset = (max(1, min(100000, $page)) - 1) * 25;
        $sent .= ' ORDER BY id DESC LIMIT 26 OFFSET ' . $offset;
        return sqlStatement("($pending) UNION ALL ($sent) ORDER BY id DESC", $params);
    }

    public function failedQueueCount(): int
    {
        if (!$this->verifyAcl('patients','appt')) return 0;
        $account=(string)($this->credentials['account']??'');
        $site=(string)SessionWrapperFactory::getInstance()->getActiveSession()->get('site_id');
        if ($account===''||$site==='') return 0;
        $out=sqlQuery("SELECT COUNT(*) AS n FROM oe_faxsms_queue WHERE account=? AND site_id=? AND direction='outbound' AND deleted=0 AND status='etherfax_verified_failed'",[$account,$site]);
        try {
            $in=sqlQuery("SELECT COUNT(*) AS n FROM oe_faxsms_inbound_failures_v2 WHERE account=? AND site_id=? AND resolved_at IS NULL",[$account,$site]);
        } catch (\Throwable $e) { $in=[]; }
        return (int)($out['n']??0)+(int)($in['n']??0);
    }

    private function localInboundFailureRows(): string
    {
        if (!$this->verifyAcl('patients','appt')) return '';
        $account=(string)($this->credentials['account']??'');
        $site=(string)SessionWrapperFactory::getInstance()->getActiveSession()->get('site_id');
        if ($account===''||$site==='') return '';
        $html='';
        try {
            $rows=sqlStatement("SELECT id,last_failed,first_failed,attempts,reason,related_queue_id,retry_requested_at FROM oe_faxsms_inbound_failures_v2 WHERE account=? AND site_id=? AND resolved_at IS NULL ORDER BY last_failed DESC,id DESC LIMIT 500",[$account,$site]);
            while ($r=sqlFetchArray($rows)) {
                $id=(int)$r['id'];
                $label=xlt('Inbound import failed').': '.text($r['reason']);
                if (!empty($r['retry_requested_at'])) $label.=' — '.xlt('Retry requested');
                $related=(int)($r['related_queue_id']??0);
                $html.="<tr><td>".text($r['last_failed'])."</td><td></td><td></td><td></td><td>".text((int)$r['attempts'])." ".xlt('attempts')."</td><td>".xlt('Inbound exception')." #".$id.($related?' ('.xlt('Queue').' #'.$related.')':'')."</td><td>".$label."</td><td><a href='inbound_failures.php?id=".$id."' target='_blank' rel='noopener'>".xlt('Retry / history')."</a></td><td></td></tr>";
            }
            if ($html!=='') $html="<tr><td colspan='9'><a href='inbound_failures.php' target='_blank' rel='noopener'>".xlt('Inbound failures: details and bulk retry')."</a></td></tr>".$html;
        } catch (\Throwable $e) { error_log('Fax inbound failure list unavailable: '.get_class($e)); }
        return $html;
    }

    private function getTransactionTypeWord($transactionType): string
    {
        $transactionTypes = [
            '0' => xlt('Received'),
            '1' => xlt('Sent'),
            '2' => xlt('Forwarded'),
            '3' => xlt('Failed')
            // Add more as needed
        ];

        return $transactionTypes[$transactionType] ?? xlt('Unknown');
    }

    private function getAssumedPatientId($recognized)
    {
        foreach ($recognized as $r) {
            $parse = $this->parseValidators($r->Fields) ?? [];
            return sqlQuery(
                "SELECT pid FROM patient_data WHERE fname = ? AND lname = ? AND DOB = ?",
                [$parse['fname'] ?? '', $parse['lname'] ?? '', date("Y-m-d", strtotime($parse['DOB'] ?? ''))]
            )['pid'] ?? 'No';
        }
        return 'No';
    }

    private function generateFaxForm($id, $recognized): string
    {
        if (empty($recognized)) {
            return '';
        }

        $form = "<tr id='" . attr($id) . "' class='d-none collapse-all'><td colspan='12'><div class='container table-responsive'><table class='table table-sm table-bordered table-dark'>";
        $form .= "<thead><tr><th>" . xlt("Parameter") . "</th><th>" . xlt("Value") . "</th><th>" . xlt("Confidence") . "</th></tr></thead><tbody>";

        foreach ($recognized as $r) {
            foreach ($r->Fields as $field) {
                if ($field->Text == 'unselected' || empty($field->Text)) {
                    continue;
                }

                $form .= "<tr><td>" . text(str_replace(" - ", "-", $field->Name)) . "</td><td>" . text($field->Text) . "</td><td>" . text($field->Confidence * 100) . "</td></tr>";
            }
        }

        $form .= "</tbody></table></div></td></tr>";
        return $form;
    }

    private function generateActionLinks($id, $record_id, $pid_assumed): string
    {
        return "<a role='button' href='#' onclick=\"createPatient(event, " . attr_js((string)$record_id) . ", " . attr_js($record_id) . ", " . attr_js(json_encode([])) . ")\">
                <i class='fa fa-chart-simple mr-2' title='" . xla("Chart fax or Create patient and chart fax to documents.") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"notifyUser(event, " . attr_js($id) . ", " . attr_js($record_id) . ", " . attr_js($pid_assumed) . ")\">
                <i class='fa fa-paper-plane mr-2' title='" . xla("Notify a user and attach this fax to message.") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"getDocument(event, null, " . attr_js((string)$record_id) . ", 'true')\">
                <i class='fa fa-file-download mr-2' title='" . xla("Download and delete fax") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"getDocument(event, null, " . attr_js((string)$record_id) . ", 'false')\">
                <i class='fa fa-file-pdf mr-2' title='" . xla("View fax document") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"getDocument(event, null, " . attr_js((string)$record_id) . ", 'false', 'true')\">
                <i class='text-danger fa fa-trash mr-2' title='" . xla("Delete this fax document") . "'></i>
            </a>
            <a role='button' href='#' onclick=\"forwardFax(event, " . attr_js((string)$record_id) . ")\">
                <i class='fa fa-forward mr-2' title='" . xla("Forward fax to new fax recipient or email attachment.") . "'></i>
            </a>";
    }

    private function generateDetailLink($id, $recognized): string
    {
        $showFlag = count($recognized);
        return $showFlag ? "<a role='button' href='#' class='btn btn-link fa fa-eye' onclick='toggleDetail(\"#" . text($id) . "\")'></a>" . text($showFlag) . ' ' . xlt("Items") : '';
    }

    /**
     * @return string
     * @throws Exception
     */
    public function viewFax(): string
    {
        if (!$this->verifyAcl('patients', 'appt')) {
            return $this->authErrorDefault;
        }

        $docId = $this->getRequest('docid');
        $isDownload = $this->getRequest('download') == 'true';
        $isDelete = $this->getRequest('delete');

        try {
            $apiResponse = is_numeric($docId) ? $this->fetchFaxFromQueue(null, $docId) : $this->fetchFaxFromQueue($docId);
        } catch (\Throwable $e) {
            error_log('EtherFaxActions: ' . $e->getMessage());
            return 'Error: ' . xlt('Could not retrieve fax');
        }

        if (empty($apiResponse->RecordId)) {
            return json_encode(['error' => xlt('Fax not found or ambiguous; refresh and select the row again.')]);
        }
        if ($isDelete) {
            return $this->setFaxDeleted((int)$apiResponse->RecordId) ? json_encode('success') : json_encode(['error' => xlt('Fax deletion could not be verified.')]);
        }
        if (empty($apiResponse->FaxImage)) {
            return json_encode(['error' => xlt('Fax document is unavailable locally.')]);
        }

        $faxImage = $apiResponse->FaxImage;
        $c_header = $apiResponse->DocumentParams->Type;

        if ($c_header == 'image/tiff' || $c_header == 'image/tif') {
            // imagick if installed
            $formattedImage = $this->formatFax($faxImage);
            $c_header = $formattedImage ? 'application/pdf' : 'image/tiff';
            $faxImage = $formattedImage ?: $faxImage;
        }

        $dataUrl = $c_header == 'application/pdf' ? 'data:application/pdf;base64,' . $faxImage : ($c_header == 'image/tiff' ? 'data:image/tiff;base64,' . $faxImage : 'data:text/plain,' . $faxImage);

        if ($isDownload) {
            $faxStoreDir = $this->baseDir;
            if (!is_dir($faxStoreDir) && !mkdir($faxStoreDir, 0700, true)) {
                throw new Exception(sprintf('Directory "%s" was not created', $faxStoreDir));
            }
            chmod($faxStoreDir, 0700);

            $file_name = "{$faxStoreDir}/Fax_{$docId}" . ($c_header == 'application/pdf' ? '.pdf' : ($c_header == 'image/tiff' ? '.tiff' : '.txt'));
            // Write encrypted-at-rest; disposeDocument's download branch
            // decrypts via FaxUploadStaging::decryptFileBytes when streaming
            // the file to the browser.
            file_put_contents($file_name, $this->crypto->encryptForFilesystem(base64_decode((string)$faxImage)));
            $this->setSession('where', $file_name);
            if (!$this->setFaxDeleted((int)$apiResponse->RecordId)) {
                return json_encode(['error' => xlt('Fax download could not be finalized.')]);
            }

            return json_encode(['base64' => $faxImage, 'mime' => $c_header, 'path' => $file_name]);
        }

        return json_encode(['base64' => $faxImage, 'mime' => $c_header]);
    }

    /**
     * @param $encodedFax
     * @return string
     * @throws Exception
     */
    public function formatFax($encodedFax): string
    {
        $control = new HandleImageService();
        $formatted_document = $control->convertImageToPdf($encodedFax, '');

        return $formatted_document ? base64_encode($formatted_document) : false;
    }

    /**
     * @return string
     */
    public function getUser(): string
    {
        $id = $this->getRequest('uid');
        $result = sqlStatement("SELECT * FROM users WHERE id = ?", [$id]);
        $user = sqlFetchArray($result);

        return json_encode([$user['fname'], $user['lname'], $user['fax'], $user['facility'], $user['email']]);
    }

    /**
     * @return string
     */
    public function getNotificationLog(): string
    {
        $fromDate = $this->getRequest('datefrom');
        $toDate = $this->getRequest('dateto');

        try {
            $query = "SELECT * FROM notification_log WHERE dSentDateTime > ? AND dSentDateTime < ?";
            $result = sqlStatement($query, [$fromDate, $toDate]);
            $rows = sqlFetchArray($result);
            $responseMsgs = '';

            foreach ($rows as $row) {
                $adate = $row['pc_eventDate'] . '::' . $row['pc_startTime'];
                $pinfo = str_replace("|||", " ", $row['patient_info']);
                $responseMsgs .= "<tr><td>" . text($row["pc_eid"]) . "</td><td>" . text($row["dSentDateTime"]) . "</td><td>" . text($adate) . "</td><td>" . text($pinfo) . "</td><td>" . text($row["message"]) . "</td></tr>";
            }
        } catch (\Throwable $e) {
            error_log('EtherFaxActions: ' . $e->getMessage());
            return 'Error: ' . xlt('fax operation failed') . PHP_EOL;
        }

        return $responseMsgs;
    }

    /**
     * @return string
     */
    public function getCallLogs(): string
    {
        return xlt('Not Implemented');
    }

    /**
     * @param $faxDetails
     * @return int
     */
    public function insertFaxQueue($faxDetails): int
    {
        $account = $this->credentials['account'];
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $uid = (int)($session->get('authUserID') ?? 0);
        $jobId = (string)($faxDetails->JobId ?? '');
        $to = (string)($faxDetails->CalledNumber ?? '');
        $from = (string)($faxDetails->CallingNumber ?? '');
        $received = date('Y-m-d H:i:s', strtotime(($faxDetails->ReceivedOn ?? '') . ' UTC'));
        $docType = (string)($faxDetails->DocumentParams->Type ?? '');
        $details_encoded = json_encode($faxDetails);
        if ($details_encoded === false) {
            $details_encoded = '{}';
        }

        $sql = <<<SQL
INSERT INTO `oe_faxsms_queue`
    (`id`, `uid`, `account`, `job_id`, `date`, `receive_date`, `calling_number`, `called_number`, `mime`, `details_json`, `direction`, `site_id`)
VALUES
    (NULL, ?, ?, ?, CURRENT_TIMESTAMP(), ?, ?, ?, ?, ?, 'inbound', ?)
SQL;

        return (int)sqlInsert($sql, [
            $uid,
            $account,
            $jobId,
            $received,
            $from,
            $to,
            $docType,
            $details_encoded,
            (string)$session->get('site_id')
        ]);
    }

    /**
     * Insert a sent fax into the queue for status tracking.
     * TransactionType 0 = Received, 1 = Sent
     *
     * @param object $faxStatus  The FaxStatus object returned from sendFax
     * @param string $dialNumber The destination fax number
     * @param string $callerId   The sender's caller ID
     * @param string $tag        Optional tag for the fax
     * @param string $fileName   Original filename
     * @return int The inserted record ID
     */
    public function insertSentFaxQueue($faxStatus, string $dialNumber, string $callerId, string $tag = '', string $fileName = ''): int
    {
        $account = $this->credentials['account'];
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $uid = $session->get('authUserID');
        $jobId = $faxStatus->JobId;

        // Build a details object similar to received faxes but for sent
        $details = new \stdClass();
        $details->JobId = $jobId;
        $details->TransactionType = 1; // 1 = Sent
        $details->CalledNumber = $dialNumber;
        $details->CallingNumber = $callerId;
        $details->Tag = $tag;
        $details->FaxResult = $faxStatus->FaxResult ?? FaxResult::InProgress;
        $details->FaxResultText = FaxResult::getFaxResult($details->FaxResult);
        $details->SubmittedOn = date('c'); // Local submission, not delivery evidence.
        $details->CompletedOn = $faxStatus->CompletedOn ?? '';
        $details->PagesDelivered = $faxStatus->PagesDelivered ?? 0;
        $details->RemoteId = $faxStatus->RemoteId ?? '';
        $details->FaxImage = $faxStatus->FaxImage ?? '';
        // DocumentParams for consistency
        $details->DocumentParams = new \stdClass();
        $details->DocumentParams->Name = $fileName;
        $details->DocumentParams->Type = 'application/pdf';
        $details->DocumentParams->Length = strlen($details->FaxImage);

        $details_encoded = json_encode($details);
        $sentDate = date('Y-m-d H:i:s');

        // direction defaults to 'inbound', so a sent fax must say so.
        $sql = "INSERT INTO `oe_faxsms_queue` (`id`, `uid`, `account`, `job_id`, `date`, `receive_date`, `calling_number`, `called_number`, `mime`, `details_json`, `direction`, `site_id`)
        VALUES (NULL, ?, ?, ?, current_timestamp(), ?, ?, ?, 'application/pdf', ?, 'outbound', ?)";

        $site = (string)$session->get('site_id');
        if ($site === '') throw new \RuntimeException('Fax site unavailable');
        return sqlInsert($sql, [$uid, $account, $jobId, $sentDate, $callerId, $dialNumber, $details_encoded,$site]);
    }

    /**
     * @param      $start
     * @param      $end
     * @param bool $pollForNew
     * @return array
     */
    public function fetchFaxQueue($start, $end, $pollForNew = false, $history = true, $includeOutbound = true): array
    {
        if ($pollForNew) {
            $this->pollAndInsertAllPendingFax();
        }

        $rows = [];

        $sql = <<< 'QUERY'
            SELECT
                `id`,
                CASE
                    WHEN JSON_VALID(`details_json`)
                        THEN JSON_REMOVE(`details_json`, '$.FaxImage')
                    ELSE `details_json`
                END AS `details_json`,
                `receive_date`, `direction`, `status`
            FROM `oe_faxsms_queue`
            WHERE `deleted` = '0'
              AND (`receive_date` > ? AND `receive_date` < ?)
              AND `direction` = 'inbound'
              AND `account` = ? AND `site_id` = ?
            QUERY;

        $account = (string)($this->credentials['account'] ?? '');
        $site = (string)SessionWrapperFactory::getInstance()->getActiveSession()->get('site_id');
        if ($account === '' || $site === '') return [];
        $result = sqlStatement($sql, [$start, $end, $account, $site]);
        while ($row = sqlFetchArray($result)) {
            $detail = json_decode((string)$row['details_json']);
            if (json_last_error() || !is_object($detail)) {
                continue;
            }

            $detail->RecordId = $row['id'];
            $detail->QueueDirection = $row['direction'];
            $detail->QueueStatus = $row['status'];
            $detail->QueueReceiveDate = $row['receive_date'];
            $rows[] = $detail;
        }

        if (!$includeOutbound) return $rows;
        // The dashboard defaults to recent deliveries; historical callers retain date filtering.
        $out = $this->outboundDashboardQuery($account, $site, $start, $end, (bool)$history);
        while ($row = sqlFetchArray($out)) {
            $rows[] = (object)['JobId'=>$row['job_id'],'RecordId'=>$row['id'],'QueueDirection'=>'outbound','QueueStatus'=>$row['status'],'QueueReceiveDate'=>$row['receive_date'] ?: $row['date'],'CallingNumber'=>$row['calling_number'],'CalledNumber'=>$row['called_number'],'RemoteId'=>'','DocumentParams'=>(object)['Name'=>'','Length'=>0]];
        }
        return $rows;
    }

    /**
     * @param $jobId
     * @param $id
     * @return mixed
     */
    public function fetchFaxFromQueue($jobId, $id = null): mixed
    {
        $account = (string)($this->credentials['account'] ?? '');
        $site = (string)SessionWrapperFactory::getInstance()->getActiveSession()->get('site_id');
        if ($account === '' || $site === '') return [];
        // Old job-only callers are permitted only when the job is unique across directions.
        // Include deleted rows in the ambiguity check: a stale link must not target the other side.
        if ($id !== null && ctype_digit((string)$id) && (int)$id > 0) {
            $rows = sqlStatement("SELECT id,job_id,direction,deleted,details_json FROM oe_faxsms_queue WHERE id=? AND account=? AND site_id=? LIMIT 2", [(int)$id,$account,$site]);
        } elseif (is_string($jobId) && preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$jobId)) {
            $rows = sqlStatement("SELECT id,job_id,direction,deleted,details_json FROM oe_faxsms_queue WHERE job_id=? AND account=? AND site_id=? LIMIT 2", [$jobId,$account,$site]);
        } else { return []; }
        $row=sqlFetchArray($rows);
        if (!$row || sqlFetchArray($rows) || (int)$row['deleted'] !== 0) return [];
        $detail=json_decode((string)$row['details_json']);
        if (!is_object($detail) || (string)($detail->JobId??'') !== (string)$row['job_id']) return [];
        $detail->RecordId=(int)$row['id'];
        $detail->QueueDirection=$row['direction'];
        return $detail;
    }

    /**
     * Received faxes still in the local queue (not deleted). Sent faxes
     * share the table and are left out.
     *
     * @return int
     */
    public function fetchQueueCount(): int
    {
        return (int)(sqlQuery("SELECT COUNT(id) as count FROM oe_faxsms_queue WHERE deleted=0 AND direction='inbound' AND account=? AND site_id=?",[(string)($this->credentials['account']??''),(string)SessionWrapperFactory::getInstance()->getActiveSession()->get('site_id')])['count'] ?? 0);
    }

    /**
     * @param $jobId
     * @return bool
     */
    public function setFaxDeleted($rowId): bool
    {
        $account=(string)($this->credentials['account']??'');
        $site=(string)SessionWrapperFactory::getInstance()->getActiveSession()->get('site_id');
        if ($account==='' || $site==='' || !ctype_digit((string)$rowId) || (int)$rowId<1) return false;
        sqlStatement("UPDATE oe_faxsms_queue SET deleted=1 WHERE id=? AND account=? AND site_id=? AND deleted=0",[(int)$rowId,$account,$site]);
        $row=sqlQuery("SELECT deleted FROM oe_faxsms_queue WHERE id=? AND account=? AND site_id=?",[(int)$rowId,$account,$site]);
        return $row && (int)$row['deleted']===1;
    }

    /**
     * @return string
     */
    public function chartDocument(): string
    {
        $pid = $this->getRequest('pid');
        $docId = $this->getRequest('docid') ?? $this->getRequest('docId');
        $fileName = $this->getRequest('file_name');
        $result = $this->chartFaxDocument($pid, $docId, $fileName);

        return $result;
    }

    /**
     * @param $pid
     * @param $docId
     * @param $fileName
     * @return string
     */
    public function chartFaxDocument($pid, $docId, $fileName = null): string
    {
        $catid = sqlQuery("SELECT id FROM `categories` WHERE `name` = 'FAX'")['id'] ?? sqlQuery("SELECT id FROM `categories` WHERE `name` = 'Medical Record'")['id'];
        $fax = ctype_digit((string)$docId) ? $this->fetchFaxFromQueue(null,(int)$docId) : $this->fetchFaxFromQueue($docId);
        if (empty($fax->FaxImage)) return xlt('Fax document not found or ambiguous; refresh and select the row again.');
        $mime = $fax->DocumentParams->Type;
        $ext = $mime == 'application/pdf' ? '.pdf' : ($mime == 'image/tiff' || $mime == 'image/tif' ? '.tiff' : '.txt');
        $fileName ??= xlt("fax") . '_' . text($docId) . $ext;
        $content = base64_decode((string)$fax->FaxImage);
        $document = new Document();

        $result = $document->createDocument($pid, $catid, $fileName, $mime, $content);

        return $result ? xlt("Error: Failed to save document. Category Fax") : xlt("Chart Success");
    }

    /**
     * @param $source
     * @return string[]
     */
    public function parseValidators($source): array
    {
        $rtn = ['fname' => '', 'lname' => '', 'DOB' => '', 'sex' => ''];
        $val = [
            'fname' => ["First Name", "first", "Patient.name", "Patient.given"],
            'lname' => ["Last Name", "last", "Patient.name", "Patient.family"],
            'DOB' => ["dob", "Date of Birth", "Birth", "Birthdate", "Patient.birthDate"],
            'sex' => ["gender", "sex", "male", "female", "Sexual Orientation", "Patient.gender"]
        ];

        foreach ($source as $src) {
            foreach ($val as $k => $v) {
                foreach ($v as $s) {
                    if (stripos((string)$src->Name, $s) !== false) {
                        if ($k == "sex") {
                            $src->Text = ucfirst((string)$src->Text);
                            $src->Text = stripos((string)$src->Name, 'Male') !== false ? 'Male' : (stripos((string)$src->Name, 'Female') !== false ? 'Female' : ($src->Text == 'M' ? 'Male' : ($src->Text == 'F' ? 'Female' : $src->Text)));
                        }
                        $rtn[$k] = $src->Text;
                    }
                }
            }
        }

        return $rtn;
    }

    /**
     * @return void
     */
    protected function index()
    {
        if (!$this->getSession('pid', '')) {
            $this->setSession('pid', $this->getRequest('patient_id'));
        }
    }

}
