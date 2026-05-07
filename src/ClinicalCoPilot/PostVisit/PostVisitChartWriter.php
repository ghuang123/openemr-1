<?php

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\PostVisit;

use OpenEMR\ClinicalCoPilot\Audit\ApprovedChartWrite;
use OpenEMR\ClinicalCoPilot\Audit\ChartWriteAuditServiceInterface;
use OpenEMR\ClinicalCoPilot\Audit\NullChartWriteAuditService;
use OpenEMR\Common\Database\QueryUtils;

class PostVisitChartWriter
{
    private const LIST_TYPE_BY_CATEGORY = [
        'medication' => 'medication',
        'problem' => 'medical_problem',
        'allergy' => 'allergy',
    ];

    private const ALLOWED_CATEGORIES = ['medication', 'problem', 'allergy', 'vital', 'note'];
    private const ALLOWED_OPERATIONS = ['add', 'modify', 'discontinue'];

    private ChartWriteAuditServiceInterface $auditService;

    public function __construct(?ChartWriteAuditServiceInterface $auditService = null)
    {
        // Default to Null implementation so existing callers/tests are unaffected.
        // Production callers pass a real ChartWriteAuditService for encrypted DB audits.
        $this->auditService = $auditService ?? new NullChartWriteAuditService();
    }

