<?php

namespace App\Tests\ElementagamesBundle\Fixtures;

use App\ElementagamesBundle\Service\Catalog\SpCatalog;
use App\ElementagamesBundle\Service\Catalog\SpCatalogBuilder;
use App\ElementagamesBundle\Service\Catalog\SpCatalogUpdater;
use App\GamesBundle\Service\PullImageWarmup;
use App\Tests\GamesBundle\Fixtures\RecordingPullImageWarmup;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Answers of the sp.everness.info API with a few real entries, in the shape of the query of SpCatalogBuilder.
 */
final class SpCatalogFixture
{
    private const string GAME_ICONS = '/Game/UI/Common/Atlas/Icon/Character/';
    private const string ICONS = 'https://api.everness.info/sp/UI/Common/Atlas/Icon/Character/';

    /**
     * @return array{characters: list<array<string, mixed>>, motives: list<array<string, mixed>>}
     */
    public static function data(): array
    {
        return [
            'characters' => [
                self::character('1501', 'Ashley'),
                self::character('1004', 'Alf'),
            ],
            'motives' => [
                self::motive('12041003', 'The Lucidity Mystery'),
                self::motive('12041002', 'The Lucidity Mystery'),
                self::motive('12031001', 'The Coin Mystery'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function character(string $id, string $name): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'icon' => self::GAME_ICONS.'CharacterHead/icon_character_head_'.$id,
            'preview' => self::ICONS.'GachaResultCharacter/T_CharacterPortrait_'.$id.'.webp',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function motive(string $id, string $name): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'icon' => self::ICONS.'CharacterWeapon/T_Icon_CharacterWeapon_'.$id.'.webp',
            'preview' => self::ICONS.'Bg/T_Icon_CharacterWeapon_BG_'.$id.'.webp',
        ];
    }

    /**
     * @param array<string, mixed>|null $data "data" of the answer, the default entries when null
     */
    public static function updater(SpCatalog $catalog, ?array $data = null, ?MockResponse $response = null, PullImageWarmup $images = new RecordingPullImageWarmup()): SpCatalogUpdater
    {
        $response ??= new MockResponse(json_encode(['data' => $data ?? self::data()], \JSON_THROW_ON_ERROR));

        return new SpCatalogUpdater(new SpCatalogBuilder(new MockHttpClient($response, 'https://sp.everness.info')), $catalog, new NullLogger(), $images);
    }

    public static function builtCatalog(): SpCatalog
    {
        $catalog = new SpCatalog(new ArrayAdapter());
        self::updater($catalog)->update();

        return $catalog;
    }
}
