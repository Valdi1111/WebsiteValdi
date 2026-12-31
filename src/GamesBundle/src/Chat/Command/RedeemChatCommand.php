<?php

namespace App\GamesBundle\Chat\Command;

use App\CoreBundle\Attribute\AsChatCommand;
use App\CoreBundle\Model\Chat\ChatAutocompleteInterface;
use App\CoreBundle\Model\Chat\ChatCommandBuilder;
use App\CoreBundle\Model\Chat\ChatCommandInterface;
use App\CoreBundle\Model\Chat\ChatReply;
use App\CoreBundle\Model\Chat\ChatRequest;
use App\CoreBundle\Model\Chat\ChatUser;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Chat\ChatProfileSelector;
use App\GamesBundle\Model\Code\CodeRedeemerInterface;
use App\GamesBundle\Model\Code\CodeRedeemResult;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * /redeem: redeems a code on the selected profiles (#137), one after the other, and answers with the result of each.
 *
 * A code belongs to one game: when the options leave profiles of several games, the user has to choose.
 */
#[AsChatCommand(name: 'redeem', description: 'Redeem a code on your profiles of a game', role: AbstractProfileChatCommand::ROLE)]
class RedeemChatCommand implements ChatCommandInterface, ChatAutocompleteInterface
{
    public const string OPTION_CODE = 'code';
    public const string OPTION_GAME = AbstractProfileChatCommand::OPTION_GAME;
    public const string OPTION_PROFILE = AbstractProfileChatCommand::OPTION_PROFILE;

    /**
     * @param iterable<CodeRedeemerInterface> $redeemers
     */
    public function __construct(
        private readonly ChatProfileSelector $selector,
        #[AutowireIterator(CodeRedeemerInterface::TAG)]
        private readonly iterable $redeemers,
        private readonly GameProfileEmbedFactory $embedFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function configure(ChatCommandBuilder $builder): void
    {
        $builder
            ->addOption(self::OPTION_CODE, 'The code to redeem', required: true)
            ->addOption(self::OPTION_GAME, 'Only the profiles of this game', autocomplete: true)
            ->addOption(self::OPTION_PROFILE, 'Only this profile', autocomplete: true);
    }

    public function execute(ChatRequest $request): ChatReply
    {
        $code = strtoupper(trim((string) $request->get(self::OPTION_CODE)));
        if (preg_match('/^[A-Z0-9]{4,32}$/D', $code) !== 1) {
            return ChatReply::error('A code has 4 to 32 letters and digits.');
        }

        $selection = $this->selector->select($request->user->user, self::stringOrNull($request->get(self::OPTION_GAME)), self::stringOrNull($request->get(self::OPTION_PROFILE)));
        if (is_string($selection)) {
            return ChatReply::error($selection);
        }

        $profiles = array_values(array_filter($selection->profiles, fn (GameProfileInterface $profile): bool => $this->findRedeemer($profile) !== null));
        if ($profiles === []) {
            return ChatReply::error($selection->game !== null
                ? sprintf('The codes of %s cannot be redeemed from here.', $selection->game->name)
                : 'None of your profiles is of a game whose codes can be redeemed from here.');
        }
        $games = ChatProfileSelector::gameNames($profiles);
        if (count($games) > 1) {
            return ChatReply::error(sprintf('A code belongs to one game: choose it with the game option (%s).', implode(', ', $games)));
        }

        $embed = new UniversalEmbed()
            ->setTitle(sprintf('%s - Code Redeem', $games[0]))
            ->setDescription(sprintf('`%s`', $code))
            ->setColor(GameProfileEmbedFactory::COLOR)
            ->setTimestamp($this->embedFactory->now());
        foreach ($profiles as $profile) {
            $result = $this->redeem($profile, $code);
            $embed->addField(
                sprintf('%s (%s)', $profile->getNickname() ?? 'Player', $profile->getGameUid() ?? '?'),
                $result->message,
                $result->redeemed ? '✅' : '⚠️',
            );
        }

        return ChatReply::embeds([$embed]);
    }

    public function autocomplete(ChatUser $user, ?string $subcommand, string $option, string $partial, array $arguments): array
    {
        $accept = fn (GameProfileInterface $profile): bool => $this->findRedeemer($profile) !== null;

        return match ($option) {
            self::OPTION_GAME => $this->selector->suggestGames($user->user, [], $partial, $accept),
            self::OPTION_PROFILE => $this->selector->suggestProfiles($user->user, [], self::stringOrNull($arguments[self::OPTION_GAME] ?? null), $partial, $accept),
            default => [],
        };
    }

    /**
     * An unexpected error is the result of its profile only: the answer must still say where the code was redeemed.
     */
    private function redeem(GameProfileInterface $profile, string $code): CodeRedeemResult
    {
        try {
            return $this->findRedeemer($profile)?->redeem($profile, $code) ?? CodeRedeemResult::refused(ChatReply::ERROR);
        } catch (\Throwable $e) {
            // Class and code only, as ChatExecutor does: the message can hold account data
            $this->logger->error('Chat code redemption failed: {error}', ['error' => $e::class, 'code' => $e->getCode(), 'profile_id' => $profile->getId()]);

            return CodeRedeemResult::refused(ChatReply::ERROR);
        }
    }

    private function findRedeemer(GameProfileInterface $profile): ?CodeRedeemerInterface
    {
        foreach ($this->redeemers as $redeemer) {
            if ($redeemer->supports($profile)) {
                return $redeemer;
            }
        }

        return null;
    }

    private static function stringOrNull(string|int|bool|null $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
