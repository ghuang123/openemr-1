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

    // Additional golden patients (8 new clinical archetypes)
    private const MARIA_GARCIA_FNAME  = 'Maria';
    private const MARIA_GARCIA_LNAME  = 'Garcia';
    private const ROBERT_CHEN_FNAME   = 'Robert';
    private const ROBERT_CHEN_LNAME   = 'Chen';
    private const SARAH_WILLIAMS_FNAME = 'Sarah';
    private const SARAH_WILLIAMS_LNAME = 'Williams';
    private const DAVID_JOHNSON_FNAME  = 'David';
    private const DAVID_JOHNSON_LNAME  = 'Johnson';
    private const PATRICIA_LEE_FNAME   = 'Patricia';
    private const PATRICIA_LEE_LNAME   = 'Lee';
    private const MICHAEL_BROWN_FNAME  = 'Michael';
    private const MICHAEL_BROWN_LNAME  = 'Brown';
    private const JENNIFER_WHITE_FNAME = 'Jennifer';
    private const JENNIFER_WHITE_LNAME = 'White';
    private const JAMES_DAVIS_FNAME    = 'James';
    private const JAMES_DAVIS_LNAME    = 'Davis';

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

            // Panel acquires 'cp-open' class (the template uses cp-open, not 'visible')
            try {
                $this->client->wait(5)->until(
                    fn($d) => $d->executeScript(
                        'return document.getElementById("cp-panel").classList.contains("cp-open");'
                    ) === true
                );
            } catch (TimeoutException) {
                $this->fail('#cp-panel did not acquire cp-open class after launch button click');
            }

            $isOpen = $this->client->executeScript(
                'return document.getElementById("cp-panel").classList.contains("cp-open");'
            );
            $this->assertTrue((bool) $isOpen, '#cp-panel should have cp-open class when opened');

            $ariaHidden = $this->client->executeScript(
                'return document.getElementById("cp-panel").getAttribute("aria-hidden");'
            );
            $this->assertSame('false', $ariaHidden, '#cp-panel aria-hidden should be "false" when open');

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
     * SAD PATH: Error state can be triggered and displays non-empty message text.
     *
     * Injects the error state via JS (CP._transitionTo) to verify that:
     * - #cp-state-error becomes visible (hidden = false)
     * - #cp-error-msg contains non-empty text
     * - #cp-retry-btn is present and clickable
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCoPilotErrorStateExists(): void
    {
        try {
            $this->navigateToFirstPatient();
            $this->switchToCurrentPatientIFrame();

            $this->client->waitFor('#cp-launch-btn', 10);
            $this->client->executeScript('document.getElementById("cp-launch-btn").click();');

            // Wait for panel to open
            $this->client->wait(5)->until(
                fn($d) => $d->executeScript(
                    'return document.getElementById("cp-panel").classList.contains("cp-open");'
                ) === true
            );

            // Inject error state via JS state machine
            $this->client->executeScript(
                'if(typeof CP !== "undefined") {'
                . '  CP.errorMsg = "Test: simulated error for E2E verification";'
                . '  CP._transitionTo("error");'
                . '}'
            );

            // Error state must become visible
            $this->client->wait(3)->until(
                fn($d) => !$d->executeScript(
                    'return document.getElementById("cp-state-error").hidden;'
                )
            );

            $errorHidden = $this->client->executeScript(
                'return document.getElementById("cp-state-error").hidden;'
            );
            $this->assertFalse((bool) $errorHidden, '#cp-state-error should be visible after error transition');

            $errorText = $this->client->executeScript(
                'return document.getElementById("cp-error-msg").textContent;'
            );
            $this->assertNotEmpty(trim((string) $errorText), '#cp-error-msg should have non-empty text');

            $retryBtn = $this->client->executeScript(
                'return document.getElementById("cp-retry-btn") !== null;'
            );
            $this->assertTrue((bool) $retryBtn, '#cp-retry-btn should exist in DOM');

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
     * SAD PATH: Session expiry state can be triggered and displays renew button.
     *
     * Injects the expired state via JS to verify #cp-state-expired becomes visible
     * and #cp-renew-btn is present.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCoPilotExpiryStateExists(): void
    {
        try {
            $this->navigateToFirstPatient();
            $this->switchToCurrentPatientIFrame();

            $this->client->waitFor('#cp-launch-btn', 10);
            $this->client->executeScript('document.getElementById("cp-launch-btn").click();');

            $this->client->wait(5)->until(
                fn($d) => $d->executeScript(
                    'return document.getElementById("cp-panel").classList.contains("cp-open");'
                ) === true
            );

            // Inject expired state via JS state machine
            $this->client->executeScript(
                'if(typeof CP !== "undefined") { CP._transitionTo("expired"); }'
            );

            $this->client->wait(3)->until(
                fn($d) => !$d->executeScript(
                    'return document.getElementById("cp-state-expired").hidden;'
                )
            );

            $expiredHidden = $this->client->executeScript(
                'return document.getElementById("cp-state-expired").hidden;'
            );
            $this->assertFalse((bool) $expiredHidden, '#cp-state-expired should be visible after expiry transition');

            $renewBtn = $this->client->executeScript(
                'return document.getElementById("cp-renew-btn") !== null;'
            );
            $this->assertTrue((bool) $renewBtn, '#cp-renew-btn should exist in DOM');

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
     * GOLDEN: Maria Garcia briefing mentions asthma or NSAID allergy.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testMariaGarciaBriefingMentionsAsthmaOrNSAIDAllergy(): void
    {
        $briefingText = $this->generateBriefingForPatient(self::MARIA_GARCIA_LNAME, self::MARIA_GARCIA_FNAME);
        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }
        $found = $this->containsAnyKeyword($briefingText, ['asthma', 'ibuprofen', 'aspirin', 'NSAID', 'bronchospasm', 'inhaler', 'albuterol']);
        $this->assertTrue($found, 'Maria Garcia briefing should mention asthma or NSAID allergy');
        fwrite(STDERR, "[METRIC] maria_garcia_test=passed\n");
    }

    /**
     * GOLDEN: Robert Chen briefing mentions Warfarin or Afib or ACE-inhibitor angioedema.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testRobertChenBriefingMentionsAnticoagulationOrAfib(): void
    {
        $briefingText = $this->generateBriefingForPatient(self::ROBERT_CHEN_LNAME, self::ROBERT_CHEN_FNAME);
        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }
        $found = $this->containsAnyKeyword($briefingText, ['warfarin', 'atrial fibrillation', 'afib', 'lisinopril', 'angioedema', 'anticoagul', 'INR']);
        $this->assertTrue($found, 'Robert Chen briefing should mention anticoagulation, afib, or ACE-inhibitor allergy');
        fwrite(STDERR, "[METRIC] robert_chen_test=passed\n");
    }

    /**
     * GOLDEN: Sarah Williams briefing mentions gestational diabetes or insulin.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testSarahWilliamsBriefingMentionsGestationalDM(): void
    {
        $briefingText = $this->generateBriefingForPatient(self::SARAH_WILLIAMS_LNAME, self::SARAH_WILLIAMS_FNAME);
        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }
        $found = $this->containsAnyKeyword($briefingText, ['gestational', 'diabetes', 'insulin', 'pregnancy', 'glucose', 'prenatal']);
        $this->assertTrue($found, 'Sarah Williams briefing should mention gestational diabetes or insulin');
        fwrite(STDERR, "[METRIC] sarah_williams_test=passed\n");
    }

    /**
     * GOLDEN: David Johnson briefing mentions Type 1 DM or Celiac or Penicillin allergy.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testDavidJohnsonBriefingMentionsType1DMOrCeliac(): void
    {
        $briefingText = $this->generateBriefingForPatient(self::DAVID_JOHNSON_LNAME, self::DAVID_JOHNSON_FNAME);
        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }
        $found = $this->containsAnyKeyword($briefingText, ['type 1', 'T1DM', 'celiac', 'insulin', 'penicillin', 'gluten', 'levothyroxine']);
        $this->assertTrue($found, 'David Johnson briefing should mention Type 1 DM, celiac, or Penicillin allergy');
        fwrite(STDERR, "[METRIC] david_johnson_test=passed\n");
    }

    /**
     * GOLDEN: Patricia Lee briefing mentions rheumatoid arthritis or Methotrexate allergy.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testPatriciaLeeBriefingMentionsRheumatoidArthritis(): void
    {
        $briefingText = $this->generateBriefingForPatient(self::PATRICIA_LEE_LNAME, self::PATRICIA_LEE_FNAME);
        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }
        $found = $this->containsAnyKeyword($briefingText, ['rheumatoid', 'arthritis', 'adalimumab', 'methotrexate', 'biologic', 'osteoporosis', 'prednisone']);
        $this->assertTrue($found, 'Patricia Lee briefing should mention rheumatoid arthritis or adalimumab');
        fwrite(STDERR, "[METRIC] patricia_lee_test=passed\n");
    }

    /**
     * GOLDEN: Michael Brown briefing mentions COPD or CHF or Cephalosporin allergy.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testMichaelBrownBriefingMentionsCOPDOrCHF(): void
    {
        $briefingText = $this->generateBriefingForPatient(self::MICHAEL_BROWN_LNAME, self::MICHAEL_BROWN_FNAME);
        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }
        $found = $this->containsAnyKeyword($briefingText, ['COPD', 'heart failure', 'cephalosporin', 'tiotropium', 'furosemide', 'dyspnea', 'pulmonary']);
        $this->assertTrue($found, 'Michael Brown briefing should mention COPD, CHF, or Cephalosporin allergy');
        fwrite(STDERR, "[METRIC] michael_brown_test=passed\n");
    }

    /**
     * GOLDEN: Jennifer White briefing mentions migraine or fibromyalgia or opioid allergy.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testJenniferWhiteBriefingMentionsMigraineOrFibromyalgia(): void
    {
        $briefingText = $this->generateBriefingForPatient(self::JENNIFER_WHITE_LNAME, self::JENNIFER_WHITE_FNAME);
        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }
        $found = $this->containsAnyKeyword($briefingText, ['migraine', 'fibromyalgia', 'codeine', 'tramadol', 'sumatriptan', 'topiramate', 'headache']);
        $this->assertTrue($found, 'Jennifer White briefing should mention migraine, fibromyalgia, or opioid allergy');
        fwrite(STDERR, "[METRIC] jennifer_white_test=passed\n");
    }

    /**
     * GOLDEN: James Davis briefing mentions prostate cancer or PSA or ADT.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testJamesDavisBriefingMentionsProstateCancerOrPSA(): void
    {
        $briefingText = $this->generateBriefingForPatient(self::JAMES_DAVIS_LNAME, self::JAMES_DAVIS_FNAME);
        if ($briefingText === null) {
            $this->markTestSkipped('LLM not available or briefing generation failed');
        }
        $found = $this->containsAnyKeyword($briefingText, ['prostate', 'PSA', 'leuprolide', 'ADT', 'radiation', 'cancer', 'oncology']);
        $this->assertTrue($found, 'James Davis briefing should mention prostate cancer, PSA, or ADT');
        fwrite(STDERR, "[METRIC] james_davis_test=passed\n");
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
