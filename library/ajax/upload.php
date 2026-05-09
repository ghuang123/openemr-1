<?php

/**
 * Drag and Drop file uploader.
 *
 * Co-Pilot fork overlay — overrides the OpenEMR base-image upload.php so the
 * CSRF gate runs against the post-globals.php active session, matching the
 * modified CsrfUtils API shipped with this branch.
 *
 * The base-image upload.php destroys the portal session cookie and switches
 * the session wrapper BEFORE globals.php runs; that rotates the session's
 * csrf_private_key and breaks every CSRF-protected upload (the form's token
 * was minted under the pre-rotation key). It also calls verifyCsrfToken with
 * the legacy positional signature (token, subject, session) which doesn't
 * match the new signature (token, sessionOrSubject, subject). Both bugs
 * combined produce 403 "Authentication Error" on every upload attempt.
 *
 * This overlay:
 *   1. Reads session state to set $isPortal / $ignoreAuth* flags WITHOUT
 *      mutating session state.
 *   2. Loads globals.php so the user's session is properly bootstrapped.
 *   3. Verifies the CSRF token against the now-bootstrapped active session
 *      via the new API.
 *   4. Performs portal session cleanup AFTER the gate, where it can no
 *      longer invalidate the form's token.
 *   5. Continues with the unchanged DICOM and file-upload logic.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2017 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2020-2023 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseObservabilityFactory;
use OpenEMR\ClinicalCoPilot\W2\Cache\ExtractionCache;
use OpenEMR\ClinicalCoPilot\W2\Http\AttachAndExtractService;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentIdentityMismatchException;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentLocator;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceListService;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\PatientFactVectorIndexer;
use OpenEMR\ClinicalCoPilot\W2\Schema\JsonSchemaValidator;
use OpenEMR\ClinicalCoPilot\W2\Schema\SchemaLoader;
use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\MessageService;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;

// Dropzone posts to upload.php with patient_id, parent_id, and csrf_token_form
// in the URL — but no `site`. globals.php's site router exits with
// "Site ID is missing from session data!" when $_GET['site'] is unset,
// so default to 'default' here. Mirrors clinical_copilot_ajax.php.
if (empty($_GET['site'])) {
    $_GET['site'] = 'default';
}

require_once(__DIR__ . "/../../vendor/autoload.php");

// Read session state (no mutation) to set the auth-mode flags globals.php
// reads. We MUST NOT destroy or switch sessions here — that rotates the
// csrf_private_key and invalidates the form's CSRF token.
//
// Defensive method resolution: the OpenEMR base image's
// SessionWrapperFactory exposes getWrapper(); the fork's modified version
// adds getActiveSession(). Use whichever is present. Mirrors the pattern
// in clinical_copilot_ajax.php.
$sessionFactory = SessionWrapperFactory::getInstance();
$session = method_exists($sessionFactory, 'getActiveSession')
    ? $sessionFactory->getActiveSession()
    : $sessionFactory->getWrapper();

$isPortal = false;
if (!empty($session->get('pid')) && !empty($session->get('patient_portal_onsite_two'))) {
    $pid = $session->get('pid');
    $ignoreAuth_onsite_portal = true;
    $isPortal = true;
} else {
    $ignoreAuth = false;
}

require_once(__DIR__ . "/../../interface/globals.php");
require_once(__DIR__ . "/../documents.php");

// CSRF gate. With no explicit session arg, verifyCsrfToken auto-resolves to
// the active session — which globals.php has now properly bootstrapped, so
// the csrf_private_key matches the one used to mint the form's token.
// $_REQUEST is used (rather than INPUT_POST) because Dropzone places the
// token in the form action's query string, not the multipart body.
if (!CsrfUtils::verifyCsrfToken($_REQUEST['csrf_token_form'] ?? null)) {
    CsrfUtils::csrfNotVerified();
}

// Post-gate session cleanup. Safe to do now: the form's token has already
// been verified against the pre-cleanup session. Use whichever portal-cleanup
// API the deployed image provides.
if (!$isPortal) {
    if (method_exists($sessionFactory, 'destroyPortalSession')) {
        $sessionFactory->destroyPortalSession();
    } else {
        SessionUtil::portalSessionCookieDestroy();
    }
}

// check if this is for dicom image maintenance.
$action = $_POST['action'] ?? null;
$doc_id = (int)($_POST['doc_id'] ?? null);
$json_data = $_POST['json_data'] ?? null;

if ($action == 'save') {
    $pass_it = dicom_history_action($action, $doc_id, $json_data);
    if ($pass_it === 'false') {
        // query success. send back a translated message for user.
        echo xlj("Server says thanks. Images state saved.");
    } else {
        echo xlj("Error! Images state save failed.");
    }

    exit();
}
if ($action == 'fetch') {
    $json_data = dicom_history_action($action, $doc_id);
    echo $json_data;

    exit();
}
// nope! so continue on with Sherwins uploader.
$patient_id = filter_input(INPUT_GET, 'patient_id');
$category_id = filter_input(INPUT_GET, 'parent_id');

if ($isPortal ?? false) {
    $owner = OEGlobalsBag::getInstance()->get('userauthorized');
    $files = getMultiple();
    if (count($files["file"] ?? []) > 0) {
        $messageService = new MessageService();
        $data = [];
        $note['groupname'] = 'Default';
        // will send to all auth'ed portal users
        $note['to'] = 'portal-user';
        $note['from'] = 'portal-user';
        $note['message_status'] = 'New';
        $note['title'] = 'New Document';
        $category = sqlQuery("SELECT id FROM categories WHERE name LIKE ?", [$category_id])['id'] ?: 3;
        foreach ($files["file"] as $file) {
            $name = $file['name'];
            $type = $file['type'];
            $tmp_name = $file['tmp_name'];
            $size = $file['size'];
            $data = addNewDocument(
                $name,
                $type,
                $tmp_name,
                '',
                $size,
                $owner,
                $pid,
                $category,
                '',
                '',
                true
            );
            $rtn[] = $data;
        }
        // give user a break and send just one message for multi documents
        $names = '';
        foreach ($rtn as $data) {
            $names .= '"' . $data['name'] . '", ';
        }
        if (!empty($names)) {
            $note['body'] = xl('A Portal Patient has uploaded new documents titled') .
                ' ' . $names .
                xl('to the Documents Onsite Portal Patient category.') . "\n" .
                xl("Please review and take any necessary actions");
            $messageService->insert($pid, $note);
        }
        echo text(json_encode($rtn));
    }
    exit;
}
if (!empty($_FILES)) {
    $name = $_FILES['file']['name'];
    $type = $_FILES['file']['type'];
    $tmp_name = $_FILES['file']['tmp_name'];
    $size = $_FILES['file']['size'];
    $owner = OEGlobalsBag::getInstance()->get('userauthorized');

    $result = addNewDocument($name, $type, $tmp_name, '', $size, $owner, $patient_id, $category_id);
    if (is_array($result) && is_numeric($result['doc_id'] ?? null)) {
        copilot_try_ingest_uploaded_source((int) $result['doc_id'], (int) $patient_id, (string) $name, (string) $type);
    }
    exit;
}

function copilot_try_ingest_uploaded_source(int $documentId, int $patientId, string $filename, string $mimeType): void
{
    if ($documentId <= 0 || $patientId <= 0 || !copilot_is_supported_source_upload($filename, $mimeType)) {
        return;
    }

    try {
        $logger = new Logger('clinical_copilot');
        $logger->pushHandler(new StreamHandler('php://stderr', Logger::WARNING));
        $observability = LangfuseObservabilityFactory::createFromEnvironment($logger);
        $extractor = new IntakeExtractor(
            new AnthropicClient(
                (string) (getenv('ANTHROPIC_API_KEY') ?: ''),
                $logger,
                (string) (getenv('COPILOT_MODEL') ?: ''),
                (string) getenv('COPILOT_LLM_BASE_URL'),
            ),
            new SchemaLoader(dirname(__DIR__, 2) . '/schemas'),
            new JsonSchemaValidator(),
            new ExtractionCache($logger),
            $logger,
        );
        $service = new AttachAndExtractService(
            new PatientDocumentLocator(),
            $extractor,
            $logger,
            null,
            PatientFactVectorIndexer::fromEnvironment($logger, $observability),
        );
        $service->run(
            $documentId,
            $patientId,
            SourceListService::guessDocType($filename),
            null,
            copilot_uploaded_pdf_patient_identity($patientId),
        );
    } catch (PatientDocumentIdentityMismatchException $e) {
        error_log('CoPilot PDF ingestion rejected after document upload: ' . $e->getMessage());
    } catch (\Throwable $e) {
        error_log('CoPilot PDF ingestion skipped after document upload: ' . $e->getMessage());
    }
}

function copilot_is_supported_source_upload(string $filename, string $mimeType): bool
{
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $mime = strtolower(trim($mimeType));
    if ($extension === 'pdf') {
        return in_array($mime, ['application/pdf', 'application/x-pdf', 'application/vnd.pdf', 'text/pdf', 'text/x-pdf'], true);
    }
    if ($extension === 'png') {
        return in_array($mime, ['image/png', 'image/x-png'], true);
    }
    if ($extension === 'jpg' || $extension === 'jpeg') {
        return in_array($mime, ['image/jpeg', 'image/pjpeg', 'image/jpg'], true);
    }
    return false;
}

/**
 * @return array{fname: string, lname: string, DOB: string}
 */
