<?php

/**
 * CoPilotSourcesPanelTest — E2E tests for the V8c sources sub-panel.
 *
 * Verifies the new sources sub-panel renders below the W1 briefing prose with
 * the expected state-driven UI (LOADING / EMPTY / HAS_NEW / HAS_RETRIEVED /
 * MIXED / ERROR), exposes the data attributes V8i hooks into, and does NOT
 * break the W1 briefing path.
 *
 * Strategy: tests run in stub mode (window.__COPILOT_TEST_STUB__ + injected
 * window.__COPILOT_SOURCES_STUB__). After V8a/V8b merge, a follow-up test
 * pass against real endpoints proves the integration.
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
use Facebook\WebDriver\Exception\WebDriverException;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use OpenEMR\Tests\E2e\Base\BaseTrait;
use OpenEMR\Tests\E2e\Login\LoginTestData;
use OpenEMR\Tests\E2e\Login\LoginTrait;
use OpenEMR\Tests\E2e\Xpaths\XpathsConstants;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Panther\Client as PantherClient;
use Symfony\Component\Panther\PantherTestCase;

class CoPilotSourcesPanelTest extends PantherTestCase
{
    use BaseTrait;
    use LoginTrait;

    protected static ?PantherClient $sharedClient = null;

    protected ?Crawler $crawler = null;

    private ?string $currentPatientPid = null;

    /**
     * Demo patients seeded by V8a.
     *
     * @var list<array{pid:int,fname:string,lname:string,expected_retrieved:int,expected_new:int}>
     */
    private const DEMO_PATIENTS = [
        ['pid' => 30, 'fname' => 'Lekisha', 'lname' => 'Bosco',     'expected_retrieved' => 2, 'expected_new' => 0],
        ['pid' => 37, 'fname' => 'Cameron', 'lname' => 'Bailey',    'expected_retrieved' => 0, 'expected_new' => 1],
        ['pid' => 39, 'fname' => 'Orlando', 'lname' => 'Bergstrom', 'expected_retrieved' => 0, 'expected_new' => 0],
    ];

    /** Where to drop screenshots. Relative to repo root. */
    private const SCREENSHOT_DIR_RELATIVE = 'tests/eval/screenshots';

    private const SOURCES_PANEL_TIMEOUT_S = 5;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$sharedClient === null) {
            $this->base();
            $this->login(LoginTestData::getUsername(), LoginTestData::getPassword());
            self::$sharedClient = $this->client;
        } else {
            $this->client = self::$sharedClient;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$sharedClient !== null) {
            try {
                self::$sharedClient->quit();
            } catch (WebDriverException) {
                // Quit is best-effort; the harness terminates this process anyway.
            }
            self::$sharedClient = null;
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

    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testSourcesPanelForPid30Bosco(): void
    {
        $patient = self::DEMO_PATIENTS[0];
        $this->assertSourcesPanelForPatient(
            $patient['fname'],
            $patient['lname'],
            $patient['expected_retrieved'],
            $patient['expected_new'],
            'v8c-pid30-sources.png'
        );
    }

    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testSourcesPanelForPid37Bailey(): void
    {
        $patient = self::DEMO_PATIENTS[1];
        $this->assertSourcesPanelForPatient(
            $patient['fname'],
            $patient['lname'],
            $patient['expected_retrieved'],
            $patient['expected_new'],
            'v8c-pid37-sources.png'
        );
    }

    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testSourcesPanelForPid39Bergstrom(): void
    {
        $patient = self::DEMO_PATIENTS[2];
        $this->assertSourcesPanelForPatient(
            $patient['fname'],
            $patient['lname'],
            $patient['expected_retrieved'],
            $patient['expected_new'],
            'v8c-pid39-sources.png'
        );
    }

    /**
     * Assert that the W1 briefing prose ALSO renders alongside the sub-panel —
     * V8c's contract is that we add to W1, not replace it.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testW1BriefingMarkupStillPresent(): void
    {
        $patient = self::DEMO_PATIENTS[0];
        $this->navigateToPatientByName($patient['lname'], $patient['fname']);
        $this->switchToCurrentPatientIFrame();

        $this->client->waitFor('#cp-launch-btn', 30);
        $this->openDrawerInStubMode();

        // The W1 panel + briefing-text container exist regardless of generation state.
        $w1Present = $this->execBoolScript(
            'return document.getElementById("cp-briefing-text") !== null'
            . ' && document.getElementById("cp-state-briefed") !== null;'
        );
        $this->assertTrue($w1Present, 'W1 briefing markup must remain present.');

        // Sub-panel must render inside the trust rail, above the briefing prose,
        // so retrieved documents are visible immediately under "Briefing generated"
        // without scrolling. DOM order is part of the contract.
        $orderOk = $this->execBoolScript(
            'var freshness = document.getElementById("cp-freshness-badge");'
            . 'var sources = document.getElementById("cp-sources");'
            . 'var briefing = document.getElementById("cp-briefing-text");'
            . 'if (!freshness || !sources || !briefing) return false;'
            . 'var afterFreshness = (freshness.compareDocumentPosition(sources) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;'
            . 'var beforeBriefing = (sources.compareDocumentPosition(briefing) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;'
            . 'return afterFreshness && beforeBriefing;'
        );
        $this->assertTrue($orderOk, 'cp-sources must sit between cp-freshness-badge and cp-briefing-text in DOM order.');

        fwrite(STDERR, "[METRIC] v8c_w1_still_works=true\n");
    }

    /**
     * Assert that the JS console has no new errors from copilot-sources after
     * the sub-panel renders.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testJsConsoleClean(): void
    {
        $patient = self::DEMO_PATIENTS[0];
        $this->navigateToPatientByName($patient['lname'], $patient['fname']);
        $this->switchToCurrentPatientIFrame();

        $this->client->waitFor('#cp-launch-btn', 30);
        $this->openDrawerInStubMode();
        $this->waitForSourcesPanelLoaded();

        $logs = [];
        try {
            $logs = $this->client->getWebDriver()->manage()->getLog('browser');
        } catch (WebDriverException) {
            $this->markTestSkipped('Browser log not available; skipping console-clean check.');
        }

        $sourceErrors = [];
        foreach ($logs as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $level = isset($entry['level']) && is_string($entry['level']) ? $entry['level'] : '';
            $msg = isset($entry['message']) && is_string($entry['message']) ? $entry['message'] : '';
            if ($level === 'SEVERE' && (str_contains($msg, 'copilot-sources') || str_contains($msg, 'cp-sources'))) {
                $sourceErrors[] = $msg;
            }
        }

        $this->assertSame(
            [],
            $sourceErrors,
            'JS console must contain no errors originating from copilot-sources.js.'
        );

        fwrite(STDERR, "[METRIC] v8c_console_clean=true\n");
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Core assertion shared across the three demo-patient tests.
    // ──────────────────────────────────────────────────────────────────────────

    private function assertSourcesPanelForPatient(
        string $firstName,
        string $lastName,
        int $expectedRetrieved,
        int $expectedNew,
        string $screenshotName
    ): void {
        $this->navigateToPatientByName($lastName, $firstName);
        $this->switchToCurrentPatientIFrame();

        $this->client->waitFor('#cp-launch-btn', 30);
        $this->openDrawerInStubMode();
        $this->waitForSourcesPanelLoaded();

        if ($expectedRetrieved > 0) {
            $retrievedBadgeCount = $this->execIntScript(
                'return document.querySelectorAll("#cp-sources .cp-sources-badge--retrieved").length;'
            );
            $this->assertGreaterThan(
                0,
                $retrievedBadgeCount,
                "Retrieved badge should render for {$firstName} {$lastName} (expect {$expectedRetrieved})."
            );

            $badgeText = $this->execStringScript(
                'var el = document.querySelector("#cp-sources .cp-sources-badge--retrieved");'
                . 'return el ? el.textContent : "";'
            );
            $this->assertStringContainsString(
                (string) $expectedRetrieved,
                $badgeText,
                "Retrieved badge text must contain count {$expectedRetrieved}: got '{$badgeText}'."
            );
            $this->assertStringContainsString(
                'retrieved',
                strtolower($badgeText),
                "Retrieved badge text must contain 'retrieved': got '{$badgeText}'."
            );

            // First chip must expose the citation data attrs V8i's modal hooks.
            $firstChipPage = $this->execStringScript(
                'var el = document.querySelector("#cp-sources-detail .cp-sources-chip");'
                . 'return el ? (el.getAttribute("data-page") || "") : "";'
            );
            $firstChipRegion = $this->execStringScript(
                'var el = document.querySelector("#cp-sources-detail .cp-sources-chip");'
                . 'return el ? (el.getAttribute("data-region") || "") : "";'
            );
            $this->assertNotSame(
                '',
                $firstChipPage,
                'First chip must expose data-page for V8i citation modal.'
            );
            $this->assertNotSame(
                '',
                $firstChipRegion,
                'First chip must expose data-region for V8i citation modal.'
            );

            $tooltip = $this->execStringScript(
                'var el = document.querySelector("#cp-sources-detail .cp-sources-chip");'
                . 'return el ? (el.getAttribute("title") || "") : "";'
            );
            $this->assertStringContainsString(
                $firstChipPage,
                $tooltip,
                'First chip tooltip should contain page reference.'
            );
        }

        if ($expectedNew > 0) {
            $newBadgeCount = $this->execIntScript(
                'return document.querySelectorAll("#cp-sources .cp-sources-badge--new").length;'
            );
            $this->assertGreaterThan(
                0,
                $newBadgeCount,
                "New-source badge should render for {$firstName} {$lastName} (expect {$expectedNew})."
            );
            $newBadgeTag = $this->execStringScript(
                'var el = document.querySelector("#cp-sources .cp-sources-badge--new");'
                . 'return el ? el.tagName : "";'
            );
            $this->assertSame(
                'BUTTON',
                $newBadgeTag,
                'New-source badge should be actionable so doctors can extract citations from the badge.'
            );

            $hasExtractBtn = $this->execBoolScript(
                'return document.querySelector("#cp-sources .cp-sources-extract-btn") !== null;'
            );
            $this->assertFalse(
                $hasExtractBtn,
                'Extract button is intentionally hidden; Upload PDF auto-extracts after attach.'
            );
            $hasUploadBtn = $this->execBoolScript(
                'return document.querySelector("#cp-sources .cp-sources-upload-btn") !== null;'
            );
            $this->assertTrue(
                $hasUploadBtn,
                'Upload PDF button must render as the single source action.'
            );
        }

        if ($expectedRetrieved === 0 && $expectedNew === 0) {
            $emptyBadge = $this->execIntScript(
                'return document.querySelectorAll("#cp-sources .cp-sources-badge--empty").length;'
            );
            $this->assertGreaterThan(
                0,
                $emptyBadge,
                "Empty-state badge should render for {$firstName} {$lastName} when no sources."
            );

            $chips = $this->execIntScript(
                'return document.querySelectorAll("#cp-sources-detail .cp-sources-chip").length;'
            );
            $this->assertSame(0, $chips, 'No chips should render in empty state.');
        }

        $this->captureScreenshot($screenshotName);

        fwrite(STDERR, sprintf(
            "[METRIC] v8c_sources_panel pid=%s retrieved=%d new=%d=passed\n",
            $this->currentPatientPid ?? '?',
            $expectedRetrieved,
            $expectedNew,
        ));
    }

    // ──────────────────────────────────────────────────────────────────────────
    // executeScript helpers — narrow `mixed` returns to typed values once, here.
    // ──────────────────────────────────────────────────────────────────────────

    private function execBoolScript(string $script): bool
    {
        /** @var mixed $v */
        $v = $this->client->executeScript($script);
        return $v === true;
    }

    private function execIntScript(string $script): int
    {
        /** @var mixed $v */
        $v = $this->client->executeScript($script);
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_numeric($v)) {
            return (int) $v;
        }
        return 0;
    }

    private function execStringScript(string $script): string
    {
        /** @var mixed $v */
        $v = $this->client->executeScript($script);
        return is_string($v) ? $v : '';
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Open the Co-Pilot drawer with the V8c stub installed, so the sub-panel
     * renders deterministic data even before V8a (seed) and V8b (endpoints)
     * are available.
     */
    private function openDrawerInStubMode(): void
    {
        $this->client->executeScript(self::stubInjectionScript());

        $this->client->executeScript(
            'var btn = document.getElementById("cp-launch-btn");'
            . 'var panel = document.getElementById("cp-panel");'
            . 'if (panel && !panel.classList.contains("cp-open") && btn) { btn.click(); }'
        );

        try {
            $this->client->wait(8)->until(
                static fn(RemoteWebDriver $d): bool => $d->executeScript(
                    'return document.getElementById("cp-panel") &&'
                    . ' document.getElementById("cp-panel").classList.contains("cp-open");'
                ) === true
            );
        } catch (TimeoutException) {
            $this->fail('Co-Pilot drawer did not open within 8s.');
        }

        // Force the sub-panel to load now (the controller would have fired on
        // open, but if the stub was injected after open, retrigger explicitly).
        $this->client->executeScript(
            'if (window.__CopilotSources) { window.__CopilotSources.load(); }'
        );
    }

    /**
     * Wait for the sources sub-panel to leave the LOADING state.
     */
    private function waitForSourcesPanelLoaded(): void
    {
        try {
            $this->client->wait(self::SOURCES_PANEL_TIMEOUT_S)->until(
                static fn(RemoteWebDriver $d): bool => $d->executeScript(
                    'var el = document.querySelector("#cp-sources .cp-sources-badges");'
                    . 'if (!el) return false;'
                    . 'var badges = el.querySelectorAll(".cp-sources-badge");'
                    . 'if (badges.length === 0) return false;'
                    . 'for (var i = 0; i < badges.length; i++) {'
                    . '  var c = badges[i].className;'
                    . '  if (c.indexOf("cp-sources-badge--loading") < 0) return true;'
                    . '}'
                    . 'return false;'
                ) === true
            );
        } catch (TimeoutException) {
            $this->fail(
                'Sub-panel never left the LOADING state within '
                . self::SOURCES_PANEL_TIMEOUT_S . 's.'
            );
        }
    }

    private function captureScreenshot(string $filename): void
    {
        try {
            $this->client->switchTo()->defaultContent();
        } catch (WebDriverException) {
            // best-effort context switch
        }

        $repoRoot = $this->resolveRepoRoot();
        $dir = $repoRoot . '/' . self::SCREENSHOT_DIR_RELATIVE;
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }

        $path = $dir . '/' . $filename;
        try {
            $this->client->takeScreenshot($path);
            fwrite(STDERR, "[SCREENSHOT] {$path}\n");
        } catch (WebDriverException $e) {
            fwrite(STDERR, "[SCREENSHOT_WARN] {$filename}: {$e->getMessage()}\n");
        }
    }

    private function resolveRepoRoot(): string
    {
        $dir = __DIR__;
        for ($i = 0; $i < 6; $i++) {
            if (is_file($dir . '/phpunit.xml') || is_file($dir . '/composer.json')) {
                return $dir;
            }
            $dir = dirname($dir);
        }
        return getcwd() ?: __DIR__;
    }

    private function navigateToPatientByName(string $lastName, string $firstName): void
    {
        foreach (self::DEMO_PATIENTS as $patient) {
            if ($patient['fname'] === $firstName && $patient['lname'] === $lastName) {
                $this->navigateToPatientByKnownPid((string) $patient['pid']);
                return;
            }
        }

        $this->client->switchTo()->defaultContent();
        $this->client->wait(15)->until(
            static fn(RemoteWebDriver $d): bool => $d->executeScript(
                'return typeof top.navigateTab === "function"'
            ) === true
        );
        $this->client->executeScript(
            'top.navigateTab(top.webroot_url + "/interface/main/finder/dynamic_finder.php", "fin",'
            . 'function() { top.activateTabByName("fin", true); });'
        );
        $this->client->waitFor(XpathsConstants::PATIENT_FINDER_IFRAME);
        $this->switchToIFrame(XpathsConstants::PATIENT_FINDER_IFRAME);

        $this->client->wait(30)->until(
            static fn(RemoteWebDriver $d): bool => count($d->findElements(WebDriverBy::cssSelector('tbody tr'))) > 0
        );

        $patientXpath = sprintf(
            '//tbody//tr[contains(., "%s") and contains(., "%s")]//a[1]',
            $lastName,
            $firstName
        );

        try {
            $this->client->wait(10)->until(
                static fn(RemoteWebDriver $d): bool => count($d->findElements(WebDriverBy::xpath($patientXpath))) > 0
            );
        } catch (TimeoutException) {
            $this->markTestSkipped(
                "Patient {$firstName} {$lastName} not found in database (V8a seed not loaded?)."
            );
        }

        $patientTrXpath = sprintf(
            '//tbody//tr[contains(., "%s") and contains(., "%s")]',
            $lastName,
            $firstName
        );
        $trId = $this->execStringScript(
            'var el = document.evaluate(' . json_encode($patientTrXpath) . ', document, null,'
            . ' XPathResult.FIRST_ORDERED_NODE_TYPE, null).singleNodeValue;'
            . ' return el ? el.id : "";'
        );
        $this->currentPatientPid = ($trId !== '' && str_starts_with($trId, 'pid_'))
            ? substr($trId, 4)
            : null;

        $clicked = $this->execBoolScript(
            'var el = document.evaluate(' . json_encode($patientXpath) . ', document, null,'
            . ' XPathResult.FIRST_ORDERED_NODE_TYPE, null).singleNodeValue;'
            . 'if (!el) return false;'
            . 'el.scrollIntoView({block: "center", inline: "nearest"});'
            . 'el.click();'
            . 'return true;'
        );
        if (!$clicked) {
            $this->crawler = $this->client->refreshCrawler();
            $patientLink = $this->crawler->filterXPath($patientXpath)->first();
            $patientLink->click();
        }

        $this->client->switchTo()->defaultContent();
        $iframeXpath = $this->currentPatientPid !== null
            ? sprintf('//iframe[@name="pat_%s"]', $this->currentPatientPid)
            : XpathsConstants::PATIENT_IFRAME;
        $this->client->waitFor($iframeXpath);
        sleep(2);
        try {
            $this->client->getWebDriver()->switchTo()->alert()->dismiss();
        } catch (WebDriverException) {
            // No alert active — proceed.
        }
    }

    private function navigateToPatientByKnownPid(string $pid): void
    {
        $this->client->switchTo()->defaultContent();
        $this->client->wait(15)->until(
            static fn(RemoteWebDriver $d): bool => $d->executeScript(
                'return typeof top.navigateTab === "function"'
            ) === true
        );

        $tabName = 'pat_' . $pid;
        $this->client->executeScript(
            'var url = top.webroot_url + "/interface/patient_file/summary/demographics.php?set_pid="'
            . ' + ' . json_encode($pid, JSON_THROW_ON_ERROR) . ';'
            . 'top.navigateTab(url, ' . json_encode($tabName, JSON_THROW_ON_ERROR) . ','
            . 'function() { top.activateTabByName(' . json_encode($tabName, JSON_THROW_ON_ERROR) . ', true); });'
        );

        $this->currentPatientPid = $pid;
        $this->client->waitFor(sprintf('//iframe[@name="pat_%s"]', $pid));
        sleep(2);
        try {
            $this->client->getWebDriver()->switchTo()->alert()->dismiss();
        } catch (WebDriverException) {
            // No alert active — proceed.
        }
    }

    private function switchToCurrentPatientIFrame(): void
    {
        $xpath = $this->currentPatientPid !== null
            ? sprintf('//iframe[@name="pat_%s"]', $this->currentPatientPid)
            : XpathsConstants::PATIENT_IFRAME;

        $this->client->switchTo()->defaultContent();
        $this->client->waitFor($xpath);
        $this->switchToIFrame($xpath);
    }

    /**
     * Inline JS that installs the V8c stub on window. Returned as a single
     * string so the heavy heredoc stays out of the PHP control-flow block.
     */
    private static function stubInjectionScript(): string
    {
        return <<<'JS'
            (function () {
                window.__COPILOT_TEST_STUB__ = true;
                if (window.__CopilotSources) {
                    window.__CopilotSources.useStub = true;
                }
                window.__COPILOT_SOURCES_STUB__ = window.__COPILOT_SOURCES_STUB__ || {
                    fetch: function (pid) {
                        var key = parseInt(pid, 10);
                        var seeds = {
                            30: {
                                sources: [
                                    {
                                        document_id: 11030,
                                        filename: 'p30-bosco-lipid-panel.pdf',
                                        status: 'retrieved',
                                        doc_type_guess: 'lab_pdf',
                                        fact_count: 2,
                                        extracted_at: '2026-04-30T18:02:11Z',
                                        facts: [
                                            {
                                                test_name: 'LDL Cholesterol',
                                                value: '162',
                                                unit: 'mg/dL',
                                                abnormal_flag: 'H',
                                                citation: {
                                                    source_type: 'lab_pdf',
                                                    source_id: '11030',
                                                    page_or_section: 'p1 §lipid-panel',
                                                    field_or_chunk_id: '/tests/1/value',
                                                    quote_or_value: '162'
                                                }
                                            },
                                            {
                                                test_name: 'HDL Cholesterol',
                                                value: '38',
                                                unit: 'mg/dL',
                                                abnormal_flag: 'L',
                                                citation: {
                                                    source_type: 'lab_pdf',
                                                    source_id: '11030',
                                                    page_or_section: 'p1 §lipid-panel',
                                                    field_or_chunk_id: '/tests/2/value',
                                                    quote_or_value: '38'
                                                }
                                            }
                                        ]
                                    },
                                    {
                                        document_id: 11031,
                                        filename: 'p30-bosco-intake.pdf',
                                        status: 'retrieved',
                                        doc_type_guess: 'intake_form',
                                        fact_count: 1,
                                        extracted_at: '2026-04-30T18:03:14Z',
                                        facts: [
                                            {
                                                test_name: 'Allergy: Penicillin',
                                                value: 'rash',
                                                unit: '',
                                                abnormal_flag: 'A',
                                                citation: {
                                                    source_type: 'intake_form',
                                                    source_id: '11031',
                                                    page_or_section: 'p1 §allergies',
                                                    field_or_chunk_id: '/allergies/0',
                                                    quote_or_value: 'Penicillin — rash (1998)'
                                                }
                                            }
                                        ]
                                    }
                                ],
                                new_count: 0,
                                retrieved_count: 2
                            },
                            37: {
                                sources: [
                                    {
                                        document_id: 11037,
                                        filename: 'p37-bailey-cmp.pdf',
                                        status: 'new',
                                        doc_type_guess: 'lab_pdf',
                                        uploaded_at: '2026-05-03T22:11:08Z'
                                    }
                                ],
                                new_count: 1,
                                retrieved_count: 0
                            },
                            39: { sources: [], new_count: 0, retrieved_count: 0 }
                        };
                        var payload = seeds[key] || { sources: [], new_count: 0, retrieved_count: 0 };
                        return new Promise(function (resolve) {
                            setTimeout(function () { resolve(JSON.parse(JSON.stringify(payload))); }, 60);
                        });
                    },
                    attach: function (pid, docId) {
                        return new Promise(function (resolve) {
                            setTimeout(function () {
                                resolve({ ok: true, fact_count: 4, cache_hit: false, trace_id: 'stub-' + docId });
                            }, 80);
                        });
                    }
                };
                if (window.__CopilotSources && document.getElementById('cp-panel') &&
                    document.getElementById('cp-panel').classList.contains('cp-open')) {
                    window.__CopilotSources.load();
                }
            })();
        JS;
    }
}