    /**
     * @param array<string, mixed> $proposal
     * @return array<string, mixed>
     */
    public function commitProposal(array $proposal, int $userId): array
    {
        $proposalId = is_string($proposal['proposal_id'] ?? null) ? $proposal['proposal_id'] : '';
        $baseResult = [
            'proposal_id' => $proposalId,
            'status' => 'failed',
            'error_code' => null,
            'error' => null,
        ];

        $validationError = $this->validateProposal($proposal);
        if ($validationError !== null) {
            $result = $baseResult;
            $result['error_code'] = 'validation_error';
            $result['error'] = $validationError;
            $this->audit($userId, $proposal, 0, $result['status'], $validationError);
            return $result;
        }

        try {
            $pid = (int) $proposal['patient_pid'];
            $category = (string) $proposal['category'];
            $operation = (string) $proposal['operation'];
            /** @var array<string, mixed> $fields */
            $fields = is_array($proposal['fields'] ?? null) ? $proposal['fields'] : [];
            $externalId = $this->externalIdFromProposalId((string) $proposal['proposal_id']);

            if ($category === 'vital') {
                if ($this->isDuplicateVitalExternalId($pid, $externalId)) {
                    $duplicate = [
                        'proposal_id' => $proposalId,
                        'status' => 'duplicate',
                        'error_code' => null,
                        'error' => null,
                    ];
                    $this->audit($userId, $proposal, 1, 'duplicate', null);
                    return $duplicate;
                }

                $encounterId = $this->findLatestEncounterId($pid);
                if ($encounterId === null) {
                    $result = $baseResult;
                    $result['error_code'] = 'no_encounter';
                    $result['error'] = 'No encounter found for patient.';
                    $this->audit($userId, $proposal, 0, 'failed', (string) $result['error']);
                    return $result;
                }

                $this->insertVitalForEncounter(
                    $pid,
                    $encounterId,
                    $this->extractVitalFields($fields),
                    $externalId,
                    $userId
                );

                $committed = [
                    'proposal_id' => $proposalId,
                    'status' => 'committed',
                    'error_code' => null,
                    'error' => null,
                    'external_id' => $externalId,
                    'committed_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                ];
                $this->audit($userId, $proposal, 1, 'committed', null);
                return $committed;
            }

            if ($category === 'note') {
                $this->insertPnoteRecord($pid, $fields, $userId);
                $committed = [
                    'proposal_id' => $proposalId,
                    'status' => 'committed',
                    'error_code' => null,
                    'error' => null,
                    'committed_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                ];
                $this->audit($userId, $proposal, 1, 'committed', null);
                return $committed;
            }

            $listType = self::LIST_TYPE_BY_CATEGORY[$category];
            if ($this->isDuplicateListExternalId($pid, $listType, $externalId)) {
                $duplicate = [
                    'proposal_id' => $proposalId,
                    'status' => 'duplicate',
                    'error_code' => null,
                    'error' => null,
                ];
                $this->audit($userId, $proposal, 1, 'duplicate', null);
                return $duplicate;
            }

            if ($operation === 'add') {
                $this->insertListRecord($pid, $listType, $fields, $externalId, $userId);
            } elseif ($operation === 'modify') {
                $this->updateListRecord(
                    $pid,
                    (int) $fields['existing_record_id'],
                    $listType,
                    $fields,
                    $userId
                );
            } else {
                $this->discontinueListRecord(
                    (int) $fields['existing_record_id'],
                    $listType,
                    isset($fields['enddate']) && is_string($fields['enddate']) && $fields['enddate'] !== ''
                        ? $fields['enddate']
                        : date('Y-m-d')
                );
            }

            $committed = [
                'proposal_id' => $proposalId,
                'status' => 'committed',
                'error_code' => null,
                'error' => null,
                'external_id' => $externalId,
                'committed_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            $this->audit($userId, $proposal, 1, 'committed', null);
            return $committed;
        } catch (\Throwable $e) {
            $result = $baseResult;
            $result['error_code'] = 'write_error';
            $result['error'] = $e->getMessage();
            $this->audit($userId, $proposal, 0, 'failed', $e->getMessage());
            return $result;
        }
    }

    /**
     * @param array<string, mixed> $proposalSet
     * @return array<string, mixed>
     */
    public function commitProposalSet(array $proposalSet, int $userId): array
    {
        /** @var list<array<string, mixed>> $proposals */
        $proposals = is_array($proposalSet['proposals'] ?? null) ? $proposalSet['proposals'] : [];
        $setPid = isset($proposalSet['patient_pid']) && is_numeric($proposalSet['patient_pid'])
            ? (int) $proposalSet['patient_pid']
            : null;

        $results = [];
        $committed = 0;
        $failed = 0;
        $duplicate = 0;

        $this->beginTransaction();
        foreach ($proposals as $proposal) {
            if ($setPid !== null && !isset($proposal['patient_pid'])) {
                $proposal['patient_pid'] = $setPid;
            }

            $result = $this->commitProposal($proposal, $userId);
            $results[] = $result;
            if (($result['status'] ?? '') === 'committed') {
                $committed++;
            } elseif (($result['status'] ?? '') === 'duplicate') {
                $duplicate++;
            } else {
                $failed++;
            }
        }
        $this->commitTransaction();

        return [
            'status' => 'ok',
            'results' => $results,
            'total' => count($results),
            'committed' => $committed,
            'failed' => $failed,
            'duplicate' => $duplicate,
        ];
    }

    /**
     * @param array<string, mixed> $proposal
     */
    protected function validateProposal(array $proposal): ?string
    {
        $proposalId = is_string($proposal['proposal_id'] ?? null) ? $proposal['proposal_id'] : '';
        if (!$this->isUuidV4($proposalId)) {
            return 'proposal_id must be a valid UUIDv4.';
        }

        $category = is_string($proposal['category'] ?? null) ? $proposal['category'] : '';
        if (!in_array($category, self::ALLOWED_CATEGORIES, true)) {
            return 'category is invalid.';
        }

        $operation = is_string($proposal['operation'] ?? null) ? $proposal['operation'] : '';
        if (!in_array($operation, self::ALLOWED_OPERATIONS, true)) {
            return 'operation is invalid.';
        }

        $pid = $proposal['patient_pid'] ?? null;
        if (!is_numeric($pid) || (int) $pid <= 0) {
            return 'patient_pid is required.';
        }

        /** @var array<string, mixed> $fields */
        $fields = is_array($proposal['fields'] ?? null) ? $proposal['fields'] : [];

        if (($operation === 'modify' || $operation === 'discontinue') && empty($fields['existing_record_id'])) {
            return 'existing_record_id is required for modify/discontinue.';
        }

        if ($category !== 'vital') {
            if (isset($fields['title'])) {
                $title = trim((string) $fields['title']);
                if ($title === '' || strlen($title) > 500) {
                    return 'title is required and must be <= 500 chars.';
                }
            } elseif ($operation === 'add') {
                return 'title is required for add.';
            }

            foreach (['begdate', 'enddate'] as $dateField) {
                if (isset($fields[$dateField]) && $fields[$dateField] !== null && $fields[$dateField] !== '') {
                    if (!is_string($fields[$dateField]) || !$this->isYmdDate($fields[$dateField])) {
                        return $dateField . ' must be in Y-m-d format.';
                    }
                }
            }

            if (
                $operation === 'add'
                && ($category === 'medication' || $category === 'problem')
                && (!isset($fields['begdate']) || !is_string($fields['begdate']) || !$this->isYmdDate($fields['begdate']))
            ) {
                return 'begdate is required for medication/problem add.';
            }

            if (isset($fields['icd10_code']) && $fields['icd10_code'] !== null && $fields['icd10_code'] !== '') {
                if (!preg_match('/^[A-Z]\d{2}(\.\d{1,3})?$/', (string) $fields['icd10_code'])) {
                    return 'icd10_code format is invalid.';
                }
            }

            return null;
        }

        $hasVital = false;
        foreach (['bps', 'bpd', 'weight', 'temperature', 'pulse'] as $vitalField) {
            if (isset($fields[$vitalField]) && $fields[$vitalField] !== null && $fields[$vitalField] !== '') {
                $hasVital = true;
                break;
            }
        }
        if (!$hasVital) {
            return 'vital requires at least one measurement.';
        }

        $measuredAt = $fields['measurement_at_utc'] ?? null;
        if (!is_string($measuredAt) || !$this->isIso8601($measuredAt)) {
            return 'measurement_at_utc must be ISO 8601.';
        }

        return null;
    }

    protected function isDuplicateListExternalId(int $pid, string $type, string $externalId): bool
    {
        $row = QueryUtils::querySingleRow(
            "SELECT id FROM lists WHERE pid = ? AND type = ? AND external_id = ? LIMIT 1",
            [$pid, $type, $externalId]
        );
        return is_array($row) && isset($row['id']);
    }

    protected function isDuplicateVitalExternalId(int $pid, string $externalId): bool
    {
        $row = QueryUtils::querySingleRow(
            "SELECT id FROM form_vitals WHERE pid = ? AND external_id = ? LIMIT 1",
            [$pid, $externalId]
        );
        return is_array($row) && isset($row['id']);
    }

    /**
     * @param array<string, mixed> $fields
     */
    protected function insertListRecord(int $pid, string $type, array $fields, string $externalId, int $userId): int
    {
        return $this->dbInsert('lists', $this->buildListColumns($pid, $type, $fields, $externalId, $userId));
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    protected function buildListColumns(int $pid, string $type, array $fields, string $externalId, int $userId): array
    {
        return [
            'pid' => $pid,
            'type' => $type,
            'title' => (string) ($fields['title'] ?? ''),
            'begdate' => isset($fields['begdate']) ? (string) $fields['begdate'] : date('Y-m-d'),
            'enddate' => isset($fields['enddate']) && $fields['enddate'] !== null ? (string) $fields['enddate'] : null,
            'activity' => 1,
            'external_id' => $externalId,
            'date' => date('Y-m-d H:i:s'),
            'user' => $userId,
            'diagnosis' => $this->optionalListString($fields, 'diagnosis'),
            'reaction' => $this->optionalListString($fields, 'reaction'),
            'severity_al' => $this->optionalListString($fields, 'severity'),
            'comments' => $this->optionalListString($fields, 'comments'),
        ];
    }

    /**
     * OpenEMR's lists table stores several category-specific fields as
     * NOT NULL strings even when they are irrelevant to the row type.
     *
     * @param array<string, mixed> $fields
     */
    protected function optionalListString(array $fields, string $key): string
    {
        return isset($fields[$key]) && $fields[$key] !== null ? (string) $fields[$key] : '';
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function insertPnoteRecord(int $pid, array $fields, int $userId): void
    {
        $title = is_string($fields['title'] ?? null) ? $fields['title'] : 'Visit Note';
        $body  = is_string($fields['body']  ?? null) ? $fields['body']  : '';
        $now   = gmdate('Y-m-d H:i:s');
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO pnotes (pid, date, title, body, user, activity, authorized, message_status)'
            . ' VALUES (?, ?, ?, ?, ?, 1, 1, ?)',
            [$pid, $now, $title, $body, (string) $userId, 'New'],
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    protected function updateListRecord(int $pid, int $existingId, string $type, array $fields, int $userId): int
    {
        $updates = [];
        $params = [];
        $allowed = ['title', 'begdate', 'enddate', 'diagnosis', 'reaction', 'severity_al', 'comments'];

        foreach ($allowed as $column) {
            $source = $column === 'severity_al' ? 'severity' : $column;
            if (array_key_exists($source, $fields)) {
                $updates[] = $column . " = ?";
                $params[] = $fields[$source];
            }
        }

        if ($updates === []) {
            return 0;
        }

        $updates[] = "date = ?";
        $params[] = date('Y-m-d H:i:s');
        $updates[] = "user = ?";
        $params[] = $userId;
        $params[] = $existingId;
        $params[] = $type;
        $params[] = $pid;

        $sql = "UPDATE lists SET " . implode(', ', $updates) . " WHERE id = ? AND type = ? AND pid = ?";
        return $this->dbStatement($sql, $params);
    }

    protected function discontinueListRecord(int $existingId, string $type, string $endDate): int
    {
        return $this->dbStatement(
            "UPDATE lists SET activity=0, enddate=? WHERE id=? AND type=?",
            [$endDate, $existingId, $type]
        );
    }

    protected function findLatestEncounterId(int $pid): ?int
    {
        $row = QueryUtils::querySingleRow(
            "SELECT id FROM form_encounter WHERE pid = ? ORDER BY date DESC, id DESC LIMIT 1",
            [$pid]
        );

        if (!is_array($row) || !isset($row['id']) || !is_numeric($row['id'])) {
            return null;
        }

        return (int) $row['id'];
    }

    /**
     * @param array<string, mixed> $vitalFields
     */
    protected function insertVitalForEncounter(
        int $pid,
        int $encounterId,
        array $vitalFields,
        string $externalId,
        int $userId
    ): int {
        $date = isset($vitalFields['measurement_at_utc']) ? (string) $vitalFields['measurement_at_utc'] : gmdate('Y-m-d H:i:s');
        $vitalId = $this->dbInsert('form_vitals', [
            'pid' => $pid,
            'user' => $userId,
            'date' => $date,
            'bps' => $vitalFields['bps'],
            'bpd' => $vitalFields['bpd'],
            'weight' => $vitalFields['weight'],
            'temperature' => $vitalFields['temperature'],
            'pulse' => $vitalFields['pulse'],
            'activity' => 1,
            'external_id' => $externalId,
        ]);

        $this->dbInsert('forms', [
            'date' => date('Y-m-d H:i:s'),
            'encounter' => $encounterId,
            'form_name' => 'Vitals',
            'formdir' => 'vitals',
            'user' => (string) $userId,
            'groupname' => '',
            'authorized' => 1,
            'activity' => 1,
            'pid' => $pid,
            'form_id' => $vitalId,
        ]);

        return $vitalId;
    }

    protected function beginTransaction(): void
    {
        sqlBeginTrans();
    }

    protected function commitTransaction(): void
    {
        sqlCommitTrans();
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function emitAuditLog(array $payload): void
    {
        error_log('clinical_copilot_chart_commit ' . json_encode($payload));
    }

    /**
     * @param array<string, mixed> $proposal
     */
    private function audit(int $userId, array $proposal, int $success, string $status, ?string $error): void
    {
        // Existing structured error_log path — kept for ops debugging.
        $this->emitAuditLog([
            'event' => 'copilot_chart_commit',
            'user_id' => $userId,
            'success' => $success,
            'status' => $status,
            'proposal_id' => (string) ($proposal['proposal_id'] ?? ''),
            'category' => (string) ($proposal['category'] ?? ''),
            'operation' => (string) ($proposal['operation'] ?? ''),
            'error' => $error,
        ]);

        // New encrypted DB audit path. Defensive: any failure in audit recording
        // must NOT leak past this method — chart-write success cannot be undone
        // by audit-write failure. A future hardening step will move this inside
        // the chart-write transaction.
        try {
            $proposalId = (string) ($proposal['proposal_id'] ?? '');
            $category = (string) ($proposal['category'] ?? '');
            $operation = (string) ($proposal['operation'] ?? '');
            $fields = is_array($proposal['fields'] ?? null) ? $proposal['fields'] : [];
            $traceId = is_string($proposal['source_trace_id'] ?? null) ? $proposal['source_trace_id'] : null;
            $promptVersion = is_string($proposal['prompt_version'] ?? null) ? $proposal['prompt_version'] : null;
            $pid = isset($proposal['patient_pid']) && is_numeric($proposal['patient_pid'])
                ? (int) $proposal['patient_pid']
                : 0;

            $write = new ApprovedChartWrite(
                proposalId: $proposalId,
                pid: $pid,
                userId: $userId,
                section: $category,
                field: $operation,
                beforeValue: null,
                afterValue: $fields !== [] ? json_encode($fields) : null,
                approvalAction: $success === 1 ? 'approved' : 'rejected',
                traceId: $traceId,
                promptVersion: $promptVersion,
            );

            // Use recordApproval (no callback) so we don't disturb the existing
            // chart-write flow. The audit row is encrypted at rest via CryptoGen.
            $this->auditService->recordApproval($write);
        } catch (\Throwable $e) {
            error_log('ChartWriteAuditService recordApproval failed: ' . $e->getMessage());
        }
    }

    private function externalIdFromProposalId(string $proposalId): string
    {
        return substr($proposalId, 0, 20);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, int|float|string|null>
     */
    private function extractVitalFields(array $fields): array
    {
        return [
            'bps' => isset($fields['bps']) && $fields['bps'] !== '' ? (int) $fields['bps'] : null,
            'bpd' => isset($fields['bpd']) && $fields['bpd'] !== '' ? (int) $fields['bpd'] : null,
            'weight' => isset($fields['weight']) && $fields['weight'] !== '' ? (float) $fields['weight'] : null,
            'temperature' => isset($fields['temperature']) && $fields['temperature'] !== '' ? (float) $fields['temperature'] : null,
            'pulse' => isset($fields['pulse']) && $fields['pulse'] !== '' ? (int) $fields['pulse'] : null,
            'measurement_at_utc' => isset($fields['measurement_at_utc']) ? (string) $fields['measurement_at_utc'] : null,
        ];
    }

    private function isYmdDate(string $value): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));
        return checkdate($month, $day, $year);
    }

    private function isIso8601(string $value): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T/', $value)) {
            return false;
        }
        return strtotime($value) !== false;
    }

    private function isUuidV4(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value
        );
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function dbInsert(string $table, array $columns): int
    {
        $fields = [];
        $placeholders = [];
        $params = [];
        foreach ($columns as $name => $value) {
            $fields[] = $name;
            $placeholders[] = '?';
            $params[] = $value;
        }

        $sql = "INSERT INTO " . $table . " (" . implode(',', $fields) . ") VALUES (" . implode(',', $placeholders) . ")";
        return (int) sqlInsert($sql, $params);
    }

    /**
     * @param list<mixed> $params
     */
    private function dbStatement(string $sql, array $params): int
    {
        $result = sqlStatement($sql, $params);
        if ($result === false) {
            throw new \RuntimeException('SQL statement failed.');
        }
        return 1;
    }
}
