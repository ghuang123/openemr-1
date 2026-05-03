<?php

/**
 * Isolated tests for SmartTokenStore — DB IO is intercepted by a Fake that
 * holds rows in memory. Encryption uses a deterministic AES-CBC stub
 * (matches the FakeCryptoGen pattern from ChartWriteAuditServiceTest).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart;

use OpenEMR\ClinicalCoPilot\Smart\SmartToken;
use OpenEMR\ClinicalCoPilot\Smart\SmartTokenStore;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Crypto\KeySource;
use PHPUnit\Framework\TestCase;

final class SmartTokenStoreTest extends TestCase
{
    private function makeToken(
        string $accessToken = 'access-1',
        ?string $refreshToken = 'refresh-1',
        ?string $idToken = 'id-1',
        bool $refreshFailed = false,
    ): SmartToken {
        return new SmartToken(
            userId: 7,
            fhirIss: 'https://ehr.example.com/fhir',
            patientFhirId: 'pat-123',
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            idToken: $idToken,
            expiresAt: new \DateTimeImmutable('2026-05-02 00:00:00', new \DateTimeZone('UTC')),
            scopes: ['launch', 'openid', 'patient/Patient.read'],
            lastRefreshAt: null,
            refreshFailed: $refreshFailed,
        );
    }

    public function testSaveAndLoadRoundtripsAllFields(): void
    {
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $token = $this->makeToken();
        $store->save($token);

        $loaded = $store->load(7, 'https://ehr.example.com/fhir');
        $this->assertNotNull($loaded);
        $this->assertSame('access-1', $loaded->accessToken);
        $this->assertSame('refresh-1', $loaded->refreshToken);
        $this->assertSame('id-1', $loaded->idToken);
        $this->assertSame('pat-123', $loaded->patientFhirId);
        $this->assertSame(7, $loaded->userId);
        $this->assertFalse($loaded->refreshFailed);
        $this->assertSame(['launch', 'openid', 'patient/Patient.read'], $loaded->scopes);
    }

    public function testStoredAccessTokenIsNotPlaintext(): void
    {
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeToken('plaintext-secret'));

        $row = $store->getRawRow(7, 'https://ehr.example.com/fhir');
        $this->assertNotNull($row);
        $this->assertNotSame('plaintext-secret', $row['access_token_encrypted']);
        $this->assertNotSame('plaintext-secret', $row['refresh_token_encrypted'] ?? null);
        $this->assertNotSame('plaintext-secret', $row['id_token_encrypted'] ?? null);
    }

    public function testLoadReturnsNullWhenNoRow(): void
    {
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $this->assertNull($store->load(99, 'https://ehr.example.com/fhir'));
    }

    public function testSaveRefreshesInPlaceForExistingUserIss(): void
    {
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeToken('access-1'));

        $newer = new SmartToken(
            userId: 7,
            fhirIss: 'https://ehr.example.com/fhir',
            patientFhirId: 'pat-123',
            accessToken: 'access-2',
            refreshToken: 'refresh-2',
            idToken: 'id-2',
            expiresAt: new \DateTimeImmutable('2026-05-03 00:00:00', new \DateTimeZone('UTC')),
            scopes: ['launch'],
            lastRefreshAt: new \DateTimeImmutable('2026-05-02 12:00:00', new \DateTimeZone('UTC')),
            refreshFailed: false,
        );
        $store->save($newer);

        $loaded = $store->load(7, 'https://ehr.example.com/fhir');
        $this->assertSame('access-2', $loaded?->accessToken);
        $this->assertSame('refresh-2', $loaded?->refreshToken);
        $this->assertSame(1, $store->getRowCount(), 'Refresh-in-place must not insert a duplicate row');
    }

    public function testSavePreservesPriorRefreshTokenWhenNewIsNull(): void
    {
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeToken('access-1', refreshToken: 'refresh-1'));

        // Some EHRs (and refresh roundtrips) only return access_token. We
        // must keep the existing refresh token for the next refresh attempt.
        $newer = new SmartToken(
            userId: 7,
            fhirIss: 'https://ehr.example.com/fhir',
            patientFhirId: 'pat-123',
            accessToken: 'access-2',
            refreshToken: null,
            idToken: 'id-2',
            expiresAt: new \DateTimeImmutable('2026-05-03 00:00:00', new \DateTimeZone('UTC')),
            scopes: ['launch'],
        );
        $store->save($newer);

        $loaded = $store->load(7, 'https://ehr.example.com/fhir');
        $this->assertSame('refresh-1', $loaded?->refreshToken, 'prior refresh token must be preserved');
    }

    public function testMarkRefreshFailedSetsFlag(): void
    {
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeToken());

        $store->markRefreshFailed(7, 'https://ehr.example.com/fhir');

        $loaded = $store->load(7, 'https://ehr.example.com/fhir');
        $this->assertTrue($loaded?->refreshFailed);
    }

    public function testNullRefreshTokenSavedAsNull(): void
    {
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeToken(refreshToken: null, idToken: null));

        $row = $store->getRawRow(7, 'https://ehr.example.com/fhir');
        $this->assertNull($row['refresh_token_encrypted']);
        $this->assertNull($row['id_token_encrypted']);
    }
}

/**
 * In-memory store. Replaces sqlQuery/sqlInsert/sqlStatement with a simple
 * keyed array. Mirrors the FakeChartWriteAuditService pattern.
 */
