<?php

/**
 * CsrfUtils class.
 *
 *   OpenEMR CSRF prevention strategy:
 *    1. A secret key is created upon login that is stored in session.
 *    2. This key is used to build CSRF tokens via hash_hmac().
 *    3. This mechanism allows creation of infinite CSRF tokens from 1 secret key.
 *    4. Currently creating separate tokens for 'api' and 'default'.
 *    5. Note we are truncating the hash_hmac() hash to 40 characters (rather than
 *       the full 64 of a sha256 hash) so as not to break character limits when
 *       CSRF tokens are used in GET requests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Csrf;

use OpenEMR\Common\Session\SessionWrapperFactory;
use RuntimeException;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class CsrfUtils
{
    /**
     * Resolve session interface, falling back to native $_SESSION for base image compatibility.
     */
    private static function resolveSession(?SessionInterface $session): SessionInterface|NativeSessionAdapter
    {
        if ($session !== null) {
            return $session;
        }

        if (class_exists(SessionWrapperFactory::class)) {
            $factory = SessionWrapperFactory::getInstance();
            if (method_exists($factory, 'getActiveSession')) {
                try {
                    return $factory->getActiveSession();
                } catch (\Throwable) {
                    // Fall through to native adapter
                }
            }
            if (method_exists($factory, 'getWrapper')) {
                try {
                    /** @var SessionInterface $wrapper */
                    $wrapper = $factory->getWrapper();
                    return $wrapper;
                } catch (\Throwable) {
                    // Fall through to native adapter
                }
            }
        }

        return new NativeSessionAdapter();
    }

    // Function to create a private csrf key and store as a session variable
    //  Note this key always remains private and never leaves server session. It is used to create
    //  the csrf tokens.
    public static function setupCsrfKey(?SessionInterface $session = null): void
    {
        $resolved = self::resolveSession($session);
        $privateKey = random_bytes(32);
        $resolved->set('csrf_private_key', $privateKey);
        if (empty($resolved->get('csrf_private_key', null))) {
            error_log("OpenEMR Error : OpenEMR is potentially not secure because unable to create the CSRF key.");
        }
    }

    // Function to collect the csrf token
    //  Limiting token size to 40 (truncated 64(sha256 hash size) to 40) to avoid long GET requests
    //  $subject allows creation of different csrf tokens:
    //    Using 'api' for the internal api csrf token
    //    Using 'default' for everything else (for now)
    //  Backward compatible:
    //    - collectCsrfToken('api')                 (legacy single-arg)
    //    - collectCsrfToken($session, 'api')       (modern)
    //    - collectCsrfToken('api', $session)       (base-image OpenEMR 8.x order — see overlay note)
    //    - collectCsrfToken(null, null)            (from TwigExtension)
    public static function collectCsrfToken(
        SessionInterface|string|null $session = null,
        SessionInterface|string|null $subject = null,
    ): string {
        // Normalize: if caller passed (string $subject, SessionInterface $session)
        // — the base-image OpenEMR 8.x AuthorizationController.php order — swap so
        // $session holds the SessionInterface and $subject holds the string. This
        // unblocks /oauth2/default/provider/login on Railway without overlaying
        // AuthorizationController.php (which would cascade through Kernel /
        // OEHttpKernel / OEGlobalsBag::getWebRoot drift).
        if (is_string($session) && $subject instanceof SessionInterface) {
            [$session, $subject] = [$subject, $session];
        }
        $subjectStr = is_string($subject) ? $subject : 'default';
        if (is_string($session)) {
            $subjectStr = $session;
            $resolved = self::resolveSession(null);
        } else {
            $resolved = self::resolveSession($session);
        }
        $privateKey = $resolved->get('csrf_private_key', null);
        if ($privateKey === null || $privateKey === '') {
            throw new RuntimeException("OpenEMR is potentially not secure because CSRF key is empty.");
        }
        return substr(hash_hmac('sha256', $subjectStr, (string) $privateKey), 0, 40);
    }

    /**
     * Verify the CSRF token from request input and throw on failure.
     *
     * Combines token extraction, type safety, and verification into a single call.
     * Uses filter_input() to read from the specified superglobal.
     *
     * @param 0|1|2|4|5 $inputType INPUT_POST, INPUT_GET, INPUT_COOKIE, INPUT_SERVER, or INPUT_ENV
     * @param ?SessionInterface $session Defaults to the active session from SessionWrapperFactory
     * @param bool $dieOnFail If true, call csrfNotVerified() (sets 403 and
     *                        exits) instead of throwing. Use for legacy call
     *                        sites that rely on the hard-exit behavior.
     * @throws CsrfInvalidException if the token is missing or invalid (when $dieOnFail is false)
     */
    public static function checkCsrfInput(
        int $inputType,
        ?SessionInterface $session = null,
        string $key = 'csrf_token_form',
        string $subject = 'default',
        bool $dieOnFail = false,
    ): void {
        $resolved = self::resolveSession($session);
        $token = filter_input($inputType, $key, FILTER_DEFAULT, FILTER_REQUIRE_SCALAR);
        if (!self::verifyCsrfToken($token, $resolved instanceof SessionInterface ? $resolved : null, $subject)) {
            if ($dieOnFail) {
                self::csrfNotVerified();
            }
            throw new CsrfInvalidException('CSRF token validation failed');
        }
    }

    // Function to verify a csrf_token
    //  Backward compatible:
    //    - verifyCsrfToken($token)                       (legacy)
    //    - verifyCsrfToken($token, 'api')                (subject only)
    //    - verifyCsrfToken($token, $session, 'api')      (modern)
    //    - verifyCsrfToken($token, 'api', $session)      (base-image 8.x order)
    //    - verifyCsrfToken($token, null, null)           (from TwigExtension)
    public static function verifyCsrfToken(
        $token,
        SessionInterface|string|null $sessionOrSubject = null,
        SessionInterface|string|null $subject = null,
    ): bool {
        // Normalize legacy base-image arg order: ($token, string $subject, SessionInterface $session)
        if (is_string($sessionOrSubject) && $subject instanceof SessionInterface) {
            [$sessionOrSubject, $subject] = [$subject, $sessionOrSubject];
        }
        $subjectStr = is_string($subject) ? $subject : 'default';
        if (is_string($sessionOrSubject)) {
            $subjectStr = $sessionOrSubject;
            $resolved = self::resolveSession(null);
        } else {
            $resolved = self::resolveSession($sessionOrSubject);
        }
        $currentToken = self::collectCsrfToken($resolved instanceof SessionInterface ? $resolved : null, $subjectStr);

        if (in_array($token, [null, '', false], true)) {
            return false;
        }
        return hash_equals($currentToken, $token);
    }

    /**
     * Record a CSRF violation: set HTTP 403, optionally echo and log.
     *
     * Use this when you need to record the failure but handle the
     * response yourself (e.g. return a Response object or throw).
     */
    public static function csrfViolation(bool $toScreen = true, bool $toLog = true): void
    {
        http_response_code(403);
        if ($toScreen) {
            echo xlt('Authentication Error');
        }
        if ($toLog) {
            error_log("OpenEMR CSRF token authentication error");
        }
    }

    /**
     * Record a CSRF violation and terminate the request.
     *
     * @param ?(callable(): void) $beforeExit Optional callback to run before exiting
     *                                         (e.g. render a template, clean up session)
     */
    public static function csrfNotVerified(
        bool $toScreen = true,
        bool $toLog = true,
        ?callable $beforeExit = null,
    ): never {
        self::csrfViolation($toScreen, $toLog);
        if ($beforeExit !== null) {
            $beforeExit();
        }
        exit;
    }
}

/**
 * Minimal adapter for native $_SESSION to provide get/set interface.
 *
 * Used as a fallback when SessionWrapperFactory isn't available (base image)
 * or getActiveSession() fails. This class is intentionally in the same file
 * as CsrfUtils so it can be COPYed as a single file to the Railway image.
 */
class NativeSessionAdapter
{
    public function set(string $name, mixed $value): void
    {
        $_SESSION[$name] = $value;
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return $_SESSION[$name] ?? $default;
    }
}
