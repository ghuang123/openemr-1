<?php

/**
 * SttException — thrown by SttServiceInterface implementations when
 * transcription fails. Distinct from CoPilotException so the recording
 * loop can route STT failures to a dedicated error path without
 * collapsing the entire briefing/clarify session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

final class SttException extends \RuntimeException
{
}
