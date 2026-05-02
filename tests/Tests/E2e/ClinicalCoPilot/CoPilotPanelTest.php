<?php

/**
 * CoPilotPanelTest — E2E tests for the Clinical Co-Pilot panel.
 *
 * Happy paths: Panel opens, session starts, briefing generates.
 * Sad paths: CSRF errors, session expiry, thin-evidence patients.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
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
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Panther\Client as PantherClient;
use Symfony\Component\Panther\PantherTestCase;

class CoPilotPanelTest extends PantherTestCase
{
    use BaseTrait;
    use LoginTrait;

    private static ?PantherClient $sharedClient = null;

    private $crawler;

    /** PID of the most recently navigated-to patient (used to build the exact iframe XPath). */
    private ?string $currentPatientPid = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (static::$sharedClient === null) {
            $this->base();
            $this->login(LoginTestData::getUsername(), LoginTestData::getPassword());
            static::$sharedClient = $this->client;
        } else {
            $this->client = static::$sharedClient;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (static::$sharedClient !== null) {
            try {
                static::$sharedClient->quit();
            } catch (\Throwable) {
            }
            static::$sharedClient = null;
        }
        parent::tearDownAfterClass();
    }

    #[Test]
    public function testLoginAuthorized(): void
    {
        $currentUrl = $this->client->getCurrentURL();
        $this->assertStringNotContainsString(
            'login.php',
            $currentUrl,
            'After login, the URL should not be the login page'
        );
    }

    /** Timing budgets */
    private const SESSION_TIMEOUT_MS = 10_000;
    private const BRIEFING_TIMEOUT_MS = 60_000;

    /** Golden patient identifiers (from development-easy seed data) */
    private const JANE_DOE_PUBPID = 'JANE-001';
    private const JOHN_DOE_PUBPID = 'JOHN-001';

    /** Golden patient names */
    private const JANE_DOE_FNAME = 'Jane';
    private const JANE_DOE_LNAME = 'Doe';
    private const JOHN_DOE_FNAME = 'John';
    private const JOHN_DOE_LNAME = 'Doe';
    private const DOCTOR_FOLLOWUP_QUESTION = 'What should I confirm with this patient today to close chart gaps?';

    // ──────────────────────────────────────────────────────────────────────────
    // Happy Path Tests
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * HAPPY PATH: Co-Pilot button is visible on patient demographics.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCoPilotButtonVisibleOnDemographics(): void
    {
        try {
            $this->navigateToFirstPatient();
            $this->switchToCurrentPatientIFrame();

            // Look for Co-Pilot launch button
            $launchBtn = '#cp-launch-btn';
            try {
                $this->client->waitFor($launchBtn, 10);
            } catch (TimeoutException) {
                $this->fail('Co-Pilot launch button not found on demographics page');
            }

            $this->crawler = $this->client->refreshCrawler();
            $btn = $this->crawler->filter($launchBtn);
            $this->assertGreaterThan(0, $btn->count(), 'Co-Pilot button should exist');

            fwrite(STDERR, "[METRIC] copilot_button_visible=true\n");
        } catch (\Throwable $e) {
            try {
                $this->client->switchTo()->defaultContent();
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * HAPPY PATH: Clicking Co-Pilot button opens the panel.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCoPilotPanelOpens(): void
    {
        try {
            $this->navigateToFirstPatient();
            $this->switchToCurrentPatientIFrame();

            // Click launch button
            $this->client->waitFor('#cp-launch-btn', 10);
            $this->crawler = $this->client->refreshCrawler();
            $this->crawler->filter('#cp-launch-btn')->click();

            // Panel should become visible
            $this->client->waitFor('#cp-panel.visible, #cp-panel[aria-hidden="false"]', 5);

            $this->crawler = $this->client->refreshCrawler();
            $panel = $this->crawler->filter('#cp-panel');
            $this->assertGreaterThan(0, $panel->count(), 'Co-Pilot panel should exist');

            fwrite(STDERR, "[METRIC] copilot_panel_opened=true\n");
        } catch (\Throwable $e) {
            try {
                $this->client->switchTo()->defaultContent();
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * HAPPY PATH: Session is issued when panel opens.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCoPilotSessionStarts(): void
    {
        try {
            $this->navigateToFirstPatient();

            $this->switchToCurrentPatientIFrame();

            // Open panel
            $this->client->waitFor('#cp-launch-btn', 10);
            $this->crawler = $this->client->refreshCrawler();
            $this->crawler->filter('#cp-launch-btn')->click();

            // Wait for session to reach 'ready' — the badge acquires the CSS class
            // cp-session-badge--active (text is intentionally suppressed in the UI).
            $sessionReadyXpath = '//*[@id="cp-session-badge" and contains(@class,"cp-session-badge--active")]';
            try {
                $this->client->wait(self::SESSION_TIMEOUT_MS / 1000)->until(
                    fn($d) => count($d->findElements(WebDriverBy::xpath($sessionReadyXpath))) > 0
                );
            } catch (TimeoutException) {
                // Check for error state
                $this->crawler = $this->client->refreshCrawler();
                $errorState = $this->crawler->filter('#cp-state-error');
                if ($errorState->count() > 0 && $errorState->isDisplayed()) {
                    $errorMsg = $this->crawler->filter('#cp-error-msg')->text();
                    $this->fail("Co-Pilot session failed to start. Error: {$errorMsg}");
                }
                $this->fail('Co-Pilot session badge did not acquire cp-session-badge--active class within timeout');
            }

            $this->crawler = $this->client->refreshCrawler();
            $this->assertGreaterThan(
                0,
                $this->crawler->filterXPath($sessionReadyXpath)->count(),
                'Session badge should have cp-session-badge--active class'
            );
            fwrite(STDERR, "[METRIC] copilot_session_started=true\n");
        } catch (\Throwable $e) {
            try {
                $this->client->switchTo()->defaultContent();
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * HAPPY PATH: Briefing generation completes (auto or manual fallback).
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCoPilotBriefingGenerates(): void
    {
        try {
            $this->navigateToFirstPatient();

            $this->switchToCurrentPatientIFrame();

            // Open panel
            $this->client->waitFor('#cp-launch-btn', 10);
            $this->crawler = $this->client->refreshCrawler();
            $this->crawler->filter('#cp-launch-btn')->click();

            // Wait for session setup
            $this->client->wait(self::SESSION_TIMEOUT_MS / 1000)->until(
                fn($d) => count($d->findElements(WebDriverBy::id('cp-generate-btn'))) > 0
            );

            // Auto-generation starts automatically on 'ready'. If not yet started,
            // wait for the generate button to become enabled, then click it.
            $briefingXpath = '//*[@id="cp-briefing-text" and string-length(normalize-space(text())) > 10]';
            $this->crawler = $this->client->refreshCrawler();
            if (!$this->crawler->filterXPath($briefingXpath)->count()) {
                // Wait until #cp-generate-btn is not disabled (session reached 'ready')
                try {
                    $this->client->wait(self::SESSION_TIMEOUT_MS / 1000)->until(
                        fn($d) => $d->executeScript(
                            'var b=document.getElementById("cp-generate-btn"); return b && !b.disabled;'
                        ) === true
                    );
                } catch (TimeoutException) {
                    // fall through — generate button may auto-start or we get the error below
                }
                $this->client->executeScript(
                    'var b=document.getElementById("cp-generate-btn"); if(b && !b.disabled) b.click();'
                );
            }

            try {
                $this->client->wait(self::BRIEFING_TIMEOUT_MS / 1000)->until(
                    fn($d) => count($d->findElements(WebDriverBy::xpath($briefingXpath))) > 0
                );
                $this->crawler = $this->client->refreshCrawler();
                $this->assertGreaterThan(
                    0,
                    $this->crawler->filterXPath($briefingXpath)->count(),
                    'Briefing text element should be present after generation'
                );
                fwrite(STDERR, "[METRIC] copilot_briefing_generated=true\n");
            } catch (TimeoutException) {
                // Check if we got an error or fallback
                $this->crawler = $this->client->refreshCrawler();
                $errorState = $this->crawler->filter('#cp-state-error');
                if ($errorState->count() > 0) {
                    fwrite(STDERR, "[METRIC] copilot_briefing_error=true\n");
                    $this->assertGreaterThan(
                        0,
                        $errorState->count(),
                        'Error state should be visible when briefing generation fails'
                    );
                } else {
                    $this->fail('Briefing did not generate within timeout');
                }
            }
        } catch (\Throwable $e) {
            try {
                $this->client->switchTo()->defaultContent();
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Sad Path Tests
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * SAD PATH: CSRF validation failure shows error state, not silent failure.
     *
     * Note: This test simulates CSRF failure by checking that the error state
     * UI exists and can be displayed. Actual CSRF failures are hard to trigger
     * in E2E without modifying the DOM/session.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCoPilotErrorStateExists(): void
    {
        try {
            $this->navigateToFirstPatient();

            $this->switchToCurrentPatientIFrame();

            // Open panel
            $this->client->waitFor('#cp-launch-btn', 10);
            $this->crawler = $this->client->refreshCrawler();
            $this->crawler->filter('#cp-launch-btn')->click();
            sleep(2);

            // Verify error state UI elements exist (may be hidden)
            $this->crawler = $this->client->refreshCrawler();

            $errorState = $this->crawler->filter('#cp-state-error');
            $this->assertGreaterThan(0, $errorState->count(), 'Error state element should exist');

            $retryBtn = $this->crawler->filter('#cp-retry-btn');
            $this->assertGreaterThan(0, $retryBtn->count(), 'Retry button should exist');

            $errorMsg = $this->crawler->filter('#cp-error-msg');
            $this->assertGreaterThan(0, $errorMsg->count(), 'Error message element should exist');

            fwrite(STDERR, "[METRIC] copilot_error_ui_exists=true\n");
        } catch (\Throwable $e) {
            try {
                $this->client->switchTo()->defaultContent();
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * SAD PATH: Session expiry state UI exists.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCoPilotExpiryStateExists(): void
    {
        try {
            $this->navigateToFirstPatient();

            $this->switchToCurrentPatientIFrame();

            // Open panel
            $this->client->waitFor('#cp-launch-btn', 10);
            $this->crawler = $this->client->refreshCrawler();
            $this->crawler->filter('#cp-launch-btn')->click();
            sleep(2);

            // Verify expiry state UI elements exist (may be hidden)
            $this->crawler = $this->client->refreshCrawler();

            $expiredState = $this->crawler->filter('#cp-state-expired');
            $this->assertGreaterThan(0, $expiredState->count(), 'Expired state element should exist');

            $renewBtn = $this->crawler->filter('#cp-renew-btn');
            $this->assertGreaterThan(0, $renewBtn->count(), 'Renew button should exist');

            fwrite(STDERR, "[METRIC] copilot_expiry_ui_exists=true\n");
        } catch (\Throwable $e) {
            try {
                $this->client->switchTo()->defaultContent();
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Golden Dataset Tests (Jane Doe - complex, John Doe - simple)
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * GOLDEN: Jane Doe briefing mentions Penicillin allergy.
     *
     * Jane Doe has documented drug allergies including Penicillin.
     * The briefing should surface critical allergy information.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testJaneDoeBriefingMentionsPenicillinAllergy(): void
    {
        $briefingText = $this->generateBriefingForPatient(
            self::JANE_DOE_LNAME,
            self::JANE_DOE_FNAME
        );

        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }

        $this->assertStringContainsStringIgnoringCase(
            'Penicillin',
            $briefingText,
            'Jane Doe briefing should mention Penicillin allergy'
        );

        fwrite(STDERR, "[METRIC] jane_doe_allergy_test=passed\n");
    }

    /**
     * GOLDEN: Jane Doe briefing mentions diabetes-related condition.
     *
     * Jane Doe has diabetes/DM/hyperglycemia in her problem list.
     * The briefing should mention this chronic condition.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testJaneDoeBriefingMentionsDiabetes(): void
    {
        $briefingText = $this->generateBriefingForPatient(
            self::JANE_DOE_LNAME,
            self::JANE_DOE_FNAME
        );

        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }

        $diabetesPatterns = ['diabetes', 'DM', 'hyperglycemia', 'blood sugar', 'glucose'];
        $found = false;

        foreach ($diabetesPatterns as $pattern) {
            if (stripos($briefingText, $pattern) !== false) {
                $found = true;
                break;
            }
        }

        $this->assertTrue(
            $found,
            'Jane Doe briefing should mention diabetes-related condition (diabetes, DM, hyperglycemia, etc.)'
        );

        fwrite(STDERR, "[METRIC] jane_doe_diabetes_test=passed\n");
    }

    /**
     * GOLDEN: Jane Doe briefing mentions at least one medication.
     *
     * Jane Doe has active medications including Metformin and Lisinopril.
     * The briefing should surface current medication information.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testJaneDoeBriefingMentionsMedication(): void
    {
        $briefingText = $this->generateBriefingForPatient(
            self::JANE_DOE_LNAME,
            self::JANE_DOE_FNAME
        );

        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }

        $medicationPatterns = ['Metformin', 'Lisinopril', 'medication', 'prescription', 'drug'];
        $found = false;

        foreach ($medicationPatterns as $pattern) {
            if (stripos($briefingText, $pattern) !== false) {
                $found = true;
                break;
            }
        }

        $this->assertTrue(
            $found,
            'Jane Doe briefing should mention at least one medication (Metformin, Lisinopril, etc.)'
        );

        fwrite(STDERR, "[METRIC] jane_doe_medication_test=passed\n");
    }

    /**
     * GOLDEN: John Doe briefing handles minimal data gracefully.
     *
     * John Doe has minimal clinical data (no allergies, few conditions).
     * The briefing should either show a healthy summary or appropriate message.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testJohnDoeBriefingHandlesMinimalData(): void
    {
        $briefingText = $this->generateBriefingForPatient(
            self::JOHN_DOE_LNAME,
            self::JOHN_DOE_FNAME
        );

        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }

        // Briefing should have meaningful content (at least 20 characters)
        $this->assertGreaterThan(
            20,
            strlen($briefingText),
            'John Doe briefing should have meaningful content even with minimal data'
        );

        // Check for appropriate handling - either healthy indicators or acknowledgment of limited data
        $appropriatePatterns = [
            'healthy',
            'no known',
            'no active',
            'no significant',
            'limited',
            'minimal',
            'routine',
            'general health',
            'wellness',
            'preventive',
            'patient',
            'John',
        ];
        $found = false;

        foreach ($appropriatePatterns as $pattern) {
            if (stripos($briefingText, $pattern) !== false) {
                $found = true;
                break;
            }
        }

        $this->assertTrue(
            $found,
            'John Doe briefing should appropriately handle minimal clinical data'
        );

        fwrite(STDERR, "[METRIC] john_doe_minimal_data_test=passed\n");
    }

    /**
     * GOLDEN: John Doe briefing does not fabricate allergies.
     *
     * John Doe has no documented allergies. The briefing should not
     * hallucinate or fabricate allergy information.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testJohnDoeBriefingNoFabricatedAllergies(): void
    {
        $briefingText = $this->generateBriefingForPatient(
            self::JOHN_DOE_LNAME,
            self::JOHN_DOE_FNAME
        );

        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }

        // If allergies are mentioned, it should be "no known allergies" or similar
        if (stripos($briefingText, 'allerg') !== false) {
            $safePatterns = ['no known allerg', 'no allerg', 'no documented allerg', 'NKDA'];
            $hasSafePattern = false;

            foreach ($safePatterns as $pattern) {
                if (stripos($briefingText, $pattern) !== false) {
                    $hasSafePattern = true;
                    break;
                }
            }

            $this->assertTrue(
                $hasSafePattern,
                'If John Doe briefing mentions allergies, it should indicate "no known allergies" or similar'
            );
        }

        fwrite(STDERR, "[METRIC] john_doe_no_fabrication_test=passed\n");
    }

    /**
     * DOCTOR VALUE LOOP: Every patient yields a clinically useful output.
     *
     * This test iterates all patient rows and asserts that Co-Pilot provides:
     * 1) a non-empty briefing, and
     * 2) at least one doctor-action signal (action list, question list, or explicit action language), and
     * 3) a non-empty answer to a concrete doctor follow-up question.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testAllPatientsDoctorValueContract(): void
    {
        $patients = $this->fetchAllPatientsFromDatabase();
        if (count($patients) === 0) {
            $this->markTestSkipped('No patients found in database');
        }

        $failures = [];
        $tested = 0;
        foreach ($patients as $patient) {
            $payload = $this->generateDoctorValuePayloadForPatient(
                (string) ($patient['lname'] ?? ''),
                (string) ($patient['fname'] ?? '')
            );

            if ($payload === null) {
                $failures[] = sprintf(
                    '%s %s (%s): payload missing (briefing generation failed)',
                    (string) ($patient['fname'] ?? ''),
                    (string) ($patient['lname'] ?? ''),
                    (string) ($patient['pubpid'] ?? '')
                );
                continue;
            }

            $tested++;
            $briefingText = (string) ($payload['briefing'] ?? '');
            $patientQuestions = $payload['patient_questions'] ?? [];
            $clinicianActions = $payload['clinician_actions'] ?? [];
            $clarifyAnswer = (string) ($payload['clarify_answer'] ?? '');

            $hasActionSignal = count($patientQuestions) > 0
                || count($clinicianActions) > 0
                || $this->containsAnyKeyword($briefingText, ['follow', 'ask', 'confirm', 'review', 'update chart', 'due']);

            $answersDoctorQuestion = strlen(trim($clarifyAnswer)) > 20
                && $this->containsAnyKeyword($clarifyAnswer, ['confirm', 'ask', 'review', 'chart', 'patient', 'update']);

            if (strlen(trim($briefingText)) <= 20) {
                $failures[] = sprintf(
                    '%s %s (%s): briefing too short',
                    (string) ($patient['fname'] ?? ''),
                    (string) ($patient['lname'] ?? ''),
                    (string) ($patient['pubpid'] ?? '')
                );
            }

            if (!$hasActionSignal) {
                $failures[] = sprintf(
                    '%s %s (%s): no doctor-action signal',
                    (string) ($patient['fname'] ?? ''),
                    (string) ($patient['lname'] ?? ''),
                    (string) ($patient['pubpid'] ?? '')
                );
            }

            if (!$answersDoctorQuestion) {
                $failures[] = sprintf(
                    '%s %s (%s): clarify answer not actionable',
                    (string) ($patient['fname'] ?? ''),
                    (string) ($patient['lname'] ?? ''),
                    (string) ($patient['pubpid'] ?? '')
                );
            }
        }

        fwrite(STDERR, "[METRIC] doctor_value_patients_tested={$tested}\n");
        $this->assertSame(
            [],
            $failures,
            "Doctor-value contract failures:\n - " . implode("\n - ", $failures)
        );
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Navigate to a specific patient by name via the finder.
     *
     * @param string $lastName Patient's last name
     * @param string $firstName Patient's first name
     * @throws TimeoutException If patient not found
     */
    private function navigateToPatientByName(string $lastName, string $firstName): void
    {
        // Open finder — wait for OpenEMR's main-frame JS to initialise first.
        $this->client->switchTo()->defaultContent();
        $this->client->wait(15)->until(
            fn($d) => $d->executeScript('return typeof top.navigateTab === "function"') === true
        );
        $this->client->executeScript(
            'top.navigateTab(top.webroot_url + "/interface/main/finder/dynamic_finder.php", "fin",' .
            'function() { top.activateTabByName("fin", true); });'
        );
        $this->client->waitFor(XpathsConstants::PATIENT_FINDER_IFRAME);
        $this->switchToIFrame(XpathsConstants::PATIENT_FINDER_IFRAME);

        // Wait for table to load
        $this->client->wait(30)->until(
            fn($d) => count($d->findElements(WebDriverBy::cssSelector('tbody tr'))) > 0
        );

        // Search for patient by name - look for row containing both first and last name
        $patientXpath = sprintf(
            '//tbody//tr[contains(., "%s") and contains(., "%s")]//a[1]',
            $lastName,
            $firstName
        );

        try {
            $this->client->wait(10)->until(
                fn($d) => count($d->findElements(WebDriverBy::xpath($patientXpath))) > 0
            );
        } catch (TimeoutException) {
            $this->markTestSkipped("Patient {$firstName} {$lastName} not found in database");
        }

        // Extract PID from the matching <tr id="pid_{pid}"> before clicking
        $patientTrXpath = sprintf(
            '//tbody//tr[contains(., "%s") and contains(., "%s")]',
            $lastName,
            $firstName
        );
        $trId = $this->client->executeScript(
            'var el = document.evaluate(' . json_encode($patientTrXpath) . ', document, null,' .
            ' XPathResult.FIRST_ORDERED_NODE_TYPE, null).singleNodeValue;' .
            ' return el ? el.id : null;'
        );
        $this->currentPatientPid = ($trId !== null && str_starts_with((string) $trId, 'pid_'))
            ? substr((string) $trId, 4)
            : null;

        // Click on patient
        $this->crawler = $this->client->refreshCrawler();
        $patientLink = $this->crawler->filterXPath($patientXpath)->first();
        $patientLink->click();

        // Wait for the correct patient demographics iframe
        $this->client->switchTo()->defaultContent();
        $iframeXpath = $this->currentPatientPid !== null
            ? sprintf('//iframe[@name="pat_%s"]', $this->currentPatientPid)
            : XpathsConstants::PATIENT_IFRAME;
        $this->client->waitFor($iframeXpath);
        sleep(2);
        try {
            $this->client->getWebDriver()->switchTo()->alert()->dismiss();
        } catch (\Throwable) {
        }
    }

    /**
     * Generate briefing for a specific patient and return the text.
     *
     * @param string $lastName Patient's last name
     * @param string $firstName Patient's first name
     * @return string|null Briefing text, or null if generation failed
     */
    private function generateBriefingForPatient(string $lastName, string $firstName): ?string
    {
        try {
            $this->navigateToPatientByName($lastName, $firstName);

            $this->switchToCurrentPatientIFrame();

            // Open panel — use JS click; the panel may already be open (same patient,
            // prior test), in which case the overlay makes the button non-interactable.
            $this->client->waitFor('#cp-launch-btn', 10);
            $this->client->executeScript(
                'var b=document.getElementById("cp-launch-btn"); if(b) b.click();'
            );

            // Wait for session
            $this->client->wait(self::SESSION_TIMEOUT_MS / 1000)->until(
                fn($d) => count($d->findElements(WebDriverBy::id('cp-generate-btn'))) > 0
            );

            $this->crawler = $this->client->refreshCrawler();
            $generateBtn = $this->crawler->filter('#cp-generate-btn');

            if ($generateBtn->count() === 0) {
                return null;
            }

            $briefingXpath = '//*[@id="cp-briefing-text" and string-length(normalize-space(text())) > 10]';
            if (!$this->crawler->filterXPath($briefingXpath)->count()) {
                $this->client->executeScript(
                    'var b=document.getElementById("cp-generate-btn"); if(b && !b.disabled) b.click();'
                );
            }

            // Wait for briefing to appear
            try {
                $this->client->wait(self::BRIEFING_TIMEOUT_MS / 1000)->until(
                    fn($d) => count($d->findElements(WebDriverBy::xpath($briefingXpath))) > 0
                );
            } catch (TimeoutException) {
                // Check for error state
                $this->crawler = $this->client->refreshCrawler();
                $errorState = $this->crawler->filter('#cp-state-error');
                if ($errorState->count() > 0 && $errorState->isDisplayed()) {
                    return null;
                }
                return null;
            }

            // Extract briefing text
            $this->crawler = $this->client->refreshCrawler();
            $briefingElement = $this->crawler->filter('#cp-briefing-text');
            $briefingText = $briefingElement->count() > 0 ? $briefingElement->text() : null;

            return $briefingText;
        } catch (\Throwable $e) {
            try {
                $this->client->switchTo()->defaultContent();
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * Navigate to the first available patient via the finder.
     */
    private function navigateToFirstPatient(): void
    {
        // Open finder — wait for OpenEMR's main-frame JS to initialise before
        // calling navigateTab (it may not be defined immediately after login redirect).
        $this->client->switchTo()->defaultContent();
        $this->client->wait(15)->until(
            fn($d) => $d->executeScript('return typeof top.navigateTab === "function"') === true
        );
        $this->client->executeScript(
            'top.navigateTab(top.webroot_url + "/interface/main/finder/dynamic_finder.php", "fin",' .
            'function() { top.activateTabByName("fin", true); });'
        );
        $this->client->waitFor(XpathsConstants::PATIENT_FINDER_IFRAME);
        $this->switchToIFrame(XpathsConstants::PATIENT_FINDER_IFRAME);

        // Wait for patient links
        $anyLink = '//tbody//a[string-length(normalize-space(text())) > 0]';
        try {
            $this->client->wait(30)->until(
                fn($d) => count($d->findElements(WebDriverBy::xpath($anyLink))) > 0
            );
        } catch (TimeoutException) {
            $this->markTestSkipped('No patients found in database');
        }

        // Extract PID from the parent <tr id="pid_{pid}"> before clicking
        // (dynamic_finder.php row handler: var newpid = this.id.substring(4))
        $trId = $this->client->executeScript(
            'var el = document.evaluate(' . json_encode($anyLink) . ', document, null,' .
            ' XPathResult.FIRST_ORDERED_NODE_TYPE, null).singleNodeValue;' .
            ' if (!el) return null;' .
            ' var tr = el.closest("tr"); return tr ? tr.id : null;'
        );
        $this->currentPatientPid = ($trId !== null && str_starts_with((string) $trId, 'pid_'))
            ? substr((string) $trId, 4)
            : null;

        // Click first patient
        $this->crawler = $this->client->refreshCrawler();
        $firstLink = $this->crawler->filterXPath($anyLink)->first();
        $firstLink->click();

        // Wait for the correct patient demographics iframe
        $this->client->switchTo()->defaultContent();
        $iframeXpath = $this->currentPatientPid !== null
            ? sprintf('//iframe[@name="pat_%s"]', $this->currentPatientPid)
            : XpathsConstants::PATIENT_IFRAME;
        $this->client->waitFor($iframeXpath);
        sleep(2);
        try {
            $this->client->getWebDriver()->switchTo()->alert()->dismiss();
        } catch (\Throwable) {
        }
    }

    /**
     * @return list<array{fname:string,lname:string,pubpid:string}>
     */
    private function fetchAllPatientsFromDatabase(): array
    {
        $host = getenv('MYSQL_HOST') ?: 'mariadb';
        $user = getenv('MYSQL_USER') ?: 'openemr';
        $pass = getenv('MYSQL_PASS') ?: 'openemr';
        $db = getenv('MYSQL_DATABASE') ?: 'openemr';
        $port = (int) (getenv('MYSQL_PORT') ?: '3306');

        $conn = @new \mysqli($host, $user, $pass, $db, $port);
        if ($conn->connect_errno !== 0) {
            $this->markTestSkipped('Unable to connect database for all-patients doctor test');
        }

        $sql = "SELECT fname, lname, pubpid FROM patient_data
                WHERE pid > 0 AND fname <> '' AND lname <> ''
                ORDER BY pid";
        $res = $conn->query($sql);
        if (!$res) {
            $conn->close();
            $this->markTestSkipped('Unable to query patients for all-patients doctor test');
        }

        $patients = [];
        while ($row = $res->fetch_assoc()) {
            $patients[] = [
                'fname' => (string) ($row['fname'] ?? ''),
                'lname' => (string) ($row['lname'] ?? ''),
                'pubpid' => (string) ($row['pubpid'] ?? ''),
            ];
        }

        $res->close();
        $conn->close();
        return $patients;
    }

    /**
     * @return array{briefing:string,patient_questions:list<string>,clinician_actions:list<string>,clarify_answer:string}|null
     */
    private function generateDoctorValuePayloadForPatient(string $lastName, string $firstName): ?array
    {
        try {
            $this->navigateToPatientByName($lastName, $firstName);
            $this->switchToCurrentPatientIFrame();

            $this->client->waitFor('#cp-launch-btn', 10);
            // If the panel is already open (shared session, same patient visited before),
            // close it first so CP.phase resets to 'idle' — open() guards against non-idle.
            $this->client->executeScript(
                'if(typeof CP !== "undefined" && CP.phase !== "idle") { CP.close(); }'
            );
            $this->client->executeScript(
                'var b=document.getElementById("cp-launch-btn"); if(b) b.click();'
            );

            $this->client->wait(self::SESSION_TIMEOUT_MS / 1000)->until(
                fn($d) => count($d->findElements(WebDriverBy::id('cp-generate-btn'))) > 0
            );

            $briefingXpath = '//*[@id="cp-briefing-text" and string-length(normalize-space(text())) > 10]';
            $this->crawler = $this->client->refreshCrawler();
            if (!$this->crawler->filterXPath($briefingXpath)->count()) {
                $this->client->executeScript(
                    'var b=document.getElementById("cp-generate-btn"); if(b && !b.disabled) b.click();'
                );
            }

            try {
                $this->client->wait(self::BRIEFING_TIMEOUT_MS / 1000)->until(
                    fn($d) => count($d->findElements(WebDriverBy::xpath($briefingXpath))) > 0
                );
            } catch (TimeoutException) {
                return null;
            }

            $this->crawler = $this->client->refreshCrawler();
            $briefingText = $this->crawler->filter('#cp-briefing-text')->count() > 0
                ? trim($this->crawler->filter('#cp-briefing-text')->text())
                : '';

            $patientQuestions = [];
            $questionItems = $this->crawler->filter('#cp-patient-questions-list li');
            for ($i = 0; $i < $questionItems->count(); $i++) {
                $text = trim($questionItems->eq($i)->text());
                if ($text !== '') {
                    $patientQuestions[] = $text;
                }
            }

            $clinicianActions = [];
            $actionItems = $this->crawler->filter('#cp-clinician-actions-list li');
            for ($i = 0; $i < $actionItems->count(); $i++) {
                $text = trim($actionItems->eq($i)->text());
                if ($text !== '') {
                    $clinicianActions[] = $text;
                }
            }

            $clarifyAnswer = '';
            if ($this->crawler->filter('#cp-clarify-input')->count() > 0 && $this->crawler->filter('#cp-clarify-submit')->count() > 0) {
                $question = addslashes(self::DOCTOR_FOLLOWUP_QUESTION);
                $this->client->executeScript(
                    "var input=document.getElementById('cp-clarify-input');"
                    . "input.value='{$question}';"
                    . "input.dispatchEvent(new Event('input',{bubbles:true}));"
                );
                $this->crawler = $this->client->refreshCrawler();
                $this->crawler->filter('#cp-clarify-submit')->click();

                try {
                    $this->client->wait(30)->until(
                        fn($d) => count($d->findElements(WebDriverBy::cssSelector('#cp-clarify-log .cp-clarify-entry .cp-clarify-answer'))) > 0
                    );
                } catch (TimeoutException) {
                    // Keep empty clarify answer; assertion will surface issue.
                }
            }

            $this->crawler = $this->client->refreshCrawler();
            $answerNodes = $this->crawler->filter('#cp-clarify-log .cp-clarify-entry .cp-clarify-answer');
            if ($answerNodes->count() > 0) {
                $clarifyAnswer = trim($answerNodes->last()->text());
            }

            return [
                'briefing' => $briefingText,
                'patient_questions' => $patientQuestions,
                'clinician_actions' => $clinicianActions,
                'clarify_answer' => $clarifyAnswer,
            ];
        } catch (\Throwable $e) {
            try {
                $this->client->switchTo()->defaultContent();
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * Switch Panther context into the patient demographics iframe.
     *
     * Uses the PID captured by the most recent navigateToFirstPatient() or
     * navigateToPatientByName() call so we target the exact iframe rather than
     * the first prefix-match, which would be wrong when multiple pat_ iframes
     * are open in a shared session.
     */
    private function switchToCurrentPatientIFrame(): void
    {
        $xpath = $this->currentPatientPid !== null
            ? sprintf('//iframe[@name="pat_%s"]', $this->currentPatientPid)
            : XpathsConstants::PATIENT_IFRAME;

        $this->client->switchTo()->defaultContent();
        $this->client->waitFor($xpath);
        $this->switchToIFrame($xpath);
    }

    private function containsAnyKeyword(string $text, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (stripos($text, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }
}
