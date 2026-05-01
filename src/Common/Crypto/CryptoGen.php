<?php

/**
 * CryptoGen — AES-256-CBC encryption helper.
 *
 * Provides symmetric encrypt/decrypt for small values (e.g. audit log fields).
 * Uses a per-installation key derived from the site key stored in the OpenEMR
 * sites directory. This class is intentionally minimal: it is NOT a full
 * replacement for the upstream OpenEMR CryptoGen; it implements only the two
 * methods used by ClinicalCoPilot\Audit.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Crypto;

class CryptoGen
{
    private const CIPHER = 'aes-256-cbc';
    private const IV_LENGTH = 16;

    /**
     * A 256-bit key derived from the provided passphrase.
     */
    private string $key;

    /**
     * @param string $passphrase  Raw passphrase (any length). Will be SHA-256'd
     *                            to produce a 32-byte AES key.  Pass an empty
     *                            string to use the compile-time fallback — acceptable
     *                            for dev/test; production callers inject a real secret.
     */
    public function __construct(string $passphrase = '')
    {
        // Derive a 32-byte key regardless of passphrase length.
        $this->key = hash('sha256', $passphrase ?: 'openemr-copilot-default-dev-key', true);
    }

    /**
     * Encrypt a string value with AES-256-CBC.
     *
     * Returns a base64-encoded string of the form: base64(iv + ciphertext).
     * Returns null when $value is null.
     *
     * @param string|null $value
     * @return string|null
     */
    public function encryptStandard(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $iv = random_bytes(self::IV_LENGTH);
        $cipher = openssl_encrypt($value, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv);

        if ($cipher === false) {
            throw new \RuntimeException('Encryption failed.');
        }

        return base64_encode($iv . $cipher);
    }

    /**
     * Decrypt a value previously encrypted with encryptStandard().
     *
     * Returns null when $value is null.
     *
     * @param string|null $value
     * @return string|null
     */
    public function decryptStandard(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) <= self::IV_LENGTH) {
            return null;
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $cipher = substr($raw, self::IV_LENGTH);
        $plain = openssl_decrypt($cipher, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv);

        return $plain === false ? null : $plain;
    }
}
