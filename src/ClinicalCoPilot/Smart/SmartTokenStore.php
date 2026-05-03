<?php

/**
 * SmartTokenStore — encrypted, DB-backed store for SMART-on-FHIR tokens.
 *
 * Mirrors the W6 audit pattern from ChartWriteAuditService:
 *   - DB column type for ciphertext is MEDIUMBLOB (CryptoGen output is binary).
 *   - All actual SQL calls are isolated in protected methods so a Fake test
 *     double can override them without a real database connection.
 *   - Encryption is done via the injected CryptoInterface — production wires
 *     CryptoGen, dev/local wires a stub. No plaintext fallback.
 *
 * Storage shape — see migration AddCopilotSmartTokenTable. The (user_id,
 * fhir_iss) pair is unique; upsert is used to refresh in place.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart;

use OpenEMR\Common\Crypto\CryptoInterface;

class SmartTokenStore
{
    public function __construct(
        private readonly CryptoInterface $crypto,
    ) {
    }

    /**
     * Insert or refresh-in-place a token row keyed by (user_id, fhir_iss).
     *
     * Preserves existing refresh_token when the new token does not include
     * one (some EHRs only issue refresh on the original code-exchange).
     */
    public function save(SmartToken $token): void
    {
        $existing = $this->fetchRow($token->userId, $token->fhirIss);

        $refreshToken = $token->refreshToken;
        if ($refreshToken === null && $existing !== null) {
            // Preserve the prior refresh token across refresh roundtrips.
            $existingRefreshCipher = $existing['refresh_token_encrypted'] ?? null;
            if (is_string($existingRefreshCipher) && $existingRefreshCipher !== '') {
                $existingRefresh = $this->crypto->decryptStandard($existingRefreshCipher);
                if (is_string($existingRefresh) && $existingRefresh !== '') {
                    $refreshToken = $existingRefresh;
                }
            }
        }

        $row = [
            'user_id'                 => $token->userId,
            'fhir_iss'                => $token->fhirIss,
            'patient_fhir_id'         => $token->patientFhirId,
            'access_token_encrypted'  => $this->crypto->encryptStandard($token->accessToken),
            'refresh_token_encrypted' => $refreshToken === null
                ? null
                : $this->crypto->encryptStandard($refreshToken),
            'id_token_encrypted'      => $token->idToken === null
                ? null
                : $this->crypto->encryptStandard($token->idToken),
            'expires_at'              => $token->expiresAt->format('Y-m-d H:i:s'),
            'scopes_json'             => json_encode(array_values($token->scopes), JSON_THROW_ON_ERROR),
            'last_refresh_at'         => $token->lastRefreshAt?->format('Y-m-d H:i:s'),
            'refresh_failed'          => $token->refreshFailed ? 1 : 0,
        ];

        if ($existing === null) {
            $this->insertRow($row);
        } else {
            $this->updateRow($token->userId, $token->fhirIss, $row);
        }
    }

    /**
     * Fetch and decrypt the stored token for (user_id, iss). Returns null when
     * no row exists for the pair.
     */
    public function load(int $userId, string $fhirIss): ?SmartToken
    {
        $row = $this->fetchRow($userId, $fhirIss);
        if ($row === null) {
            return null;
        }

        $accessTokenCipher = $row['access_token_encrypted'] ?? null;
        if (!is_string($accessTokenCipher) || $accessTokenCipher === '') {
            return null;
        }
        $accessToken = $this->crypto->decryptStandard($accessTokenCipher);
        if (!is_string($accessToken) || $accessToken === '') {
            return null;
        }

        $refreshToken = null;
        $refreshCipher = $row['refresh_token_encrypted'] ?? null;
        if (is_string($refreshCipher) && $refreshCipher !== '') {
            $decrypted = $this->crypto->decryptStandard($refreshCipher);
            $refreshToken = is_string($decrypted) && $decrypted !== '' ? $decrypted : null;
        }

        $idToken = null;
        $idCipher = $row['id_token_encrypted'] ?? null;
        if (is_string($idCipher) && $idCipher !== '') {
            $decrypted = $this->crypto->decryptStandard($idCipher);
            $idToken = is_string($decrypted) && $decrypted !== '' ? $decrypted : null;
        }

        $scopesJson = (string) ($row['scopes_json'] ?? '[]');
        /** @var mixed $scopesDecoded */
        $scopesDecoded = json_decode($scopesJson, true);
        $scopes = is_array($scopesDecoded)
            ? array_values(array_filter($scopesDecoded, 'is_string'))
            : [];

        $expiresAt = new \DateTimeImmutable((string) ($row['expires_at'] ?? 'now'));
        $lastRefreshRaw = $row['last_refresh_at'] ?? null;
        $lastRefreshAt = is_string($lastRefreshRaw) && $lastRefreshRaw !== ''
            ? new \DateTimeImmutable($lastRefreshRaw)
            : null;

        return new SmartToken(
            userId: (int) ($row['user_id'] ?? $userId),
            fhirIss: (string) ($row['fhir_iss'] ?? $fhirIss),
            patientFhirId: isset($row['patient_fhir_id']) && is_string($row['patient_fhir_id'])
                ? $row['patient_fhir_id']
                : null,
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            idToken: $idToken,
            expiresAt: $expiresAt,
            scopes: $scopes,
            lastRefreshAt: $lastRefreshAt,
            refreshFailed: (int) ($row['refresh_failed'] ?? 0) === 1,
        );
    }

    /**
     * Mark a token as having failed refresh. Sets refresh_failed=1 so the
     * next attempt routes to SmartReauthRequiredException without trying.
     */
    public function markRefreshFailed(int $userId, string $fhirIss): void
    {
        $this->updateRow($userId, $fhirIss, [
            'refresh_failed' => 1,
        ]);
    }

    // -------------------------------------------------------------------
    // Protected DB IO — overridable by FakeSmartTokenStore in tests.
    // -------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    protected function fetchRow(int $userId, string $fhirIss): ?array
    {
        $row = sqlQuery(
            'SELECT * FROM copilot_smart_token WHERE user_id = ? AND fhir_iss = ? LIMIT 1',
            [$userId, $fhirIss],
        );
        if (!is_array($row) || $row === []) {
            return null;
        }
        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function insertRow(array $row): void
    {
        $fields       = array_keys($row);
        $placeholders = array_fill(0, count($fields), '?');
        $params       = array_values($row);

        $sql = sprintf(
            'INSERT INTO copilot_smart_token (%s) VALUES (%s)',
            implode(', ', $fields),
            implode(', ', $placeholders),
        );

        sqlInsert($sql, $params);
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function updateRow(int $userId, string $fhirIss, array $row): void
    {
        if ($row === []) {
            return;
        }
        $assignments = array_map(static fn(string $col): string => $col . ' = ?', array_keys($row));
        $params = array_values($row);
        $params[] = $userId;
        $params[] = $fhirIss;

        $sql = sprintf(
            'UPDATE copilot_smart_token SET %s WHERE user_id = ? AND fhir_iss = ?',
            implode(', ', $assignments),
        );

        sqlStatement($sql, $params);
    }
}
