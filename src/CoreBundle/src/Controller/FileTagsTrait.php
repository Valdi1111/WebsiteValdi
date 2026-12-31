<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use App\CoreBundle\Service\FileManager\FileTags;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * The part of FileManagerTrait with the tags of the files and folders. The tags are the same for every user, so changing
 * them needs the role that writes files.
 *
 * @mixin AbstractController
 */
trait FileTagsTrait
{
    private FileTags $fileTags;

    protected abstract function getFileManagerKey(): string;

    private abstract function root(): FileManagerRoot;

    private abstract function denyAccessUnlessWriteGranted(): void;

    #[Required]
    public function setFileTags(FileTags $fileTags): void
    {
        $this->fileTags = $fileTags;
    }

    /**
     * The tags of the file manager by name: [{id, name, color, count}].
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/tags', name: 'tags', methods: ['GET'])]
    public function fmTags(): Response
    {
        $this->root();

        return $this->json($this->fileTags->all($this->getFileManagerKey()));
    }

    /**
     * Changes the tags of `files`: `add` has names, and a tag that does not exist is made, `remove` has ids.
     *
     * {tags, files: [{key, tags}]}: all the tags, as in fmTags(), and the ids of the ones that each file has now.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/tags/change', name: 'tags_change', methods: ['POST'])]
    public function fmChangeTags(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $payload = $req->getPayload();
        $files = $payload->all('files');
        $add = $payload->all('add');
        $remove = $payload->all('remove');
        if ($files === [] || !array_all([...$files, ...$add], static fn (mixed $text): bool => is_string($text)) || !array_all($remove, static fn (mixed $id): bool => is_int($id))) {
            throw FileManagerException::badRequest('Nothing to tag.');
        }
        $paths = array_values(array_unique(array_map($this->root()->entry(...), $files)));
        foreach ($paths as $path) {
            if ($add !== [] && !file_exists($this->root()->absolute($path))) {
                throw FileManagerException::conflict(sprintf('"%s" is no longer there.', basename($path)));
            }
        }
        $this->fileTags->change($this->getFileManagerKey(), $paths, array_values($add), array_values($remove));

        return $this->json([
            'tags' => $this->fileTags->all($this->getFileManagerKey()),
            'files' => $this->fileTags->on($this->getFileManagerKey(), array_map(static fn (string $path): array => ['key' => $path], $paths)),
        ]);
    }

    /**
     * Changes the name and the color of the tag `tag`. Answers as fmTags().
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/tags/edit', name: 'tags_edit', methods: ['POST'])]
    public function fmEditTag(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();
        $this->root();

        $payload = $req->getPayload();
        $this->fileTags->edit($this->getFileManagerKey(), $payload->getInt('tag'), $payload->getString('name'), $payload->getString('color'));

        return $this->json($this->fileTags->all($this->getFileManagerKey()));
    }

    /**
     * Deletes the tag `tag` and takes it off every file. Answers as fmTags().
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/tags/delete', name: 'tags_delete', methods: ['POST'])]
    public function fmDeleteTag(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();
        $this->root();

        $this->fileTags->delete($this->getFileManagerKey(), $req->getPayload()->getInt('tag'));

        return $this->json($this->fileTags->all($this->getFileManagerKey()));
    }
}
