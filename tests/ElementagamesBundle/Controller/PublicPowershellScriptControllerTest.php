<?php

namespace App\Tests\ElementagamesBundle\Controller;

use App\ElementagamesBundle\Controller\PublicPowershellScriptController;
use App\ElementagamesBundle\Service\Pull\Importer\SilverPalaceHistoryExportImporter;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The PowerShell export script through the whole HTTP stack: public (the player runs it with `irm | iex`, without a
 * session), served as plain text, every placeholder of the template filled in.
 */
class PublicPowershellScriptControllerTest extends WebTestCase
{
    private const string PATH = '/api/elementagames/pulls/script/powershell';

    private static function gamesUrl(string $path): string
    {
        return 'https://' . static::getContainer()->getParameter('games.domain_name') . $path;
    }

    public function testAnonymousUsersGetTheScriptAsPlainText(): void
    {
        $client = static::createClient();

        $client->request('GET', self::gamesUrl(self::PATH));

        $this->assertResponseIsSuccessful();
        $response = $client->getResponse();
        self::assertSame('text/plain; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('inline; filename="export_silver_palace_pulls.ps1"', $response->headers->get('Content-Disposition'));

        $script = (string) $response->getContent();
        self::assertStringStartsWith('#Requires -Version 5.1', $script);
        self::assertDoesNotMatchRegularExpression('/__[A-Z][A-Z_]*__/', $script, 'Every placeholder is filled in');
        self::assertStringContainsString(sprintf("\$ExporterName = '%s'", SilverPalaceHistoryExportImporter::POWERSHELL_EXPORTER), $script);
        self::assertStringContainsString(sprintf("\$ScriptUrl = '%s'", self::gamesUrl(self::PATH)), $script);
        self::assertStringContainsString(sprintf("\$SiteUrl = '%s'", self::gamesUrl('/elementagames')), $script);
        self::assertStringContainsString(sprintf('irm "%s" | iex', self::gamesUrl(self::PATH)), $script, 'The help shows the command to run');
    }

    public function testTheServedScriptIsTheTemplate(): void
    {
        $client = static::createClient();

        $client->request('GET', self::gamesUrl(self::PATH));

        $template = (string) file_get_contents(dirname(__DIR__, 3) . '/src/ElementagamesBundle/resources/scripts/export_silver_palace_pulls.ps1');
        $served = (string) $client->getResponse()->getContent();
        // Same number of lines: only placeholders inside lines are replaced
        self::assertSame(substr_count($template, "\n"), substr_count($served, "\n"));
        self::assertStringContainsString('$CertificateSubject = \'CN=WebsiteValdi Silver Palace temporary proxy\'', $served);
    }

    public function testTheHelpBlockOfTheServedScriptEndsOnlyOnce(): void
    {
        $client = static::createClient();

        $client->request('GET', self::gamesUrl(self::PATH));

        // Anywhere else (in a filled-in URL, say), "#>" would end the help block early and run the rest as code
        $served = (string) $client->getResponse()->getContent();
        self::assertSame(1, substr_count($served, '#>'));
        self::assertStringContainsString("\n#>\n\n& {\n", $served);
    }

    public function testTheFilledInUrlsCannotLeaveTheirQuotes(): void
    {
        // Not reachable through a request (the router builds the URLs), so called directly
        $quoteSafe = new \ReflectionMethod(PublicPowershellScriptController::class, 'quoteSafe');

        self::assertSame('https://example.test/a%27%22%60%24%23%3C%3E', $quoteSafe->invoke(null, 'https://example.test/a\'"`$#<>'));
        $this->expectException(\RuntimeException::class);
        $quoteSafe->invoke(null, "https://example.test/a b\n");
    }

    public function testOnlyGetIsAllowed(): void
    {
        $client = static::createClient();

        $client->request('POST', self::gamesUrl(self::PATH));

        $this->assertResponseStatusCodeSame(405);
    }
}
