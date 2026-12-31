<?php

namespace App\CoreBundle\Service\Notification;

use App\CoreBundle\Model\Notification\NotifiableUserInterface;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use Symfony\Component\Notifier\Bridge\Discord\DiscordOptions;
use Symfony\Component\Notifier\Bridge\Telegram\TelegramOptions;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;

class UnifiedNotificationService
{
    public const string PLATFORM_DISCORD = 'discord';
    public const string PLATFORM_TELEGRAM = 'telegram';

    public function __construct(
        private readonly ChatterInterface        $chatter,
        private readonly DiscordEmbedTransformer $discordTransformer,
        private readonly TelegramHtmlRenderer    $telegramRenderer,
    )
    {
    }

    /**
     * Invia la notifica ad un utente sulle piattaforme specificate.
     *
     * @param NotifiableUserInterface $user L'utente target (da sessione web o estratto da DB nello scheduler)
     * @param UniversalEmbed $embed L'embed universale
     * @param string[] $notificationPlatforms Lista piattaforme abilitate per questo invio
     */
    public function sendToUser(
        NotifiableUserInterface $user,
        UniversalEmbed          $embed,
        array                   $notificationPlatforms = [self::PLATFORM_DISCORD, self::PLATFORM_TELEGRAM]
    ): void
    {
        $this->sendToUsers([[$user, $notificationPlatforms]], $embed);
    }

    /**
     * Sends the same embed to several users: one Discord message that mentions all of them, in the channel that they
     * share, and one private Telegram message each. A user who is in the list twice gets it once.
     *
     * Every recipient reads the whole embed: it must not hold the data of a player.
     *
     * @param iterable<array{NotifiableUserInterface, string[]}> $recipients each user with the platforms enabled for it
     */
    public function sendToUsers(iterable $recipients, UniversalEmbed $embed): void
    {
        $discordUserIds = [];
        $telegramChatIds = [];
        foreach ($recipients as [$user, $platforms]) {
            if (self::reaches($platforms, self::PLATFORM_DISCORD, $user->getDiscordUserId())) {
                $discordUserIds[] = (string) $user->getDiscordUserId();
            }
            if (self::reaches($platforms, self::PLATFORM_TELEGRAM, $user->getTelegramChatId())) {
                $telegramChatIds[] = (string) $user->getTelegramChatId();
            }
        }

        if ($discordUserIds !== []) {
            $this->sendToDiscord(array_values(array_unique($discordUserIds)), $embed);
        }
        foreach (array_unique($telegramChatIds) as $chatId) {
            $this->sendToTelegram($chatId, $embed);
        }
    }

    /**
     * Whether a notification reaches the user on at least one of the platforms: nothing is sent, and nothing is said,
     * for a platform whose account is not linked.
     *
     * @param string[] $platforms
     */
    public static function isReachable(NotifiableUserInterface $user, array $platforms): bool
    {
        return self::reaches($platforms, self::PLATFORM_DISCORD, $user->getDiscordUserId())
            || self::reaches($platforms, self::PLATFORM_TELEGRAM, $user->getTelegramChatId());
    }

    /**
     * @param string[] $platforms
     */
    private static function reaches(array $platforms, string $platform, ?string $recipient): bool
    {
        return in_array($platform, array_map('strtolower', $platforms), true) && !empty($recipient);
    }

    /**
     * @param list<string> $recipientIds users mentioned by the message
     */
    public function sendToDiscord(array $recipientIds, UniversalEmbed $embed): void
    {
        $discordOptions = new DiscordOptions()
            ->addEmbed($this->discordTransformer->transform($embed));

        $message = new ChatMessage(implode(' ', array_map(static fn (string $id): string => sprintf('<@%s>', $id), $recipientIds)))
            ->transport(self::PLATFORM_DISCORD)
            ->options($discordOptions);

        $this->chatter->send($message);
    }

    public function sendToTelegram(string $chatId, UniversalEmbed $embed, bool $respectInlineLayout = false): void
    {
        $html = $this->telegramRenderer->render($embed, $respectInlineLayout);

        $telegramOptions = new TelegramOptions()
            ->chatId($chatId)
            ->parseMode(TelegramOptions::PARSE_MODE_HTML)
            ->disableWebPagePreview(false);

        $message = new ChatMessage($html)
            ->transport(self::PLATFORM_TELEGRAM)
            ->options($telegramOptions);

        $this->chatter->send($message);
    }
}