function copilot_uploaded_pdf_patient_identity(int $pid): array
{
    try {
        $rows = QueryUtils::fetchRecords(
            'SELECT fname, lname, DOB FROM patient_data WHERE pid = ? LIMIT 1',
            [$pid],
            noLog: true,
        );
    } catch (\Throwable) {
        return ['fname' => '', 'lname' => '', 'DOB' => ''];
    }
    $row = $rows[0] ?? null;
    if (!is_array($row)) {
        return ['fname' => '', 'lname' => '', 'DOB' => ''];
    }

    return [
        'fname' => is_scalar($row['fname'] ?? null) ? (string) $row['fname'] : '',
        'lname' => is_scalar($row['lname'] ?? null) ? (string) $row['lname'] : '',
        'DOB'   => is_scalar($row['DOB'] ?? null) ? (string) $row['DOB'] : '',
    ];
}

function dicom_history_action($action, $doc_id, $json_data = ''): bool|string
{
    if ($action == 'save') {
        $json_data = base64_encode((string) $json_data);
        return json_encode(sqlQuery("UPDATE documents SET document_data = ? WHERE id = ?", [$json_data, $doc_id]));
    }

    if ($action == 'fetch') {
        $qrtn = sqlQuery("Select document_data FROM documents WHERE id = ?", [$doc_id]);
        return base64_decode((string) $qrtn['document_data']);
    }

    return xlj("Unknown");
}

function getMultiple()
{
    $_FILE = [];
    foreach ($_FILES as $name => $file) {
        foreach ($file as $property => $keys) {
            foreach ($keys as $key => $value) {
                $_FILE[$name][$key][$property] = $value;
            }
        }
    }
    return $_FILE;
}
