<?php

/**
 * LoginTrait — shared E2E login helpers for Panther-based test cases.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e\Login;

use PHPUnit\Framework\Attributes\Test;

/**
 * Provides reusable login helpers for Panther E2E tests.
 *
 * Classes using this trait must also use BaseTrait (which provides $this->client
 * and the base() initializer).
 */
trait LoginTrait
{
    /**
     * Perform a full browser login via the OpenEMR login form.
     *
     * Navigates to /interface/login/login.php, fills in the credentials,
     * submits the form, and waits for the main_screen to be present in the URL.
     *
     * @param string $username OpenEMR username
     * @param string $password OpenEMR password
     */
    public function login(string $username, string $password): void
    {
        // Navigate to the login page
        $this->client->request('GET', '/interface/login/login.php');

        // Wait for the login form fields to appear
        $this->client->waitFor('#authUser');

        // Refresh crawler and fill in credentials
        $crawler = $this->client->refreshCrawler();

        // Type username into authUser field
        $userField = $crawler->filter('#authUser');
        $userField->sendKeys($username);

        // Type password into clearPass field
        $passField = $crawler->filter('#clearPass');
        $passField->sendKeys($password);

        // Submit the login form
        $form = $crawler->filter('#login_form');
        $form->submit();

        // Wait for the main screen to load — URL leaves login.php
        $this->client->wait(30)->until(
            function ($driver) {
                $url = $driver->getCurrentURL();
                return str_contains($url, 'main_screen.php')
                    || str_contains($url, 'interface/main')
                    || (!str_contains($url, 'login.php') && !str_contains($url, 'login'));
            }
        );
    }

    /**
     * Smoke test: login with default admin credentials and verify the main page loads.
     *
     * This test is a dependency anchor — other tests declare #[Depends('testLoginAuthorized')]
     * so they are skipped if login itself is broken.
     */
    #[Test]
    public function testLoginAuthorized(): void
    {
        $this->base();

        try {
            $this->login(LoginTestData::getUsername(), LoginTestData::getPassword());

            // Verify we are no longer on the login page
            $currentUrl = $this->client->getCurrentURL();
            $this->assertStringNotContainsString(
                'login.php',
                $currentUrl,
                'After login, the URL should not be the login page'
            );
        } catch (\Throwable $e) {
            $this->client->quit();
            throw $e;
        }

        $this->client->quit();
    }
}
