<?php

/**
 * BaseTrait — foundational Panther client setup and iframe helpers for E2E tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e\Base;

use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Exception\TimeoutException;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\WebDriverBy;
use Symfony\Component\Panther\Client as PantherClient;

/**
 * Shared base helpers for all OpenEMR Panther E2E test cases.
 *
 * Classes using this trait must extend PantherTestCase so that
 * static::createPantherClient() is available.
 */
trait BaseTrait
{
    /**
     * The active Panther browser client for the current test.
     *
     * Set by base() at the start of each test method.
     */
    protected PantherClient $client;

    /**
     * Initialize the Panther client for the current test.
     *
     * Reads PANTHER_EXTERNAL_BASE_URI from the environment (set to
     * 'http://openemr' inside Docker container-to-container, or
     * 'http://localhost' when the test runner is the host).
     * Falls back to 'http://localhost' when the variable is absent.
     */
    public function base(): void
    {
        // Prefer the env var injected by phpunit.xml / CI; fall back to localhost.
        $externalBaseUri = getenv('PANTHER_EXTERNAL_BASE_URI') ?: 'http://localhost';

        // Resolve Selenium remote-driver URL if provided.
        $remoteDriverUrl = getenv('PANTHER_REMOTE_WEBDRIVER_URL') ?: null;

        if ($remoteDriverUrl !== null) {
            $chromeOptions = new ChromeOptions();
            $chromeOptions->addArguments([
                '--disable-dev-shm-usage',
                '--no-sandbox',
                '--window-size=1280,900',
                '--disable-extensions',
                '--user-data-dir=/tmp/chrome-e2e-' . getmypid() . '-' . mt_rand(10000, 99999),
                // Prevent the compositor hang-monitor from killing tabs on ARM64
                // (CompositorAnimationObserver fires for >100s on software rendering via Xvfb)
                '--disable-hang-monitor',
            ]);
            $caps = DesiredCapabilities::chrome();
            $caps->setCapability(ChromeOptions::CAPABILITY, $chromeOptions);

            // Use createSeleniumClient directly — avoids Panther's static client
            // cache which can return a stale session from a prior test.
            $this->client = PantherClient::createSeleniumClient(
                $remoteDriverUrl,
                $caps,
                $externalBaseUri,
            );
            return;
        }

        /** @var PantherClient $client */
        $client = static::createPantherClient(['external_base_uri' => $externalBaseUri], [], []);
        $this->client = $client;
    }

    /**
     * Switch the Panther client context into a nested iframe.
     *
     * Accepts either a CSS selector or an XPath expression (XPath must start
     * with '/'). Finds the matching WebElement and passes it to
     * WebDriverTargetLocator::frame().
     *
     * @param string $selector CSS selector or XPath expression for the iframe element.
     */
    public function switchToIFrame(string $selector): void
    {
        $selector = trim($selector);

        // Determine whether this is XPath (starts with '/') or CSS.
        if ($selector !== '' && $selector[0] === '/') {
            $by = WebDriverBy::xpath($selector);
        } else {
            $by = WebDriverBy::cssSelector($selector);
        }

        // Find the iframe element and switch into it.
        $iframeElement = $this->client->getWebDriver()->findElement($by);
        $this->client->switchTo()->frame($iframeElement);
    }

    /**
     * Assert that the currently active navigation tab matches the expected text.
     *
     * Uses XpathsConstants::ACTIVE_TAB to locate the active tab element.
     * Waits up to 15 seconds for the tab text to settle (i.e. to no longer
     * contain $notText before checking for $expectedText).
     *
     * @param string $expectedText Text that the active tab title must contain (or equal).
     * @param string $notText      Text that the active tab must NOT contain (e.g. 'Loading').
     * @param bool   $loose        When true, uses assertStringContainsString; when false, assertEquals.
     */
    public function assertActiveTab(string $expectedText, string $notText, bool $loose = false): void
    {
        // Wait for the active tab to stop showing the "loading" transient text.
        try {
            $this->client->waitForElementToNotContain(
                \OpenEMR\Tests\E2e\Xpaths\XpathsConstants::ACTIVE_TAB,
                $notText,
                15
            );
        } catch (TimeoutException) {
            // Fall through — the assertion below will surface the failure.
        }

        $crawler   = $this->client->refreshCrawler();
        $activeTab = $crawler->filterXPath(\OpenEMR\Tests\E2e\Xpaths\XpathsConstants::ACTIVE_TAB);

        $this->assertGreaterThan(
            0,
            $activeTab->count(),
            'No active navigation tab element found'
        );

        $tabText = trim($activeTab->text());

        if ($loose) {
            $this->assertStringContainsString(
                $expectedText,
                $tabText,
                "Active tab '{$tabText}' should contain '{$expectedText}'"
            );
        } else {
            $this->assertEquals(
                $expectedText,
                $tabText,
                "Active tab title should be '{$expectedText}', got '{$tabText}'"
            );
        }

        $this->assertStringNotContainsString(
            $notText,
            $tabText,
            "Active tab title should not contain '{$notText}', got '{$tabText}'"
        );
    }
}