final class InMemorySmartTokenStore extends SmartTokenStore
{
    /** @var array<string, array<string, mixed>> */
    private array $rows = [];

    public function getRawRow(int $userId, string $iss): ?array
    {
        return $this->fetchRow($userId, $iss);
    }

    public function getRowCount(): int
    {
        return count($this->rows);
    }

    private function key(int $userId, string $iss): string
    {
        return $userId . '|' . $iss;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function fetchRow(int $userId, string $fhirIss): ?array
    {
        return $this->rows[$this->key($userId, $fhirIss)] ?? null;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function insertRow(array $row): void
    {
        $this->rows[$this->key((int) $row['user_id'], (string) $row['fhir_iss'])] = $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function updateRow(int $userId, string $fhirIss, array $row): void
    {
        $key = $this->key($userId, $fhirIss);
        if (!isset($this->rows[$key])) {
            return;
        }
        $this->rows[$key] = array_merge($this->rows[$key], $row);
    }
}

/**
 * Deterministic AES-CBC stub. Matches the FakeCryptoGen pattern.
 */
final class InMemoryCrypto implements CryptoInterface
{
    private const CIPHER = 'aes-256-cbc';
    private const KEY    = '0123456789abcdef0123456789abcdef';

    public function encryptStandard(?string $value, KeySource $keySource = KeySource::Drive): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $iv = random_bytes(16);
        $ciphertext = openssl_encrypt($value, self::CIPHER, self::KEY, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $ciphertext);
    }

    public function decryptStandard(?string $value, KeySource $keySource = KeySource::Drive, ?int $minimumVersion = null): false|string
    {
        if ($value === null || $value === '') {
            return false;
        }
        $raw = base64_decode($value, strict: true);
        if ($raw === false || strlen($raw) <= 16) {
            return false;
        }
        $iv = substr($raw, 0, 16);
        $ct = substr($raw, 16);
        $plain = openssl_decrypt($ct, self::CIPHER, self::KEY, OPENSSL_RAW_DATA, $iv);
        return $plain === false ? false : $plain;
    }

    public function cryptCheckStandard(?string $value): bool
    {
        return $this->decryptStandard($value) !== false;
    }

    public function encryptForDatabase(?string $value): string
    {
        return $this->encryptStandard($value);
    }

    public function decryptFromDatabase(?string $value, ?int $minimumVersion = null): string
    {
        $result = $this->decryptStandard($value);
        return $result === false ? (string) $value : $result;
    }
}
