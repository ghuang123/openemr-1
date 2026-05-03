<?php

/**
 * vitals save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");
require_once("$srcdir/api.inc.php");
require_once "C_FormVitals.class.php";

use OpenEMR\ClinicalCoPilot\Cache\BriefingPrewarmTrigger;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$c = new C_FormVitals();
echo $c->default_action_process();
@formJump();

// Clinical Co-Pilot pre-warm: when COPILOT_PREWARM_ON_VITALS_SAVE=1, fire a
// background briefing-cache pre-warm so the doctor's first panel-open is a
// cache hit instead of a 4–8 s cold generation. The trigger is gated on the
// flag, swallows every error, and (when on PHP-FPM) defers work until after
// the response has flushed via fastcgi_finish_request().
$prewarmPid    = OEGlobalsBag::getInstance()->getInt('pid');
$prewarmUserId = isset($_SESSION['authUserID']) && is_numeric($_SESSION['authUserID'])
    ? (int) $_SESSION['authUserID']
    : 0;
BriefingPrewarmTrigger::fire($prewarmUserId, $prewarmPid);
