<?php

namespace App\ElementagamesBundle\Service;

use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Keeps an account session alive: fetchCurrentToken confirms the token pair and moves its 30-day expiry forward.
 *
 * Elementa writes a login history row for each call, so this runs once a week (task session_keep_alive), never on
 * every sync. Model: the HoYoverse cookie refresh (UpdateCookieMessageHandler).
 */
class ElementagamesSessionKeepAliveService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ElementaSdkClient $sdkClient,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Renews the session of one account and records the result on it (not flushed).
     *
     * @return bool true when the session is alive, false when Elementa refused it (account flagged)
     *
     * @throws ElementagamesUnavailableException when Elementa cannot be reached: not a session problem, nothing changes
     * @throws \Throwable                         any other error, left to the caller
     */
    public function keepAlive(ElementagamesAccount $account): bool
    {
        $session = ElementaSession::ofAccount($account);

        try {
            $result = $this->sdkClient->fetchCurrentToken($session);
        } catch (ElementagamesAuthException $e) {
            // A re-login while this call ran replaced the tokens, and so invalidated the ones read above: not a failure
            if ($this->tokensChangedMeanwhile($account, $session)) {
                return true;
            }

            $account->setTokenRefreshFailed(true);

            return false;
        }

        // The tokens did not rotate so far, but store what Elementa returns in case they ever do. An answer without
        // expireTime leaves the expiry unknown (null): keeping the old date would report a working session as expired
        $account
            ->setChannelToken($result->channelToken)
            ->setHeiToken($result->heiToken)
            ->setTokenExpiresAt($result->expiresAt)
            ->setTokenRefreshFailed(false)
            ->setLastTokenRefreshedAt($this->clock->now());

        return true;
    }

    private function tokensChangedMeanwhile(ElementagamesAccount $account, ElementaSession $usedSession): bool
    {
        if ($account->getId() === null) {
            return false;
        }

        $this->entityManager->refresh($account);

        return $account->getChannelToken() !== $usedSession->channelToken
            || $account->getHeiToken() !== $usedSession->heiToken;
    }
}
