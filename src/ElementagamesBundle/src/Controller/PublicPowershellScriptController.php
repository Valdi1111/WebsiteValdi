<?php

namespace App\ElementagamesBundle\Controller;

use App\ElementagamesBundle\Service\Pull\Importer\SilverPalaceHistoryExportImporter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The PowerShell script exporting the Silver Palace pull history on the player's PC (see the bundle README, "PowerShell
 * export script"). Public, like the HoYoverse one: the player runs it with `irm "<url>" | iex` and should be able to
 * read it in the browser first. The script sends nothing to this site; it writes a silver-palace-exporter file that the
 * player uploads.
 */
class PublicPowershellScriptController extends AbstractController
{
    public const string SCRIPT_TEMPLATE_PATH = __DIR__ . '/../../resources/scripts/export_silver_palace_pulls.ps1';

    #[Route('/pulls/script/powershell', name: 'public_pulls_script_powershell', methods: ['GET'])]
    public function getPowershellScript(): Response
    {
        $template = file_get_contents(self::SCRIPT_TEMPLATE_PATH);
        if ($template === false) {
            throw new \RuntimeException('PowerShell script template not found.');
        }

        $script = strtr($template, [
            '__SCRIPT_URL__' => self::quoteSafe($this->generateUrl('elementagames_public_pulls_script_powershell', [], UrlGeneratorInterface::ABSOLUTE_URL)),
            '__SITE_URL__' => self::quoteSafe($this->generateUrl('games_index', ['path' => 'elementagames'], UrlGeneratorInterface::ABSOLUTE_URL)),
            '__EXPORTER_NAME__' => SilverPalaceHistoryExportImporter::POWERSHELL_EXPORTER,
        ]);

        return new Response($script, Response::HTTP_OK, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'inline; filename="export_silver_palace_pulls.ps1"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The URLs go into single-quoted PowerShell strings, into a double-quoted command and into the `<# ... #>` help
     * block: the characters that could end or expand them are percent-encoded, and anything but printable ASCII
     * (spaces and line breaks included) is refused. The router never produces them: this only keeps the script safe.
     */
    private static function quoteSafe(string $url): string
    {
        if (preg_match('/[^\x21-\x7E]/', $url) === 1) {
            throw new \RuntimeException('The PowerShell script URL holds characters that cannot go into the script.');
        }

        return strtr($url, ["'" => '%27', '"' => '%22', '`' => '%60', '$' => '%24', '#' => '%23', '<' => '%3C', '>' => '%3E']);
    }
}
