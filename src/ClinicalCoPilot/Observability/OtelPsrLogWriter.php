<?php

/**
 * OtelPsrLogWriter — bridges OpenTelemetry SDK internal logging to our PSR-3 logger.
 *
 * The OTel SDK uses an internal LogWriter for diagnostic messages (export failures,
 * configuration warnings). By default it writes to stderr. We adapt it to our
 * Monolog/PSR-3 logger so OTel diagnostics flow through the same channel as the
 * rest of the Co-Pilot's logs — specifically so that silent exporter failures on
 * Railway become visible.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

use OpenTelemetry\API\Behavior\Internal\LogWriter\LogWriterInterface;
use Psr\Log\LoggerInterface;

final class OtelPsrLogWriter implements LogWriterInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function write($level, string $message, array $context): void
    {
        $psrLevel = self::mapLevel((string) $level);
        $this->logger->log($psrLevel, 'OTel SDK: ' . $message, $context);
    }

    private static function mapLevel(string $level): string
    {
        // OTel uses syslog-style levels (emergency, alert, critical, error,
        // warning, notice, info, debug). PSR-3 uses the same names. Default
        // anything unexpected to 'warning' so it's visible.
        return in_array($level, [
            'emergency', 'alert', 'critical', 'error',
            'warning', 'notice', 'info', 'debug',
        ], true) ? $level : 'warning';
    }
}
