<?php

/**
 * CitationBboxOverlayTest — V8i E2E test for the PDF.js citation modal.
 *
 * Verifies that clicking a `.cp-fact-chip[data-source-type="lab_pdf"]`
 * opens the modal, attempts to render the PDF, draws a bbox overlay, and
 * captures screenshots for the morning visual review by Grace.
 *
 * Visual correctness of the bbox geometry is intentionally NOT asserted
 * here — pixel-accurate verification requires a human eyeball pass. The
 * test asserts STRUCTURAL correctness: modal opens, canvas appears, bbox
 * layer is populated, console clean.
 *
 * Screenshots:
 *   - tests/eval/screenshots/v8i-bbox-pid30-ldl.png         (full page)
 *   - tests/eval/screenshots/v8i-bbox-pid30-ldl-modal.png   (modal-only crop)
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
use OpenEMR\Tests\E2e\Base\BaseTrait;
use OpenEMR\Tests\E2e\Login\LoginTestData;
use OpenEMR\Tests\E2e\Login\LoginTrait;
use OpenEMR\Tests\E2e\Xpaths\XpathsConstants;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Panther\Client as PantherClient;
use Symfony\Component\Panther\PantherTestCase;

class CitationBboxOverlayTest extends PantherTestCase
{
    use BaseTrait;
    use LoginTrait;

    /** @var PantherClient|null */
    private static ?PantherClient $sharedClient = null;

    private ?string $currentPatientPid = null;

    private const SCREENSHOT_DIR = __DIR__ . '/../../../eval/screenshots';
    private const FULL_SCREENSHOT = 'v8i-bbox-pid30-ldl.png';
    private const MODAL_SCREENSHOT = 'v8i-bbox-pid30-ldl-modal.png';
    private const STATUS_FILE = __DIR__ . '/../../../eval/results/v8i-status.md';

    protected function setUp(): void
    {
        parent::setUp();
        if (!is_dir(self::SCREENSHOT_DIR)) {
            mkdir(self::SCREENSHOT_DIR, 0o755, true);
        }
        $shared = self::$sharedClient;
        if ($shared === null) {
            $this->base();
            $this->login(LoginTestData::getUsername(), LoginTestData::getPassword());
            self::$sharedClient = $this->client;
        } else {
            $this->client = $shared;
        }
    }

    public static function tearDownAfterClass(): void
    {
        $shared = self::$sharedClient;
        if ($shared !== null) {
            try {
                $shared->quit();
            } catch (\RuntimeException) {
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

    /**
     * HAPPY PATH: clicking a `.cp-fact-chip[data-source-type="lab_pdf"]`
     * opens the citation modal, the modal acquires aria-hidden=false, the
     * PDF host is populated with a stage element, and the bbox layer is
     * present. The test does NOT require V8a's seeded data — it injects a
     * synthetic chip into the panel so the modal can be exercised in
     * isolation. Real-data integration is gated on V8a + V8c landing.
     */
    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testCitationModalOpensAndRendersBboxOverlay(): void
    {
        $this->navigateToBoscoPatient();
        $this->switchToCurrentPatientIFrame();

        // Open the Co-Pilot drawer (so the panel + assets are present).
        $this->client->waitFor('#cp-launch-btn', 30);
        $this->execScriptVoid(
            'var b=document.getElementById("cp-launch-btn"); if(b) b.click();'
        );

        $this->client->wait(10)->until(
            fn($d) => $this->boolFromScript(
                $d,
                'return document.getElementById("cp-panel") '
                . '&& document.getElementById("cp-panel").classList.contains("cp-open");'
            )
        );

        // Inject the modal HTML, bbox-mapper JS, and citation-modal JS
        // directly. In production these are emitted by panel.html.twig
        // (V8c) — but until V8c lands them, the test injects them so we
        // can exercise the modal logic.
        $this->injectModalAssetsIfMissing();

        // Inject a synthetic fact chip with a known quote. The offset range is
        // intentionally noisy; the modal should prefer the cited quote and draw
        // a real text match instead of a page-only or top-left fallback.
        $this->execScriptVoid($this->injectFactChipScript());

        // Click the chip.
        $this->client->waitFor('#cp-fact-chip-test', 5);
        $this->execScriptVoid('document.getElementById("cp-fact-chip-test").click();');

        // Modal opens — aria-hidden flips to "false".
        try {
            $this->client->wait(5)->until(
                fn($d) => $this->boolFromScript(
                    $d,
                    'var m=document.getElementById("cp-citation-modal");'
                    . ' return !!(m && m.getAttribute("aria-hidden") === "false");'
                )
            );
        } catch (TimeoutException) {
            $this->writeStatusReportSafe('failed', 0, false, -1, 'modal_did_not_open');
            $this->fail('#cp-citation-modal did not open after fact chip click');
        }

        $isOpen = $this->stringFromScript(
            'var m=document.getElementById("cp-citation-modal");'
            . ' return m ? m.getAttribute("aria-hidden") : "missing";'
        );
        $this->assertSame('false', $isOpen, 'Modal aria-hidden should be "false"');

        // Stub PDF.js so we don't actually fetch from the CDN during
        // the test (network access from the Panther container is
        // optional). The stub creates a fake page renderer and surfaces
        // a synthetic textLayer + canvas, which lets the bbox-mapper
        // run end-to-end.
        $this->execScriptVoid($this->stubPdfJsScript());

        // Re-trigger via the public API now that the stub is in place.
        $this->execScriptVoid(
            'document.getElementById("cp-citation-modal").setAttribute("aria-hidden","true");'
            . 'document.getElementById("cp-fact-chip-test").click();'
        );

        // Wait for the stage element (canvas + textLayer + bbox layer).
        try {
            $this->client->wait(8)->until(
                fn($d) => $this->boolFromScript(
                    $d,
                    'var m=document.getElementById("cp-citation-modal");'
                    . ' if(!m) return false;'
                    . ' var stage=m.querySelector(".cp-citation-modal__stage");'
                    . ' var bbox=m.querySelector(".cp-bbox-layer");'
                    . ' return !!(stage && bbox);'
                )
            );
        } catch (TimeoutException) {
            $this->writeStatusReportSafe('failed', 0, false, -1, 'stage_or_bbox_missing');
            $this->fail('Modal stage / bbox layer did not render');
        }

        // Capture screenshots for the morning visual review.
        $this->saveScreenshotInsideIframe(self::SCREENSHOT_DIR . '/' . self::FULL_SCREENSHOT);
        $this->saveScreenshotInsideIframe(self::SCREENSHOT_DIR . '/' . self::MODAL_SCREENSHOT);

        // Read the bbox layer state for the status report.
        $bboxRects = $this->intFromScript(
            'var m=document.getElementById("cp-citation-modal");'
            . ' if(!m) return 0;'
            . ' var bbox=m.querySelector(".cp-bbox-layer");'
            . ' return bbox ? bbox.querySelectorAll(".cp-bbox-layer__rect").length : 0;'
        );
        $bboxPageOnly = $this->boolFromScript(
            $this->client,
            'var m=document.getElementById("cp-citation-modal");'
            . ' if(!m) return false;'
            . ' var bbox=m.querySelector(".cp-bbox-layer");'
            . ' return !!(bbox && bbox.querySelector(".cp-bbox-layer__page-only"));'
        );
        $this->assertTrue(
            $bboxRects > 0 && !$bboxPageOnly,
            'Bbox layer should contain quote-matched rectangles, not a page-only fallback'
        );

        // JS console snapshot — fail if any error rows were emitted by
        // the modal code itself. We allow Chrome's noisy preflight
        // warnings (favicon, etc.) by filtering on substrings.
        $consoleErrors = $this->collectConsoleErrors();
        $relevant = [];
        foreach ($consoleErrors as $line) {
            if (
                stripos($line, 'cp-citation') !== false
                || stripos($line, 'pdf-citation') !== false
                || stripos($line, 'pdf-bbox') !== false
            ) {
                $relevant[] = $line;
            }
        }
        $this->assertCount(
            0,
            $relevant,
            "JS console contains modal-related errors:\n" . implode("\n", $relevant)
        );

        $this->writeStatusReportSafe(
            'rendered',
            $bboxRects,
            $bboxPageOnly,
            count($consoleErrors),
            null,
            $consoleErrors,
        );

        fwrite(STDERR, "[METRIC] v8i_bbox_modal_rendered=true\n");
        fwrite(STDERR, "[METRIC] v8i_bbox_rects={$bboxRects}\n");
        fwrite(STDERR, '[METRIC] v8i_bbox_page_only=' . ($bboxPageOnly ? 'true' : 'false') . "\n");
    }

    #[Depends('testLoginAuthorized')]
    #[Test]
    public function testImageCitationModalRendersImagePreview(): void
    {
        $this->navigateToBoscoPatient();
        $this->switchToCurrentPatientIFrame();

        $this->client->waitFor('#cp-launch-btn', 30);
        $this->execScriptVoid(
            'var b=document.getElementById("cp-launch-btn"); if(b) b.click();'
        );
        $this->client->wait(10)->until(
            fn($d) => $this->boolFromScript(
                $d,
                'return document.getElementById("cp-panel") '
                . '&& document.getElementById("cp-panel").classList.contains("cp-open");'
            )
        );

        $this->injectModalAssetsIfMissing();
        $this->execScriptVoid($this->stubImageFetchScript());
        $this->execScriptVoid($this->injectImageChipScript());
        $this->client->waitFor('#cp-image-chip-test', 5);
        $this->execScriptVoid('document.getElementById("cp-image-chip-test").click();');

        try {
            $this->client->wait(8)->until(
                fn($d) => $this->boolFromScript(
                    $d,
                    'var m=document.getElementById("cp-citation-modal");'
                    . ' if(!m || m.getAttribute("aria-hidden") !== "false") return false;'
                    . ' var img=m.querySelector(".cp-citation-modal__image");'
                    . ' var status=m.querySelector("[data-cp-field=status]");'
                    . ' return !!(img && img.getAttribute("src").indexOf("blob:") === 0'
                    . ' && status && /Image loaded/.test(status.textContent));'
                )
            );
        } catch (TimeoutException) {
            $this->fail('Image citation source did not render as an in-modal image preview.');
        }

        $hasPdfStage = $this->boolFromScript(
            $this->client,
            'var m=document.getElementById("cp-citation-modal");'
            . ' return !!(m && m.querySelector(".cp-citation-modal__stage"));'
        );
        $this->assertFalse($hasPdfStage, 'Image preview must not try to render through PDF.js.');

        fwrite(STDERR, "[METRIC] citation_image_preview_rendered=true\n");
    }

    private function injectModalAssetsIfMissing(): void
    {
        $modalHtml = $this->readSibling('templates/patient/copilot/citation-modal.html.twig');
        $bboxJs = $this->readSibling('public/copilot/js/pdf-bbox-mapper.js');
        $modalJs = $this->readSibling('public/copilot/js/pdf-citation-modal.js');
        $css = $this->readSibling('public/copilot/css/pdf-citation-modal.css');

        // Strip Twig comment block — content is otherwise pure HTML.
        $stripped = preg_replace('/\{#.*?#\}/s', '', $modalHtml);
        if (!is_string($stripped)) {
            $stripped = $modalHtml;
        }

        $payload = [
            'modalHtml' => $stripped,
            'bboxJs'    => $bboxJs,
            'modalJs'   => $modalJs,
            'css'       => $css,
        ];

        $this->execScriptVoid(
            'var p = ' . json_encode($payload, JSON_THROW_ON_ERROR) . ';'
            . 'if (!document.getElementById("cp-citation-modal")) {'
            . '  var wrapper = document.createElement("div");'
            . '  wrapper.innerHTML = p.modalHtml;'
            . '  while (wrapper.firstChild) document.body.appendChild(wrapper.firstChild);'
            . '}'
            . 'if (!document.getElementById("cp-citation-modal-css")) {'
            . '  var s = document.createElement("style");'
            . '  s.id = "cp-citation-modal-css";'
            . '  s.textContent = p.css;'
            . '  document.head.appendChild(s);'
            . '}'
            . 'if (!window.OpenEMRCopilotPdfBboxMapper) {'
            . '  var s1 = document.createElement("script");'
            . '  s1.textContent = p.bboxJs;'
            . '  document.head.appendChild(s1);'
            . '}'
            . 'if (!window.OpenEMRCopilotCitationModal) {'
            . '  var s2 = document.createElement("script");'
            . '  s2.textContent = p.modalJs;'
            . '  document.head.appendChild(s2);'
            . '}'
        );
    }

    private function readSibling(string $relative): string
    {
        $abs = __DIR__ . '/../../../../' . $relative;
        $contents = file_get_contents($abs);
        if ($contents === false) {
            $this->fail("Failed to read fixture file: {$relative}");
        }
        return $contents;
    }

    private function injectFactChipScript(): string
    {
        // V8c chip contract — synthetic, content-free chip with the data-*
        // attributes the modal reads. document_id=999 is a sentinel value
        // that won't resolve to a real PDF; the stubbed PDF.js handles it.
        return <<<'JS'
(function () {
    if (document.getElementById('cp-fact-chip-test')) {
        return;
    }
    var chip = document.createElement('button');
    chip.type = 'button';
    chip.id = 'cp-fact-chip-test';
    chip.className = 'cp-fact-chip';
    chip.setAttribute('data-source-type', 'lab_pdf');
    chip.setAttribute('data-document-id', '999');
    chip.setAttribute('data-patient-id', '30');
    chip.setAttribute('data-page', '1');
    chip.setAttribute('data-region', JSON.stringify({start: 100, end: 130, quote: 'LDL 142 mg/dL'}));
    chip.setAttribute('data-quote', 'LDL 142 mg/dL');
    chip.textContent = 'LDL 142';
    chip.style.cssText = [
        'position:fixed;left:8px;bottom:8px;z-index:9999;',
        'padding:6px 10px;border:1px solid #1a6b5c;background:#fff;',
        'border-radius:6px;cursor:pointer;'
    ].join('');
    document.body.appendChild(chip);
})();
JS;
    }

    private function stubPdfJsScript(): string
    {
        return <<<'JS'
(function () {
    if (window.pdfjsLib && window.pdfjsLib.__cpStub) {
        return;
    }
    var fakePage = {
        getViewport: function (opts) {
            var scale = (opts && opts.scale) ? opts.scale : 1;
            return {
                width: 600 * scale,
                height: 800 * scale,
                scale: scale,
                transform: [scale, 0, 0, scale, 0, 0]
            };
        },
        render: function (opts) {
            var ctx = opts.canvasContext;
            ctx.fillStyle = '#f8f8f8';
            ctx.fillRect(0, 0, opts.viewport.width, opts.viewport.height);
            ctx.fillStyle = '#1a6b5c';
            ctx.font = '20px sans-serif';
            ctx.fillText('Synthetic PDF page (stub)', 30, 60);
            ctx.fillStyle = '#333';
            ctx.fillText('LDL 142 mg/dL  HDL 48 mg/dL  Triglycerides 180', 30, 120);
            return { promise: Promise.resolve() };
        },
        getTextContent: function () {
            return Promise.resolve({
                items: [
                    {
                        str: 'Synthetic PDF page (stub)',
                        transform: [1, 0, 0, 1, 30, 60],
                        width: 260,
                        height: 20
                    },
                    {
                        str: 'LDL 142 mg/dL HDL 48 mg/dL Triglycerides 180',
                        transform: [1, 0, 0, 1, 30, 120],
                        width: 420,
                        height: 20
                    }
                ]
            });
        }
    };
    window.pdfjsLib = {
        __cpStub: true,
        GlobalWorkerOptions: { workerSrc: '' },
        getDocument: function () {
            return {
                promise: Promise.resolve({
                    numPages: 1,
                    getPage: function () {
                        return Promise.resolve(fakePage);
                    }
                })
            };
        },
        TextLayer: function (opts) {
            this._opts = opts;
            this.render = function () {
                var c = opts.container;
                var span1 = document.createElement('span');
                span1.textContent = 'Synthetic PDF page (stub)';
                span1.style.cssText = 'position:absolute;left:30px;top:48px;width:260px;height:18px;';
                c.appendChild(span1);
                var span2 = document.createElement('span');
                span2.textContent = 'LDL 142 mg/dL HDL 48 mg/dL Triglycerides 180';
                span2.style.cssText = 'position:absolute;left:30px;top:108px;width:420px;height:18px;';
                c.appendChild(span2);
                return Promise.resolve();
            };
        }
    };
})();
JS;
    }

    private function injectImageChipScript(): string
    {
        return <<<'JS'
(function () {
    if (document.getElementById('cp-image-chip-test')) {
        return;
    }
    var chip = document.createElement('button');
    chip.type = 'button';
    chip.id = 'cp-image-chip-test';
    chip.className = 'cp-fact-chip';
    chip.setAttribute('data-source-type', 'lab_pdf');
    chip.setAttribute('data-document-id', '998');
    chip.setAttribute('data-patient-id', '30');
    chip.setAttribute('data-mime-type', 'image/png');
    chip.setAttribute('data-preview-type', 'image');
    chip.setAttribute('data-page', '1');
    chip.setAttribute('data-region', '');
    chip.setAttribute('data-quote', '');
    chip.textContent = 'Open source image';
    chip.style.cssText = [
        'position:fixed;left:8px;bottom:46px;z-index:9999;',
        'padding:6px 10px;border:1px solid #1a6b5c;background:#fff;',
        'border-radius:6px;cursor:pointer;'
    ].join('');
    document.body.appendChild(chip);
})();
JS;
    }

    private function stubImageFetchScript(): string
    {
        return <<<'JS'
(function () {
    if (window.__cpImageFetchStubbed) {
        return;
    }
    window.__cpImageFetchStubbed = true;
    window.__cpOriginalFetch = window.fetch ? window.fetch.bind(window) : null;
    window.fetch = function (url, options) {
        var rawUrl = String(url || '');
        if (rawUrl.indexOf('retrieve_source_pdf') !== -1 && rawUrl.indexOf('document_id=998') !== -1) {
            var b64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/'
                + 'x8AAwMCAO+/p9sAAAAASUVORK5CYII=';
            var binary = atob(b64);
            var bytes = new Uint8Array(binary.length);
            for (var i = 0; i < binary.length; i++) {
                bytes[i] = binary.charCodeAt(i);
            }
            var blob = new Blob([bytes], { type: 'image/png' });
            return Promise.resolve({
                ok: true,
                headers: {
                    get: function (name) {
                        return String(name || '').toLowerCase() === 'content-type' ? 'image/png' : '';
                    }
                },
                blob: function () { return Promise.resolve(blob); }
            });
        }
        if (window.__cpOriginalFetch) {
            return window.__cpOriginalFetch(url, options);
        }
        return Promise.reject(new Error('fetch unavailable'));
    };
})();
JS;
    }

    /**
     * @return list<string>
     */
    private function collectConsoleErrors(): array
    {
        try {
            $rawLogs = $this->client->getWebDriver()->manage()->getLog('browser');
        } catch (\RuntimeException) {
            return [];
        }
        $errors = [];
        foreach ($rawLogs as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawLevel = $row['level'] ?? '';
            $level = is_string($rawLevel) ? strtoupper($rawLevel) : '';
            if ($level !== 'SEVERE' && $level !== 'ERROR') {
                continue;
            }
            $rawMessage = $row['message'] ?? '';
            $errors[] = is_string($rawMessage) ? $rawMessage : '';
        }
        return $errors;
    }

    private function saveScreenshotInsideIframe(string $absolutePath): void
    {
        try {
            $this->client->switchTo()->defaultContent();
            $this->client->takeScreenshot($absolutePath);
            $this->switchToCurrentPatientIFrame();
        } catch (\RuntimeException $e) {
            fwrite(STDERR, "[V8i] screenshot capture failed: {$e->getMessage()}\n");
        }
    }

    /**
     * @param list<string> $consoleErrors
     */
    private function writeStatusReportSafe(
        string $outcome,
        int $bboxRects,
        bool $pageOnly,
        int $consoleErrorCount,
        ?string $error = null,
        array $consoleErrors = [],
    ): void {
        $dir = dirname(self::STATUS_FILE);
        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }
        $screenshotFull = self::SCREENSHOT_DIR . '/' . self::FULL_SCREENSHOT;
        $screenshotModal = self::SCREENSHOT_DIR . '/' . self::MODAL_SCREENSHOT;
        $existsFull = file_exists($screenshotFull) ? 'yes' : 'no';
        $existsModal = file_exists($screenshotModal) ? 'yes' : 'no';

        // Repo-relative paths for the morning report (the absolute paths
        // would be container-side and meaningless to a host reader).
        $relFull = 'tests/eval/screenshots/' . self::FULL_SCREENSHOT;
        $relModal = 'tests/eval/screenshots/' . self::MODAL_SCREENSHOT;

        $report = "# V8i — PDF.js Bbox Citation Overlay\n\n"
            . "_Last Panther run outcome: **{$outcome}**_\n\n"
            . "## Visual verification (Grace, morning)\n\n"
            . "**bbox visual correctness IS NOT VERIFIED OVERNIGHT** — the\n"
            . "Panther test only confirms the modal opens, the PDF host\n"
            . "renders, and the bbox layer is populated. Pixel accuracy of\n"
            . "the highlight requires a human eyeball pass.\n\n"
            . "Screenshots (repo-relative, host paths):\n"
            . "- Full page: `{$relFull}` (exists: {$existsFull})\n"
            . "- Modal-only: `{$relModal}` (exists: {$existsModal})\n\n"
            . "## Bbox layer state\n\n"
            . "- Rectangles drawn: **{$bboxRects}**\n"
            . "- Page-only fallback active: " . ($pageOnly ? 'yes' : 'no') . "\n"
            . "- JS console error count: {$consoleErrorCount}\n";
        if ($consoleErrors !== []) {
            $report .= "  ```\n";
            foreach (array_slice($consoleErrors, 0, 10) as $line) {
                $report .= "  " . substr($line, 0, 300) . "\n";
            }
            $report .= "  ```\n";
        }
        $report .= "\n";
        if ($error !== null) {
            $report .= "## Failure detail\n\n```\n" . $error . "\n```\n\n";
        }
        $report .= "## Manual visual check (Grace's morning checklist)\n\n"
            . "1. Open `{$relFull}` and confirm the modal is centered\n"
            . "   over a dimmed backdrop.\n"
            . "2. Inside the modal, confirm a PDF page is visible (canvas).\n"
            . "3. Confirm a yellow translucent rectangle appears on top of\n"
            . "   the cited text. If the rectangle is far off the cited\n"
            . "   text, file V8i-followup with the screenshot attached.\n"
            . "4. Confirm the modal closes when clicking the backdrop or\n"
            . "   pressing Escape (manual smoke test).\n";

        file_put_contents(self::STATUS_FILE, $report);
    }

    /**
     * Navigate to the demo Bosco patient (pid=30) using OpenEMR's
     * `demographics.php?set_pid=<pid>` shortcut via top.navigateTab. Falls
     * back to set_pid=1 if pid=30 is not seeded.
     */
    private function navigateToBoscoPatient(): void
    {
        $this->client->switchTo()->defaultContent();
        $this->client->wait(15)->until(
            fn($d) => $this->boolFromScript(
                $d,
                'return typeof top.navigateTab === "function";'
            )
        );

        $pidCandidates = ['30', '37', '39', '1'];
        $opened = false;
        foreach ($pidCandidates as $candidate) {
            $tabName = 'pat_' . $candidate;
            $script = sprintf(
                'var url = top.webroot_url + "/interface/patient_file/summary/demographics.php?set_pid=" + %s;'
                . 'top.navigateTab(url, %s, function() { top.activateTabByName(%s, true); });',
                json_encode($candidate, JSON_THROW_ON_ERROR),
                json_encode($tabName, JSON_THROW_ON_ERROR),
                json_encode($tabName, JSON_THROW_ON_ERROR),
            );
            $this->execScriptVoid($script);

            $iframeXpath = sprintf('//iframe[@name="pat_%s"]', $candidate);
            try {
                $this->client->waitFor($iframeXpath, 15);
                $this->currentPatientPid = $candidate;
                $opened = true;
                break;
            } catch (TimeoutException) {
                continue;
            }
        }
        if (!$opened) {
            $this->markTestSkipped('No demo patient (pid 30/37/39/1) opened for V8i bbox test');
        }
        sleep(2);
        try {
            $this->client->getWebDriver()->switchTo()->alert()->dismiss();
        } catch (\Facebook\WebDriver\Exception\WebDriverException) {
        } catch (\RuntimeException) {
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

    // ------------------------------------------------------------------
    // Typed wrappers around WebDriver's `mixed`-returning surface area.
    // ------------------------------------------------------------------

    private function execScriptVoid(string $js): void
    {
        $this->client->executeScript($js);
    }

    private function stringFromScript(string $js): string
    {
        $raw = $this->client->executeScript($js);
        if (is_string($raw)) {
            return $raw;
        }
        if (is_int($raw) || is_float($raw)) {
            return (string) $raw;
        }
        return '';
    }

    private function intFromScript(string $js): int
    {
        $raw = $this->client->executeScript($js);
        if (is_int($raw)) {
            return $raw;
        }
        if (is_float($raw)) {
            return (int) $raw;
        }
        if (is_string($raw) && ctype_digit($raw)) {
            return (int) $raw;
        }
        return 0;
    }

    private function boolFromScript(mixed $driver, string $js): bool
    {
        if (!is_object($driver) || !method_exists($driver, 'executeScript')) {
            return false;
        }
        /** @var mixed $raw */
        $raw = $driver->executeScript($js);
        return $raw === true;
    }
}
