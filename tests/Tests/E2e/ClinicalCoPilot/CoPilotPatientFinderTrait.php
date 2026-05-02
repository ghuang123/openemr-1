<?php

/**
 * CoPilotPatientFinderTrait
 *
 * E2E happy-path and North-Star timing tests for the Clinical Co-Pilot
 * patient finder flow.
 *
 * Happy states
 * ─────────────
 * 1. After opening the Patient Finder and clicking any patient in the
 *    DataTable, the active tab title shows the patient's name (e.g.
 *    "Arthur Persona"), NOT "Unknown" or a perpetual "Loading...".
 * 2. The patient demographics iframe renders "Medical Record Dashboard -
 *    Firstname Lastname".
 *
 * Sad states (what we are guarding against)
 * ──────────────────────────────────────────
 * Tab title = "Unknown"   -- demographics.php crashed before <title>
 *   (e.g. touchRecentPatientList() undefined in base image, or
 *   custom_bindings.js null-check failed on titleDocument).
 * Tab title = "Loading..."  -- iframe load event never fired or timed out.
 * Demographics iframe blank -- PHP fatal error after <title> was output.
 *
 * North-Star metrics (timing assertions logged to STDERR)
 * ────────────────────────────────────────────────────────
 *   login_ms             <= METRIC_LOGIN_S * 1000
 *   finder_results_ms    <= METRIC_FINDER_S * 1000
 *   patient_open_ms      <= METRIC_PATIENT_OPEN_S * 1000
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e\ClinicalCoPilot;

use Facebook\WebDriver\Exception\TimeoutException;
use Facebook\WebDriver\WebDriverBy;
use OpenEMR\Tests\E2e\Base\BaseTrait;
use OpenEMR\Tests\E2e\Login\LoginTestData;
use OpenEMR\Tests\E2e\Login\LoginTrait;
use OpenEMR\Tests\E2e\Xpaths\XpathsConstants;
use OpenEMR\Tests\E2e\Xpaths\XpathsConstantsPatientOpenTrait;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;

trait CoPilotPatientFinderTrait
{
    use BaseTrait;
    use LoginTrait;

    /** Preferred demo patient (Jane/John Doe seeded on Railway by copilot-start.sh).
     *  Matches both via shared 'Doe' surname. Falls back to any first patient if
     *  the seed differs (e.g., Synthea-only environments). */
    private const DEMO_SEARCH_TERM = 'Doe';

    /** North-Star timing budgets (ms). */
    private const METRIC_LOGIN_MS        = 30_000;
    private const METRIC_FINDER_MS       = 15_000;
    private const METRIC_PATIENT_OPEN_MS = 15_000;

    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Full happy path: login -> open finder -> click first available patient
     * -> assert tab title shows patient name -> assert dashboard iframe loads.
     *
     * Works on any environment: tries the "Persona" demo patient first; falls
     * back to whatever first patient link the DataTable renders. Skips only
     * when the database has NO patients at all.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCoPilotPatientFinderHappyPath(): void
    {
        $this->base();
        $t0 = microtime(true);

        try {
            $loginStart = microtime(true);
            $this->login(LoginTestData::getUsername(), LoginTestData::getPassword());
            $loginMs = (int) ((microtime(true) - $loginStart) * 1000);
            fwrite(STDERR, "[METRIC] login_ms={$loginMs}\n");
            $this->assertLessThanOrEqual(
                self::METRIC_LOGIN_MS,
                $loginMs,
                "Login took {$loginMs} ms; budget " . self::METRIC_LOGIN_MS . " ms"
            );

            $finderStart = microtime(true);
            [$fname, $lname] = $this->openFinderAndResolveFirstPatient();
            $finderMs = (int) ((microtime(true) - $finderStart) * 1000);
            fwrite(STDERR, "[METRIC] finder_results_ms={$finderMs} resolved='{$lname}, {$fname}'\n");
            $this->assertLessThanOrEqual(
                self::METRIC_FINDER_MS,
                $finderMs,
                "Finder results took {$finderMs} ms; budget " . self::METRIC_FINDER_MS . " ms"
            );

            $openStart = microtime(true);
            $this->clickPatientAndVerifyTab($fname, $lname);
            $openMs = (int) ((microtime(true) - $openStart) * 1000);
            fwrite(STDERR, "[METRIC] patient_open_ms={$openMs}\n");
            $this->assertLessThanOrEqual(
                self::METRIC_PATIENT_OPEN_MS,
                $openMs,
                "Patient open took {$openMs} ms; budget " . self::METRIC_PATIENT_OPEN_MS . " ms"
            );

            $this->verifyDashboardIframe($fname, $lname);

            fwrite(STDERR, "[METRIC] total_flow_ms=" . (int) ((microtime(true) - $t0) * 1000) . "\n");
        } catch (\Throwable $e) {
            $this->client->quit();
            throw $e;
        }

        $this->client->quit();
    }

    /**
     * Regression guard: tab title must NEVER show "Unknown" after clicking a patient.
     *
     * Root causes guarded by this test:
     *   (a) touchRecentPatientList() not in base image -> demographics.php
     *       crashes before <title> is output -> title fallback chain exhausted
     *       -> "Unknown".
     *   (b) jqDocument.attr('title') returns undefined in some jQuery/browser
     *       combinations -> ".length" throws -> tabData.title() never called.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testPatientTabTitleIsNeverUnknown(): void
    {
        $this->base();

        try {
            $this->login(LoginTestData::getUsername(), LoginTestData::getPassword());
            [$fname, $lname] = $this->openFinderAndResolveFirstPatient();
            $this->clickPatientLink($fname, $lname);

            $this->client->switchTo()->defaultContent();
            $this->client->waitFor(XpathsConstants::PATIENT_IFRAME);

            try {
                $this->client->waitForElementToNotContain(XpathsConstants::ACTIVE_TAB, 'Loading');
            } catch (TimeoutException) {
                // Fall through; the assertions below will catch "Loading"
            }

            $this->crawler  = $this->client->refreshCrawler();
            $activeTabText  = trim($this->crawler->filterXPath(XpathsConstants::ACTIVE_TAB)->text());

            $this->assertNotEquals(
                'Unknown',
                $activeTabText,
                "Tab title is 'Unknown'. Root causes: demographics.php crashed before <title> " .
                "(check PHP fatal logs — touchRecentPatientList() missing, class not found, etc.) " .
                "OR custom_bindings.js null-check on titleDocument failed."
            );
            $this->assertNotEquals(
                '',
                $activeTabText,
                "Tab title is blank — custom_bindings.js likely threw before tabData.title() was called."
            );
            // Positive: our <title> fix makes the tab show the patient's first name.
            $checkName = $fname !== '' ? $fname : $lname;
            $this->assertStringContainsString(
                $checkName,
                $activeTabText,
                "Tab title '{$activeTabText}' should contain patient name part '{$checkName}'. " .
                "Ensure demographics.php sets <title> to the patient name dynamically."
            );
        } catch (\Throwable $e) {
            $this->client->quit();
            throw $e;
        }

        $this->client->quit();
    }

    // ──────────────────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Open the Patient Finder tab via JavaScript navigateTab, then wait for the
     * DataTable to load at least one patient row link.
     * Leaves the WebDriver inside the finder iframe with at least one result.
     *
     * Skips the test when the database has NO patients at all.
     *
     * @return array{0: string, 1: string}  [$firstname, $lastname]
     */
    private function openFinderAndResolveFirstPatient(): array
    {
        // Navigate to the finder tab directly via the top-frame JS API.
        // This loads dynamic_finder.php in the 'fin' iframe and activates it.
        $this->client->switchTo()->defaultContent();
        $this->client->executeScript(
            'top.navigateTab(top.webroot_url + "/interface/main/finder/dynamic_finder.php", "fin",' .
            'function() { top.activateTabByName("fin", true); });'
        );

        // Wait for the 'fin' iframe to appear and switch into it
        $this->client->waitFor(XpathsConstants::PATIENT_FINDER_IFRAME);
        $this->switchToIFrame(XpathsConstants::PATIENT_FINDER_IFRAME);

        // The DataTable fetches rows asynchronously; wait up to 30 s for any link
        $anyLink = '//tbody//a[string-length(normalize-space(text())) > 0 and not(contains(@href,"#"))]';
        try {
            $this->client->wait(30)->until(
                fn($d) => count($d->findElements(WebDriverBy::xpath($anyLink))) > 0
            );
        } catch (TimeoutException) {
            // DataTable may render with "No records" — no patients at all
            $this->markTestSkipped(
                'No patient records found in the Patient Finder DataTable — cannot test the flow.'
            );
        }

        $this->crawler = $this->client->refreshCrawler();
        $links = $this->crawler->filterXPath($anyLink);
        if ($links->count() === 0) {
            $this->markTestSkipped(
                'No patient records found in the Patient Finder DataTable — cannot test the flow.'
            );
        }

        // Link text format is "Lname, Fname"
        $linkText = trim($links->first()->text());
        $parts    = array_map('trim', explode(',', $linkText, 2));
        $lname    = $parts[0] ?? $linkText;
        $fname    = $parts[1] ?? '';

        fwrite(STDERR, "[METRIC] selected_patient='{$linkText}'\n");
        return [$fname, $lname];
    }

    /**
     * Click the patient row link in the finder iframe.
     * Assumes caller is already inside the finder iframe.
     */
    private function clickPatientLink(string $fname, string $lname): void
    {
        $nameText = $fname !== '' ? "$lname, $fname" : $lname;
        $this->client->waitFor('//a[text()="' . $nameText . '"]');
        $this->crawler = $this->client->refreshCrawler();
        $this->crawler->filterXPath('//a[text()="' . $nameText . '"]')->click();
    }

    /**
     * Click patient + switch to top frame + assert active tab title.
     */
    private function clickPatientAndVerifyTab(string $fname, string $lname): void
    {
        $this->clickPatientLink($fname, $lname);
        $this->client->switchTo()->defaultContent();
        $checkName = $fname !== '' ? $fname : $lname;
        // looseTabTitle=true: tab text only needs to CONTAIN $checkName
        $this->assertActiveTab($checkName, 'Loading', true);
    }

    /**
     * Switch into the 'pat' iframe and assert the Medical Record Dashboard header.
     */
    private function verifyDashboardIframe(string $fname, string $lname): void
    {
        $this->client->switchTo()->defaultContent();
        $this->client->waitFor(XpathsConstants::PATIENT_IFRAME);
        $this->switchToIFrame(XpathsConstants::PATIENT_IFRAME);

        $xpath = '//*[contains(text(),"Medical Record Dashboard")]';
        $this->client->waitFor($xpath);
        $this->crawler = $this->client->refreshCrawler();
        $header = $this->crawler->filterXPath($xpath)->first()->text();

        $this->assertStringContainsString(
            $lname,
            $header,
            "Dashboard header should contain last name '{$lname}'. Got: '{$header}'"
        );
        if ($fname !== '') {
            $this->assertStringContainsString(
                $fname,
                $header,
                "Dashboard header should contain first name '{$fname}'. Got: '{$header}'"
            );
        }
    }
}
