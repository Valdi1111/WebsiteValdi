<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\MangaBundle\Model\Api\PartsInput;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Service\Convert\ConversionProgress;
use App\MangaBundle\Service\Convert\PartConverter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Convert to CBZ" of the admins, for the .cbr of a library.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/convert', name: 'api_libraries_id_convert_', requirements: ['library' => '\d+'], format: 'json')]
class ApiConvertController extends AbstractController
{
    use LibraryRouteTrait;

    /**
     * {conversion}: the last one (ConversionProgress), null when there was none in the last day. The page asks again while
     * its status is "queued" or "running".
     */
    #[Route('', name: 'get', methods: ['GET'])]
    public function get(ConversionProgress $progress): Response
    {
        return $this->json(['conversion' => $progress->of($this->library)->get()]);
    }

    /**
     * Queues a conversion and answers its state. 409 while another one waits or runs.
     */
    #[Route('', name: 'start', methods: ['POST'])]
    public function start(#[MapRequestPayload] PartsInput $input, PartRepository $partRepository, PartConverter $converter): Response
    {
        $conversion = $converter->start($this->library, $partRepository->findInLibrary($this->library, $input->parts));

        return $this->json(['conversion' => $conversion], Response::HTTP_ACCEPTED);
    }
}
