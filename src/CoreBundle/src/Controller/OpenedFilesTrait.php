<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use App\CoreBundle\Repository\OpenedFileRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * The part of FileManagerTrait that remembers what each user opened: the recent files, and the position of the videos and
 * of the audios.
 *
 * Its routes read and write only the rows of the user who asks, so they need the role that opens the file manager and
 * not the one that writes files. Their paths go through FileManagerRoot, as everywhere in the file manager.
 *
 * @mixin AbstractController
 */
trait OpenedFilesTrait
{
    /** Files in the list of the recent ones */
    private const int RECENT_SHOWN = 50;
    /** Rows read to find them: the files that are no longer there are left out */
    private const int RECENT_READ = 200;

    private OpenedFileRepository $openedFiles;

    /**
     * Which root this is, for what is remembered about its files: unique among all the sites, and never changed.
     */
    protected abstract function getFileManagerKey(): string;

    private abstract function root(): FileManagerRoot;

    private abstract function checkFileOrException(string $path, bool $exists = true, $message = null): void;

    #[Required]
    public function setOpenedFiles(OpenedFileRepository $openedFiles): void
    {
        $this->openedFiles = $openedFiles;
    }

    /**
     * Where the user left a video or an audio: {position, duration} in seconds, both null when it was never played.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/position', name: 'position_get', methods: ['GET'])]
    public function fmPosition(Request $req, #[CurrentUser] User $user): Response
    {
        $path = $this->root()->path($req->query->getString('id'));
        $this->checkFileOrException($path);

        return $this->json($this->openedFiles->findPosition($user, $this->getFileManagerKey(), $path) ?? ['position' => null, 'duration' => null]);
    }

    /**
     * The positions of the files right inside the folder `id`: [{id, position, duration}], without the ones never played.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/positions', name: 'positions', methods: ['GET'])]
    public function fmPositions(Request $req, #[CurrentUser] User $user): Response
    {
        $folder = $this->root()->folder($req->query->getString('id'));

        return $this->json(array_map(
            static fn (array $file): array => ['id' => $file['path'], 'position' => $file['position'], 'duration' => $file['duration']],
            $this->openedFiles->findPositionsIn($user, $this->getFileManagerKey(), $folder),
        ));
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/position', name: 'position_post', methods: ['POST'])]
    public function fmSavePosition(Request $req, #[CurrentUser] User $user): Response
    {
        $path = $this->root()->path($req->getPayload()->getString('id'));
        $position = $req->getPayload()->getInt('position');
        $duration = $req->getPayload()->getInt('duration');
        if ($position < 0 || $duration < 1 || $position > $duration) {
            throw FileManagerException::badRequest('Invalid position.');
        }
        // The file may have been renamed or deleted while it was played
        $this->checkFileOrException($path);
        $this->openedFiles->savePosition($user, $this->getFileManagerKey(), $path, $position, $duration);

        return $this->json([]);
    }

    /**
     * The files the user opened or played last, the newest first: the entries of the listings with `position` and
     * `duration` (null when they were not played) and `opened_at`.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/recent', name: 'recent', methods: ['GET'])]
    public function fmRecent(#[CurrentUser] User $user): Response
    {
        $root = $this->root();
        $files = [];
        foreach ($this->openedFiles->findRecent($user, $this->getFileManagerKey(), self::RECENT_READ) as $opened) {
            try {
                $path = $root->path($opened['path']);
                $file = new \SplFileInfo($root->absolute($path));
                if (!$file->isFile()) {
                    continue;
                }
                $files[] = [
                    ...$this->jsonFile(Path::getDirectory($path), $file, false),
                    'position' => $opened['position'],
                    'duration' => $opened['duration'],
                    'opened_at' => $opened['updatedAt']->format(\DateTimeInterface::ATOM),
                ];
            } catch (FileManagerException) {
                // Behind a link that now leads outside
                continue;
            }
            if (count($files) === self::RECENT_SHOWN) {
                break;
            }
        }

        return $this->json($files);
    }

    /**
     * The user opened a file that is not played here.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/recent', name: 'recent_add', methods: ['POST'])]
    public function fmAddRecent(Request $req, #[CurrentUser] User $user): Response
    {
        $path = $this->root()->path($req->getPayload()->getString('id'));
        $this->checkFileOrException($path);
        $this->openedFiles->saveOpened($user, $this->getFileManagerKey(), $path);

        return $this->json([]);
    }

    /**
     * Also forgets the position of the file.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/recent/remove', name: 'recent_remove', methods: ['POST'])]
    public function fmRemoveRecent(Request $req, #[CurrentUser] User $user): Response
    {
        $path = $this->root()->path($req->getPayload()->getString('id'));
        $this->openedFiles->remove($user, $this->getFileManagerKey(), $path);

        return $this->json([]);
    }

    /**
     * Also forgets the positions of the files.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/recent/clear', name: 'recent_clear', methods: ['POST'])]
    public function fmClearRecent(#[CurrentUser] User $user): Response
    {
        $this->openedFiles->clear($user, $this->getFileManagerKey());

        return $this->json([]);
    }
}
