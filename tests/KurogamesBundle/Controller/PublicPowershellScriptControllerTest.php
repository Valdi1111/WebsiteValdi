<?php

namespace App\Tests\KurogamesBundle\Controller;

use App\KurogamesBundle\Controller\PublicPowershellScriptController;
use App\KurogamesBundle\Model\ConveneUrl;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The PowerShell script that finds the convene history link: served without a session, and holding the decoding
 * of the game log.
 */
class PublicPowershellScriptControllerTest extends WebTestCase
{
    public function testTheScriptIsServedWithoutAuthentication(): void
    {
        $client = static::createClient();
        $domain = (string) static::getContainer()->getParameter('games.domain_name');

        // No logged-in user: "irm ... | iex" has no session of the site
        $client->request('GET', '/api/kurogames/pulls/script/powershell', server: ['HTTP_HOST' => $domain, 'HTTPS' => 'on']);

        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/plain; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame((string) file_get_contents(PublicPowershellScriptController::SCRIPT_PATH), $response->getContent());
        $this->assertSame('kurogames_public_pulls_script_powershell', $client->getRequest()->attributes->get('_route'));
    }

    public function testTheControllerAsksForNoRole(): void
    {
        $class = new \ReflectionClass(PublicPowershellScriptController::class);

        $this->assertSame([], $class->getAttributes(IsGranted::class));
        $this->assertSame([], $class->getMethod('getPowershellScript')->getAttributes(IsGranted::class));
    }

    public function testTheScriptDecodesTheLogAndTakesTheLastLink(): void
    {
        $script = (string) file_get_contents(PublicPowershellScriptController::SCRIPT_PATH);

        // XOR obfuscation of Client.log: odd bytes with 0xA5, even bytes with 0xEF, told by the decoded UTF-8 BOM
        $this->assertStringContainsString('(value & 1) == 1 ? value ^ 0xA5 : value ^ 0xEF', $script);
        $this->assertStringContainsString('Decode(data[0]) == 0xEF && Decode(data[1]) == 0xBB && Decode(data[2]) == 0xBF', $script);
        // The game keeps the log open
        $this->assertStringContainsString('FileShare.ReadWrite', $script);
        $this->assertStringContainsString('matches[matches.Count - 1]', $script, 'The last link of the log');

        $this->assertStringContainsString('https://aki-gm-resources(-oversea)?\.aki-game\.(net|com)/aki/gacha/index\.html#/record[^"\s,]*', $script);
        $this->assertStringContainsString('Client\Saved\Logs\Client.log', $script);
        $this->assertStringContainsString('KRSDKWebView\debug.log', $script);
        $this->assertStringContainsString('Shell\MuiCache', $script);
        $this->assertStringContainsString('FirewallPolicy\FirewallRules', $script);
        $this->assertStringContainsString('WutheringWavesj3oFh', $script);
        $this->assertStringContainsString('[switch]$NoClipboard', $script);
        $this->assertStringContainsString('Set-Clipboard', $script);
        $this->assertStringContainsString('Open the Convene History in game first', $script);
        $this->assertStringContainsString("'(record_id=)[^&]*', '\$1***'", $script, 'The printed link is masked');

        // Windows PowerShell 5.1 reads a file without BOM as ANSI: ASCII only, and no C# newer than version 5
        $this->assertSame(1, preg_match('/^[\x09\x0A\x20-\x7E]*$/', $script), 'ASCII only, LF line ends');
        $this->assertStringNotContainsString('$"', $script);
        $this->assertStringNotContainsString('?.', $script);
        // Piped to Invoke-Expression in the session of the user: no exit, no session-wide preference
        $this->assertSame(0, preg_match('/^\s*exit\b/mi', $script));
    }

    /**
     * The web view log often stopped being written long ago and holds an expired link: Client.log is read first,
     * and debug.log only when Client.log has no link and debug.log is the newer file.
     */
    public function testClientLogIsReadBeforeTheWebViewLog(): void
    {
        $script = (string) file_get_contents(PublicPowershellScriptController::SCRIPT_PATH);

        $clientRead = strpos($script, 'if ($hasClientLog) { $result = Read-LastUrl $clientLog }');
        $fallback = strpos($script, 'if ($null -eq $result -and $hasDebugLog) {');
        $newerCheck = strpos($script, '$debugIsNewer = (Get-Item -LiteralPath $debugLog).LastWriteTime -gt (Get-Item -LiteralPath $clientLog).LastWriteTime');
        $debugRead = strpos($script, 'if ($debugIsNewer) { $result = Read-LastUrl $debugLog }');

        $this->assertNotFalse($clientRead);
        $this->assertNotFalse($fallback);
        $this->assertNotFalse($newerCheck);
        $this->assertNotFalse($debugRead);
        $this->assertTrue($clientRead < $fallback && $fallback < $newerCheck && $newerCheck < $debugRead);
        $this->assertSame(1, substr_count($script, 'Read-LastUrl $debugLog'));
    }

    /**
     * Join-Path fails on a path whose drive is missing, which is a terminating error under
     * $ErrorActionPreference = 'Stop': paths are joined as text, and a missing drive gets its own message.
     */
    public function testAPathOnAMissingDriveGetsAClearMessage(): void
    {
        $script = (string) file_get_contents(PublicPowershellScriptController::SCRIPT_PATH);

        $this->assertStringContainsString("\$ErrorActionPreference = 'Stop'", $script);
        $this->assertSame(0, preg_match('/^[^#\n]*\bJoin-Path\b/m', $script), 'No Join-Path call');
        $this->assertStringContainsString('[System.IO.Path]::Combine($parent, $child)', $script);
        $this->assertSame(2, substr_count($script, '$missingDrive = Get-MissingDrive'), 'Checked for -GamePath and for the typed folder');
        $this->assertStringContainsString('does not exist or is not connected.', $script);
    }

    public function testTheRegexOfTheScriptMatchesWhatTheBackendAccepts(): void
    {
        $pattern = '~https://aki-gm-resources(-oversea)?\.aki-game\.(net|com)/aki/gacha/index\.html#/record[^"\s,]*~';
        $url = 'https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?svr_id=6eb2a235b30d05efd77bedb5cf60999e&player_id=600000001&lang=en&gacha_id=100090&gacha_type=1&svr_area=global&record_id=abcdef0123456789abcdef0123456789&resources_id=2201774cb7cb97d55e18c6a1e4d166ce&platform=PC';

        $this->assertSame(1, preg_match($pattern, 'LogHttp: url: "'.$url.'", verb', $matches));
        $this->assertSame($url, $matches[0]);
        $this->assertSame('600000001', ConveneUrl::fromString($matches[0])->playerId);
    }
}
