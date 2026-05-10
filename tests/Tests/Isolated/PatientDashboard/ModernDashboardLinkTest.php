<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PatientDashboard;

use PHPUnit\Framework\TestCase;

final class ModernDashboardLinkTest extends TestCase
{
    public function testDashboardHeaderBuildsPatientScopedModernDashboardEntryPoint(): void
    {
        $root = dirname(__DIR__, 4);
        $php = file_get_contents($root . '/interface/patient_file/summary/demographics.php');

        self::assertIsString($php);
        self::assertStringContainsString('MODERN_PATIENT_DASHBOARD_URL', $php);
        self::assertStringContainsString('RAILWAY_SERVICE_OPENEMR_DASHBOARD_URL', $php);
        self::assertStringContainsString('/api/auth/login?return_to=', $php);
        self::assertStringContainsString('/patient/', $php);
        self::assertStringContainsString('data-testid="classic-modern-dashboard-switch"', $php);
        self::assertStringContainsString('data-testid="classic-dashboard-active"', $php);
        self::assertStringContainsString('data-testid="modern-patient-dashboard-link"', $php);
        self::assertStringContainsString('Classic', $php);
        self::assertStringContainsString('Modern', $php);
    }

    public function testClinicalCopilotPanelSupportsDashboardAutoOpenFlag(): void
    {
        $root = dirname(__DIR__, 4);
        $twig = file_get_contents($root . '/templates/patient/copilot/panel.html.twig');

        self::assertIsString($twig);
        self::assertStringContainsString('open_copilot', $twig);
        self::assertStringContainsString('#clinical-copilot', $twig);
        self::assertStringContainsString('CP._shouldAutoOpen', $twig);
    }

    public function testOAuthProviderUsesCsrfCompatibilityWithoutControllerOverlay(): void
    {
        $root = dirname(__DIR__, 4);
        $csrf = file_get_contents($root . '/src/Common/Csrf/CsrfUtils.php');
        $dockerfile = file_get_contents($root . '/Dockerfile');

        self::assertIsString($csrf);
        self::assertIsString($dockerfile);
        self::assertStringContainsString('src/Common/Csrf/CsrfUtils.php', $dockerfile);
        self::assertStringContainsString('base-image OpenEMR 8.x order', $csrf);
        self::assertStringContainsString('SessionInterface|string|null $subject', $csrf);
        self::assertStringContainsString('SessionInterface|string|null $sessionOrSubject', $csrf);
        self::assertStringNotContainsString('src/RestControllers/AuthorizationController.php', $dockerfile);
        self::assertStringNotContainsString('src/Common/Auth/OpenIDConnect/Repositories/ClientRepository.php', $dockerfile);
    }
}
