<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Message\FileManager\ExtractArchiveMessage;
use App\CoreBundle\Message\FileManager\PasteFilesMessage;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use App\CoreBundle\Model\FileManager\PartialUpload;
use App\CoreBundle\Service\FileManager\ExtractProgress;
use App\CoreBundle\Service\FileManager\FileMetadataReader;
use App\CoreBundle\Service\FileManager\FileMover;
use App\CoreBundle\Service\FileManager\FileSearcher;
use App\CoreBundle\Service\FileManager\PasteProgress;
use App\CoreBundle\Service\FileManager\ThumbnailMaker;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use SplFileInfo;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * The routes of a file manager on one folder of the server (getBaseFolder()).
 *
 * Every path and name sent by the client goes through FileManagerRoot before anything else uses it: an action never
 * joins a request value to the folder by itself.
 *
 * @mixin AbstractController
 */
trait FileManagerTrait
{
    use FileTagsTrait;
    use OpenedFilesTrait;

    private ?Filesystem $filesystem = null;
    private ?FileManagerRoot $fileManagerRoot = null;

    public static function getFileType(string $extension): string
    {
        return match (strtolower($extension)) {
            'zip', 'rar', 'tar', '7z', 'gz' => 'archive',
            'mp3', 'ogg', 'flac', 'wav', 'm4a', 'opus', 'aac' => 'audio',
            'html', 'htm', 'js', 'json', 'css', 'scss', 'sass', 'less', 'php', 'sh', 'coffee', 'txt', 'md', 'go', 'yml', 'plexmatch' => 'code',
            'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'pdf', 'djvu', 'djv' => 'document',
            'mpg', 'mp4', 'avi', 'mkv', 'ogv', 'mov', 'webm', 'm4v' => 'video',
            'png', 'jpg', 'jpeg', 'webp', 'gif', 'tiff', 'tif', 'svg', 'avif' => 'image',
            default => 'file',
        };
    }

    protected abstract function getBaseFolder(): string;

    /**
     * Role required for write actions (create, edit, rename, copy, move, delete, upload).
     * Returning null leaves write actions open to anyone who can open the file manager.
     */
    protected abstract function getFileManagerWriteRole(): ?string;

    /**
     * Whose panel shows what the worker copies and extracts.
     */
    protected abstract function getFileManagerSite(): ActivitySite;

    /**
     * Where its page is, without the open folder: the `address` that the page gives to the FileManager component.
     */
    protected abstract function getFileManagerAddress(): string;

    /**
     * @return array{id: int, name: string}|null null when it is not the one of a library
     */
    protected function getFileManagerLibrary(): ?array
    {
        return null;
    }

    private function denyAccessUnlessWriteGranted(): void
    {
        $role = $this->getFileManagerWriteRole();
        if ($role !== null) {
            $this->denyAccessUnlessGranted($role, null, 'Access Denied.');
        }
    }

    /**
     * The checked root of the file manager.
     *
     * @throws FileManagerException 503 when the folder does not exist
     */
    private function root(): FileManagerRoot
    {
        return $this->fileManagerRoot ??= new FileManagerRoot($this->getBaseFolder());
    }

    public function getFilesystem(): Filesystem
    {
        return $this->filesystem ??= $this->root()->filesystem();
    }

    private function checkFolderOrException(string $path, bool $exists = true, $message = null): void
    {
        try {
            $found = $this->getFilesystem()->directoryExists($path);
        } catch (CorruptedPathDetected $e) {
            throw FileManagerException::badRequest('The name contains characters that are not supported.', $e);
        }
        if ($exists && !$found) {
            throw FileManagerException::conflict($message ?? 'Folder not found!');
        }
        if (!$exists && $found) {
            throw FileManagerException::conflict($message ?? 'Folder already exists!');
        }
        if (!$exists) {
            $this->checkNameIsFree($path);
        }
    }

    private function checkFileOrException(string $path, bool $exists = true, $message = null): void
    {
        try {
            $found = $this->getFilesystem()->fileExists($path);
        } catch (CorruptedPathDetected $e) {
            throw FileManagerException::badRequest('The name contains characters that are not supported.', $e);
        }
        if ($exists && !$found) {
            throw FileManagerException::conflict($message ?? 'File not found!');
        }
        if (!$exists && $found) {
            throw FileManagerException::conflict($message ?? 'File already exists!');
        }
        if (!$exists) {
            $this->checkNameIsFree($path);
        }
    }

