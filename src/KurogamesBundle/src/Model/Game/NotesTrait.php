<?php

namespace App\KurogamesBundle\Model\Game;

use App\GamesBundle\Model\Game\CachedNotesTrait;
use App\GamesBundle\Model\Game\HasNotesInterface;
use App\GamesBundle\Model\Game\RuntimeAccountDataInterface;
use App\GamesBundle\Model\GameNotes\GameNotes;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Model\Notes\WutheringWavesNotes;
use App\KurogamesBundle\Service\KurogamesSessionService;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Role data of a game profile (launcher "queryRole"), cached per profile for the lifetime of the
 * kurogames.notes.cache pool (5 minutes): reminders and status sections share one read. Errors are never cached.
 *
 * Each read needs a one-time oauth code, which KurogamesSessionService gives from the access token of the account
 * (renewing it when it is about to expire): never call getNotes() inside an open database transaction.
 *
 * @mixin GameInterface
 * @mixin HasNotesInterface
 */
trait NotesTrait
{
    use CachedNotesTrait;

    private ?KurogamesSessionService $notesSessionService = null;
    private ?KurogamesSdkClient $notesSdkClient = null;

    #[Required]
    public function setNotesCache(
        #[Target('kurogames.notes.cache')]
        CacheInterface $cache,
    ): void {
        $this->notesCache = $cache;
    }

    #[Required]
    public function setNotesApi(KurogamesSessionService $sessionService, KurogamesSdkClient $sdkClient): void
    {
        $this->notesSessionService = $sessionService;
        $this->notesSdkClient = $sdkClient;
    }

    public function getUrlNotes(): string
    {
        return KurogamesSdkClient::LAUNCHER_BASE_URL.'/queryRole';
    }

    public function getNotesClass(): string
    {
        return WutheringWavesNotes::class;
    }

    public function getNotes(RuntimeAccountDataInterface $account, bool $fresh = false): GameNotes
    {
        $entry = $this->getCachedNotesEntry($account, $fresh, fn (): array => $this->fetchNotesData($account));

        return $this->withFetchTime(WutheringWavesNotes::fromBase($entry['data']), $entry);
    }

    /**
     * @return array{0: array<string, mixed>, 1: bool} the "Base" block of the role data, and whether it may be cached
     *
     * @throws KurogamesException
     */
    private function fetchNotesData(RuntimeAccountDataInterface $account): array
    {
        if (null === $this->notesSessionService || null === $this->notesSdkClient) {
            throw new \LogicException('The Kuro Games session service and SDK client are not set on the game service.');
        }

        $profile = $account->getGameProfile();
        $kurogamesAccount = $account->getAccount();
        $region = $profile instanceof KurogamesGameProfile ? (string) $profile->getRegion() : '';
        $gameUid = (string) $profile->getGameUid();
        if (!$kurogamesAccount instanceof KurogamesAccount || '' === $region || '' === $gameUid) {
            throw new KurogamesException('This game profile has no Kuro Games account, region or UID to read its data with.');
        }

        $oauthCode = $this->notesSessionService->getOauthCode($kurogamesAccount);
        $base = $this->notesSdkClient->queryRole($oauthCode, $gameUid, $region)['Base'] ?? null;
        if (!\is_array($base) || [] === $base) {
            throw new KurogamesException('Kuro Games returned no role data for this game profile.');
        }

        return [$base, true];
    }
}
