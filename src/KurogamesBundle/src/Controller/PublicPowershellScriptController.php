<?php

namespace App\KurogamesBundle\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves the PowerShell script that finds the convene history link in the log of the game.
 *
 * Public on purpose (no role): it is downloaded by "irm ... | iex" from a terminal, without the session of the
 * site. The script is static, reads the log locally and sends nothing anywhere.
 */
class PublicPowershellScriptController extends AbstractController
{
    public const string SCRIPT_PATH = __DIR__.'/../../resources/scripts/extract_convene_url.ps1';

    #[Route('/pulls/script/powershell', name: 'public_pulls_script_powershell', methods: ['GET'])]
    public function getPowershellScript(): Response
    {
        $script = @file_get_contents(self::SCRIPT_PATH);
        if (false === $script) {
            throw new \RuntimeException('PowerShell script not found.');
        }

        return new Response($script, Response::HTTP_OK, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