    /**
     * The name may also belong to an entry of the other kind, or to a link, which a rename would silently replace.
     */
    private function checkNameIsFree(string $path): void
    {
        if ($this->root()->isTaken($path)) {
            throw FileManagerException::conflict('This name is already in use!');
        }
    }

    /**
     * For an action that takes time. The session is locked while a request uses it (PdoSessionHandler): the other
     * requests of the user would wait for its end.
     */
    private static function closeSession(Request $req): void
    {
        if ($req->hasSession() && $req->getSession()->isStarted()) {
            $req->getSession()->save();
        }
    }

    private function fileInfo(string $path): SplFileInfo
    {
        return new SplFileInfo($this->root()->absolute($path));
    }

    public function jsonFolder(string $relativeFolder, SplFileInfo $folder, bool $response = true): JsonResponse|array
    {
        $json = [
            'id' => Path::join($relativeFolder, $folder->getFilename()) . "/",
            'key' => Path::join($relativeFolder, $folder->getFilename()),
            'title' => $folder->getFilename(),
            'date' => $folder->getCTime(),
            'type' => 'folder',
        ];
        if (!$response) {
            return $json;
        }
        return $this->json($json);
    }

    public function jsonFile(string $relativeFolder, SplFileInfo $file, bool $response = true): JsonResponse|array
    {
        $json = [
            'id' => Path::join($relativeFolder, $file->getFilename()),
            'key' => Path::join($relativeFolder, $file->getFilename()),
            'title' => $file->getFilename(),
            'size' => $file->getSize(),
            'date' => $file->getMTime(),
            'type' => self::getFileType($file->getExtension()),
            'extension' => $file->getExtension(),
        ];
        if (!$response) {
            return $json;
        }
        return $this->json($json);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function jsonWithTags(array $entry): JsonResponse
    {
        return $this->json($this->fileTags->on($this->getFileManagerKey(), [$entry])[0]);
    }

    /**
     * What is remembered about a file, or about the files of a folder, follows it to its new path.
     */
    private function follow(string $path, string $newPath): void
    {
        $this->openedFiles->move($this->getFileManagerKey(), $path, $newPath);
        $this->fileTags->move($this->getFileManagerKey(), $path, $newPath);
    }

    /**
     * Nothing is remembered about a file, or about the files of a folder, that was deleted.
     */
    private function forget(string $path): void
    {
        $this->openedFiles->forget($this->getFileManagerKey(), $path);
        $this->fileTags->forget($this->getFileManagerKey(), $path);
    }

    /**
     * The entries of an existing folder, without the links that lead outside the root and the broken ones.
     */
    private function finder(string $path): Finder
    {
        return new Finder()
            ->ignoreDotFiles(false)
            ->depth('== 0')
            ->in($this->root()->absolute($path))
            ->filter($this->root()->shows(...))
            // Not sortByCaseInsensitiveName(): it resolves the real path of every entry
            ->sort(static fn (SplFileInfo $a, SplFileInfo $b): int => strcasecmp($a->getFilename(), $b->getFilename()));
    }

    /**
     * @param list<string> $linkedFrom real paths of the folders whose links were followed to get here
     */
    private function listDirectories(string $path, int $depth = -1, bool $ignoreLastLevelLeaves = false, array $linkedFrom = []): array
    {
        $finder = $this->finder($path)->directories();
        $folders = [];
        foreach ($finder as $folder) {
            $serialized = $this->jsonFolder($path, $folder, false);
            $childPath = Path::join($path, $folder->getFilename());
            $childLinkedFrom = $linkedFrom;
            if ($folder->isLink()) {
                $childLinkedFrom[] = (string) realpath($folder->getPath());
                if ($this->leadsBack((string) realpath($folder->getPathname()), $childLinkedFrom)) {
                    // Shown, but not entered: the tree would have no end
                    $folders[] = [...$serialized, 'children' => [], 'isLeaf' => true];
                    continue;
                }
            }
            if ($depth === -1 || $depth > 0) {
                $serialized['children'] = $this->listDirectories($childPath, $depth === -1 ? -1 : $depth - 1, $ignoreLastLevelLeaves, $childLinkedFrom);
                $serialized['isLeaf'] = empty($serialized['children']);
            } else {
                $serialized['children'] = [];
                $serialized['isLeaf'] = $ignoreLastLevelLeaves || !$this->finder($childPath)->directories()->hasResults();
            }
            $folders[] = $serialized;
        }
        return $folders;
    }

    /**
     * Whether the target of a link is one of the folders already gone through, or contains one of them.
     *
     * @param list<string> $linkedFrom
     */
    private function leadsBack(string $target, array $linkedFrom): bool
    {
        return array_any($linkedFrom, static fn (string $folder): bool => str_starts_with($folder . '/', $target . '/'));
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/folders', name: 'folders', methods: ['GET'])]
    public function fmFolders(Request $req): Response
    {
        $folders = $this->listDirectories(
            $this->root()->folder($req->query->getString('id', '/')),
            $req->query->getInt('depth', -1),
            $req->query->getBoolean('ignoreLastLevelLeaves')
        );
        return $this->json($folders);
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/files', name: 'files', methods: ['GET'])]
    public function fmFiles(Request $req): Response
    {
        $path = $this->root()->folder($req->query->getString('id'));
        $search = $req->query->getString('search');
        $folders = [];
        $files = [];
        // One pass for both: every entry of a long folder is looked at once
        foreach ($this->finder($path) as $entry) {
            if ($entry->isDir()) {
                // A search looks for files only
                if ($search === '') {
                    $folders[] = $this->jsonFolder($path, $entry, false);
                }
            } elseif ($entry->isFile() && ($search === '' || mb_stripos($entry->getFilename(), $search) !== false)) {
                $files[] = $this->jsonFile($path, $entry, false);
            }
        }
        return $this->json($this->fileTags->on($this->getFileManagerKey(), [...$folders, ...$files], $path));
    }

    /**
     * The files and folders below the folder `id` with every word of `q` in their name or in the folders above, at least
     * one in the name, the best matches first (FileSearcher). `total` counts them all, `truncated` says that some are left out, `incomplete` that the time
     * ended before every folder was read.
     *
     * With `tags`, the ids of some tags ("3,7"), only the entries that have all of them, and `q` can be left out. `missing`
     * is then how many entries with these tags are no longer there.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/search', name: 'search', methods: ['GET'])]
    public function fmSearch(Request $req, FileSearcher $searcher): Response
    {
        $path = $this->root()->folder($req->query->getString('id'));
        $text = $req->query->getString('q');
        $tags = array_values(array_unique(array_filter(array_map(intval(...), explode(',', $req->query->getString('tags'))))));
        self::closeSession($req);

        $result = $tags === []
            ? $searcher->search($this->root(), $path, $text)
            : $searcher->among($this->root(), $path, $this->fileTags->pathsWith($this->getFileManagerKey(), $tags), $text === '' ? null : $text);
        $entries = [];
        foreach ($result->entries as ['folder' => $folder, 'entry' => $entry, 'isFolder' => $isFolder]) {
            try {
                $entries[] = $isFolder ? $this->jsonFolder($folder, $entry, false) : $this->jsonFile($folder, $entry, false);
            } catch (\RuntimeException) {
                // Deleted meanwhile
            }
        }

        return $this->json([
            'entries' => $this->fileTags->on($this->getFileManagerKey(), $entries),
            'total' => $result->total,
            'truncated' => $result->isTruncated(),
            'incomplete' => $result->incomplete,
            'missing' => $result->missing,
        ]);
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/info', name: 'info', methods: ['GET'])]
    public function fmInfo(Request $req, FileMetadataReader $metadataReader): Response
    {
        $folder = $this->root()->absolute($this->root()->folder($req->query->getString('id')));
        $free = disk_free_space($folder);
        $total = disk_total_space($folder);
        return $this->json([
            'stats' => [
                'free' => $free,
                'total' => $total,
                'used' => $total - $free,
            ],
            'features' => [
                'preview' => [
                    'document' => true,
                    'image' => true,
                ],
                'meta' => $metadataReader->supportedTypes(),
            ],
        ]);
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/meta', name: 'meta', methods: ['GET'])]
    public function fmMeta(Request $req, FileMetadataReader $metadataReader): Response
    {
        $path = $this->root()->path($req->query->getString('id'));
        $this->checkFileOrException($path);
        $file = new File($this->root()->absolute($path));
        $type = self::getFileType($file->getExtension());

        return $this->json($metadataReader->read($file->getPathname(), $type));
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/make-folder', name: 'make_folder', methods: ['POST'])]
    public function fmMakeFolder(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $path = $this->root()->path($req->getPayload()->getString('id'));
        $newPath = $this->root()->child($path, $req->getPayload()->getString('name'));

        // Ensure the folder does not already exist
        $this->checkFolderOrException($newPath, false);

        // Create the directory on the filesystem
        try {
            $this->getFilesystem()->createDirectory($newPath);
        } catch (FilesystemException $e) {
            throw new HttpException(500, "Error creating folder", $e);
        }

        return $this->jsonFolder($path, $this->fileInfo($newPath));
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/make-file', name: 'make_file', methods: ['POST'])]
    public function fmMakeFile(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $path = $this->root()->path($req->getPayload()->getString('id'));
        $newPath = $this->root()->child($path, $req->getPayload()->getString('name'));

        // Ensure the file does not already exist
        $this->checkFileOrException($newPath, false);

        // Create an empty file on the filesystem
        try {
            $this->getFilesystem()->write($newPath, "");
        } catch (FilesystemException $e) {
            throw new HttpException(500, "Error creating file", $e);
        }

        return $this->jsonFile($path, $this->fileInfo($newPath));
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/direct', name: 'direct', methods: ['GET'])]
    public function fmDirect(Request $req): Response
    {
        $path = $this->root()->path($req->query->getString('id'));
        $this->checkFileOrException($path);
        $download = $req->query->getBoolean('download');
        return $this->file(
            new File($this->root()->absolute($path)),
            disposition: $download ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE
        );
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/preview', name: 'preview', methods: ['GET'])]
    public function fmPreview(Request $req): Response
    {
        $path = $this->root()->path($req->query->getString('id'));
        $this->checkFileOrException($path);
        $width = $req->query->getInt('width');
        $height = $req->query->getInt('height');
        return $this->file(
            new File($this->root()->absolute($path)),
            disposition: ResponseHeaderBag::DISPOSITION_INLINE
        );
    }

    /**
     * The thumbnail of an image or a video, a 404 without a body when it has none. The page adds the size and the time of
     * the file to the address (`v`), so the browser keeps the answer and does not ask again. A 503 with a `Retry-After`,
     * which it does not keep, while the server makes the ones of other files.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/thumbnail', name: 'thumbnail', methods: ['GET'])]
    public function fmThumbnail(Request $req, ThumbnailMaker $thumbnails): Response
    {
        $path = $this->root()->path($req->query->getString('id'));
        $this->checkFileOrException($path);
        self::closeSession($req);
        $thumbnail = $thumbnails->get($this->root()->absolute($path), self::getFileType(Path::getExtension($path)));

        $response = $thumbnail === null
            ? new Response(status: Response::HTTP_NOT_FOUND)
            : new Response($thumbnail, headers: ['Content-Type' => 'image/webp']);
        $response->setPrivate()->setMaxAge($thumbnail === null ? ThumbnailMaker::KEEP_FAILURE_SECONDS : ThumbnailMaker::KEEP_SECONDS);
        // Symfony makes every answer that used the session expire at once
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/text', name: 'text_get', methods: ['GET'])]
    public function fmTextGet(Request $req): Response
    {
        $path = $this->root()->path($req->query->getString('id'));
        $this->checkFileOrException($path);
        try {
            $content = $this->getFilesystem()->read($path);
        } catch (FilesystemException $e) {
            throw new HttpException(500, "Error reading file", $e);
        }
        return new Response($content);
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/text', name: 'text_post', methods: ['POST'])]
    public function fmTextPost(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $path = $this->root()->path($req->getPayload()->getString('id'));
        $content = $req->getPayload()->get('content');
        $this->checkFileOrException($path);
        try {
            $this->getFilesystem()->write($path, $content);
        } catch (FilesystemException $e) {
            throw new HttpException(500, "Error writing file", $e);
        }
        return $this->jsonFile(Path::getDirectory($path), $this->fileInfo($path));
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/icons/{skin}/{size}/{type}/{name}', name: 'icons_skin', methods: ['GET'])]
    #[Route('/icons/{size}/{type}/{name}', name: 'icons', methods: ['GET'])]
    public function fmIcons(Request $req, string $size, string $type, string $name): Response
    {
        $file = new File("bundles/core/file-manager/icons/$size/$name", false);
        if ($file->isFile()) {
            return $this->file($file, $file->getFilename());
        }
        $file = new File("bundles/core/file-manager/icons/$size/types/$type.svg", false);
        if ($file->isFile()) {
            return $this->file($file, $file->getFilename());
        }
        return $this->file($file, $file->getFilename());
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/rename-folder', name: 'rename_folder', methods: ['POST'])]
    public function fmRenameFolder(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $path = $this->root()->entry($req->getPayload()->getString('id'));
        $name = $req->getPayload()->getString('name');

        // Ensure source directory exists
        $this->checkFolderOrException($path);

        $folder = Path::getDirectory($path);
        $newPath = $this->root()->child($folder, $name);
        $currentName = basename($path);

        // Perform rename only if the new name differs from the current one
        if ($currentName !== $name) {
            // Ensure no directory with the target name already exists
            $this->checkFolderOrException($newPath, false);
            try {
                $this->getFilesystem()->move($path, $newPath);
            } catch (FilesystemException $e) {
                throw new HttpException(500, "Error renaming folder", $e);
            }
            $this->follow($path, $newPath);
        }

        return $this->jsonWithTags($this->jsonFolder($folder, $this->fileInfo($newPath), false));
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/rename-file', name: 'rename_file', methods: ['POST'])]
    public function fmRenameFile(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $path = $this->root()->entry($req->getPayload()->getString('id'));
        $name = $req->getPayload()->getString('name');

        // Ensure source file exists
        $this->checkFileOrException($path);

        $folder = Path::getDirectory($path);
        $newPath = $this->root()->child($folder, $name);
        $currentName = basename($path);

        // Perform rename only if the new name differs from the current one
        if ($currentName !== $name) {
            // Ensure no file with the target name already exists
            $this->checkFileOrException($newPath, false);
            try {
                $this->getFilesystem()->move($path, $newPath);
            } catch (FilesystemException $e) {
                throw new HttpException(500, "Error renaming file", $e);
            }
            $this->follow($path, $newPath);
        }

        return $this->jsonWithTags($this->jsonFile($folder, $this->fileInfo($newPath), false));
    }

    /**
     * "Paste": copies or moves files into the folder `to`. A move on the same disk is a rename, done here. All the rest is
     * one operation of the files_async worker, which the panel of the site shows: a large file takes minutes.
     *
     * {moved: [{id, file}], refused: [{id, reason}], queued}: the files moved here, each with its new entry, the ones left
     * where they are, and whether the worker has the others.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/paste', name: 'paste', methods: ['POST'])]
    public function fmPaste(Request $req, FileMover $mover, PasteProgress $pastes, MessageBusInterface $bus): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $payload = $req->getPayload();
        $action = $payload->getString('action');
        $files = $payload->all('files');
        if (!in_array($action, ['copy', 'move'], true) || $files === [] || !array_all($files, static fn (mixed $file): bool => is_string($file))) {
            throw FileManagerException::badRequest('Nothing to paste.');
        }
        $paths = array_unique(array_map($this->root()->entry(...), $files));
        $to = $this->root()->path($payload->getString('to'));
        $this->checkFolderOrException($to, message: 'Destination folder not found!');
        self::closeSession($req);

        $renames = $sizes = $moved = $refused = [];
        foreach ($paths as $path) {
            try {
                $this->checkFileOrException($path);
                if ($action === 'move' && $mover->isOnTheDiskOf($this->root(), $path, $to)) {
                    $renames[] = $path;
                } else {
                    if ($action === 'move') {
                        $mover->checkName($this->root(), $path, $to);
                    }
                    $sizes[$path] = (int) filesize($this->root()->absolute($path));
                }
            } catch (FileManagerException $e) {
                $refused[] = ['id' => $path, 'reason' => $e->getMessage()];
            }
        }
        if ($sizes !== []) {
            // Before anything is moved: this one refuses them all
            $mover->checkRoom($this->root(), $to, array_sum($sizes));
        }

        foreach ($renames as $path) {
            try {
                $newPath = $mover->rename($this->root(), $this->getFileManagerKey(), $path, $to);
                $moved[$path] = $this->jsonFile($to, $this->fileInfo($newPath), false);
            } catch (FileManagerException $e) {
                $refused[] = ['id' => $path, 'reason' => $e->getMessage()];
            }
        }
        if ($sizes !== []) {
            $paste = new PasteFilesMessage(
                id: Uuid::v4()->toRfc4122(),
                site: $this->getFileManagerSite(),
                library: $this->getFileManagerLibrary(),
                address: $this->getFileManagerAddress(),
                folder: $this->getBaseFolder(),
                fileManager: $this->getFileManagerKey(),
                move: $action === 'move',
                files: $sizes,
                to: $to,
                disk: $mover->diskOf($this->root(), $to),
            );
            $pastes->of($paste)->queue();
            $bus->dispatch($paste);
        }

        $files = $this->fileTags->on($this->getFileManagerKey(), array_values($moved));

        return $this->json([
            'moved' => array_map(static fn (string $path, array $file): array => ['id' => $path, 'file' => $file], array_keys($moved), $files),
            'refused' => $refused,
            'queued' => $sizes !== [],
        ]);
    }

    /**
     * "Extract" of a .zip file, next to it. The worker opens the archive, and the panel of the site says what is wrong
     * with it (ArchiveExtractor).
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/extract', name: 'extract', methods: ['POST'])]
    public function fmExtract(Request $req, ExtractProgress $extractions, MessageBusInterface $bus): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $path = $this->root()->entry($req->getPayload()->getString('id'));
        $this->checkFileOrException($path);
        if (!Path::hasExtension($path, 'zip', true)) {
            throw FileManagerException::badRequest('Only a .zip file can be extracted.');
        }
        $extraction = new ExtractArchiveMessage(
            id: Uuid::v4()->toRfc4122(),
            site: $this->getFileManagerSite(),
            library: $this->getFileManagerLibrary(),
            address: $this->getFileManagerAddress(),
            folder: $this->getBaseFolder(),
            archive: $path,
        );
        $extractions->of($extraction)->queue();
        $bus->dispatch($extraction);

        return $this->json([]);
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/delete-folder', name: 'delete_folder', methods: ['POST'])]
    public function fmDeleteFolder(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $path = $this->root()->entry($req->getPayload()->getString('id'));

        // Ensure the folder exists before attempting deletion
        $this->checkFolderOrException($path);

        // Recursively delete the directory and its contents. A link is deleted and never what it points to: the
        // adapter does so for the links inside the folder, but would empty the target when the folder itself is one
        try {
            if ($this->root()->isLink($path)) {
                $this->getFilesystem()->delete($path);
            } else {
                $this->getFilesystem()->deleteDirectory($path);
            }
        } catch (FilesystemException $e) {
            throw new HttpException(500, "Error deleting folder", $e);
        }
        $this->forget($path);

        return $this->json([]);
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/delete-file', name: 'delete_file', methods: ['POST'])]
    public function fmDeleteFile(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $path = $this->root()->entry($req->getPayload()->getString('id'));

        // Ensure the file exists before attempting deletion
        $this->checkFileOrException($path);

        // Delete the file from the filesystem
        try {
            $this->getFilesystem()->delete($path);
        } catch (FilesystemException $e) {
            throw new HttpException(500, "Error deleting file", $e);
        }
        $this->forget($path);

        return $this->json([]);
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/upload', name: 'upload', methods: ['POST'])]
    public function fmUpload(Request $req, LockFactory $lockFactory): Response
    {
        $this->denyAccessUnlessWriteGranted();

        // First of all: PHP drops every field of a request over post_max_size
        $upload = self::uploadedFile($req);
        $newPath = $this->uploadPath($req);

        // Ensure no file exists at destination to prevent accidental overwrites
        $this->checkFileOrException($newPath, false);

        self::closeSession($req);
        try {
            $this->prepareUpload($newPath, $upload->getSize());
            $this->takeName($lockFactory, $newPath, function () use ($upload, $newPath): void {
                $stream = fopen($upload->getPathname(), 'rb');
                $this->getFilesystem()->writeStream($newPath, $stream);
                fclose($stream);
            });
        } catch (FilesystemException $e) {
            throw new HttpException(500, "Error uploading file", $e);
        }

        return $this->json([]);
    }

    /**
     * One part of a file over the size PHP takes in one request. The page sends the parts in order, each with the name of
     * the upload, its place in the file (`offset`) and the size of the whole file: the last one puts the file in its
     * folder. The same part can be sent again.
     */
    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/upload-part', name: 'upload_part', methods: ['POST'])]
    public function fmUploadPart(Request $req, LockFactory $lockFactory): Response
    {
        $this->denyAccessUnlessWriteGranted();

        $payload = $req->getPayload();
        $newPath = $this->uploadPath($req);
        $upload = $this->partialUpload($req, $newPath);

        $part = self::uploadedFile($req);
        $offset = $payload->getInt('offset');
        $size = $payload->getInt('size');
        if ($offset < 0 || $offset + $part->getSize() > $size) {
            throw FileManagerException::badRequest('This part is not inside the file.');
        }
        self::closeSession($req);
        try {
            // At every part, and not only at the end: the name may have been taken since the first one
            $this->checkFileOrException($newPath, false);
            if ($offset === 0) {
                $this->prepareUpload($newPath, $size);
                $upload->start();
            }
            if ($upload->append($offset, $part) === $size) {
                $this->takeName($lockFactory, $newPath, static fn () => $upload->finish($newPath));
            }
        } catch (FilesystemException $e) {
            throw new HttpException(500, "Error uploading file", $e);
        } catch (FileManagerException $e) {
            // The answer to the last part was lost, and the page sent it again: the name is taken by this same file
            if (!$upload->isFinished($newPath, $offset, $part)) {
                throw $e;
            }
        }

        return $this->json([]);
    }

    #[IsGranted('ROLE_USER', null, 'Access Denied.')]
    #[Route('/upload-cancel', name: 'upload_cancel', methods: ['POST'])]
    public function fmUploadCancel(Request $req): Response
    {
        $this->denyAccessUnlessWriteGranted();

        try {
            $this->partialUpload($req, $this->uploadPath($req))->cancel();
        } catch (FilesystemException $e) {
            throw new HttpException(500, "Error cancelling the upload", $e);
        }

        return $this->json([]);
    }

    /**
     * Where an uploaded file goes: its name, with its sub-folders when a whole folder is uploaded, in the open folder.
     */
    private function uploadPath(Request $req): string
    {
        $folder = $this->root()->path($req->query->getString('id'));

        return $this->root()->descendant($folder, $req->getPayload()->getString('original_path'));
    }

    private function partialUpload(Request $req, string $path): PartialUpload
    {
        return new PartialUpload(
            $this->root(),
            $this->getFilesystem(),
            $req->getPayload()->getString('upload'),
            PartialUpload::folderOn($this->root(), $this->existingFolder($path)),
        );
    }

    private static function uploadedFile(Request $req): UploadedFile
    {
        /** @var UploadedFile|null $file */
        $file = $req->files->get('file');
        if (!$file?->isValid()) {
            // PHP marks a file over upload_max_filesize, and drops the whole body of a request over post_max_size
            $max = UploadedFile::getMaxFilesize();
            throw ($file === null ? (int) $req->headers->get('Content-Length') > $max : $file->getError() === UPLOAD_ERR_INI_SIZE)
                ? new FileManagerException(sprintf('The file is too large: %d MB at most.', $max / 1024 ** 2), Response::HTTP_REQUEST_ENTITY_TOO_LARGE)
                : FileManagerException::badRequest('The file did not arrive whole: try again.');
        }

        return $file;
    }

    /**
     * Checks that a new file can be put in its folder, and makes room for it.
     *
     * @throws FilesystemException
     */
    private function prepareUpload(string $path, int $size): void
    {
        $folder = $this->existingFolder($path);
        if (!is_dir($this->root()->absolute($folder)) || !is_writable($this->root()->absolute($folder))) {
            throw FileManagerException::conflict(sprintf('The server cannot write in the folder "%s".', $folder));
        }

        PartialUpload::removeAbandoned($this->getFilesystem(), PartialUpload::folderOn($this->root(), $folder));
        if (disk_free_space($this->root()->absolute($folder)) < $size) {
            throw FileManagerException::conflict('There is not enough free space on the disk for this file.');
        }
    }

    /**
     * The nearest folder of a new file that exists: the ones of an uploaded folder are made with the file.
     */
    private function existingFolder(string $path): string
    {
        do {
            $path = Path::getDirectory($path);
        } while (!file_exists($this->root()->absolute($path)));

        return $path;
    }

    /**
     * Puts an uploaded file in its place, if the name is still free. Two uploads that end together take turns.
     *
     * @param \Closure(): void $put
     */
    private function takeName(LockFactory $lockFactory, string $path, \Closure $put): void
    {
        $lock = $lockFactory->createLock($this->root()->lockOf($path));
        $lock->acquire(true);
        try {
            $this->checkFileOrException($path, false);
            $put();
        } finally {
            $lock->release();
        }
    }

}
