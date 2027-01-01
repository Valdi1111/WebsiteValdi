<?php

namespace App\Tests\ElementagamesBundle\Service\Catalog;

use App\ElementagamesBundle\Command\SpCatalogUpdateCommand;
use App\ElementagamesBundle\Message\Batch\SpCatalogUpdateMessage;
use App\ElementagamesBundle\MessageHandler\Batch\SpCatalogUpdateHandler;
use App\ElementagamesBundle\Service\Catalog\SpCatalog;
use App\Tests\ElementagamesBundle\Fixtures\SpCatalogFixture;
use App\Tests\GamesBundle\Fixtures\RecordingPullImageWarmup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\MockResponse;

class SpCatalogUpdaterTest extends TestCase
{
    public function testUpdateSavesTheCharactersAndTheMotives(): void
    {
        $pool = new ArrayAdapter();
        $response = new MockResponse(json_encode(['data' => SpCatalogFixture::data()], \JSON_THROW_ON_ERROR));

        $images = new RecordingPullImageWarmup();

        $result = SpCatalogFixture::updater(new SpCatalog($pool), response: $response, images: $images)->update();

        self::assertSame(['sp'], $images->started, 'The images of the new items');
        self::assertSame(['items' => 5, 'new_items' => 5, 'characters' => 2, 'motives' => 3], array_diff_key($result, ['built_at' => true]));
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame('https://sp.everness.info/api/graphql', $response->getRequestUrl());
        // Saved in the pool: a fresh reader sees it
        $stored = new SpCatalog($pool)->all();
        self::assertSame($result['built_at'], $stored['built_at']);
        self::assertSame([1004, 1501, 12031001, 12041002, 12041003], array_keys($stored['items']));
        self::assertSame([
            'name' => 'Alf',
            'type' => 'character',
            'icon' => 'UI/Common/Atlas/Icon/Character/CharacterHead/icon_character_head_1004',
            'preview' => 'UI/Common/Atlas/Icon/Character/GachaResultCharacter/T_CharacterPortrait_1004',
        ], $stored['items'][1004]);
    }

    public function testUpdateKeepsTheItemsMissingFromTheAnswer(): void
    {
        $catalog = SpCatalogFixture::builtCatalog();

        $result = SpCatalogFixture::updater($catalog, [
            'characters' => [SpCatalogFixture::character('1004', 'Alf'), SpCatalogFixture::character('1509', 'Tinsley')],
            'motives' => [SpCatalogFixture::motive('12031001', 'The Coin Mystery')],
        ])->update();

        self::assertSame(6, $result['items']);
        self::assertSame(1, $result['new_items']);
        self::assertSame(1509, $catalog->findByName('Tinsley')?->id);
        self::assertSame(12041002, $catalog->findByName('The Lucidity Mystery')?->id);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function unusableAnswers(): iterable
    {
        yield 'HTTP error' => [new MockResponse('', ['http_code' => 500])];
        yield 'not JSON' => [new MockResponse('<html></html>')];
        yield 'GraphQL error' => [new MockResponse('{"errors": [{"message": "Cannot query field"}]}')];
        yield 'empty list' => [new MockResponse(json_encode(['data' => ['motives' => []] + SpCatalogFixture::data()], \JSON_THROW_ON_ERROR))];
    }

    #[DataProvider('unusableAnswers')]
    public function testAnUnusableAnswerKeepsThePreviousCatalog(MockResponse $response): void
    {
        $catalog = SpCatalogFixture::builtCatalog();
        $previous = $catalog->all();
        $tester = new CommandTester(new SpCatalogUpdateCommand(SpCatalogFixture::updater($catalog, response: $response)));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('previous catalog kept', $tester->getDisplay());
        $catalog->reset();
        self::assertSame($previous, $catalog->all());
    }

    public function testOnlyTheImagesOfTheSourceHostAreKept(): void
    {
        $catalog = new SpCatalog(new ArrayAdapter());
        $data = SpCatalogFixture::data();
        $data['motives'][] = ['id' => '1', 'name' => 'Elsewhere', 'icon' => 'https://example.org/sp/a.webp', 'preview' => '/Game/../a'];

        SpCatalogFixture::updater($catalog, $data)->update();

        self::assertNotNull($catalog->findByName('Elsewhere'));
        self::assertNull($catalog->findByName('Elsewhere')->iconPath);
        self::assertNull($catalog->findByName('Elsewhere')->previewPath);
    }

    public function testCommandShowsTheCounts(): void
    {
        $tester = new CommandTester(new SpCatalogUpdateCommand(SpCatalogFixture::updater(new SpCatalog(new ArrayAdapter()))));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('5 (5 new)', $tester->getDisplay());
    }

    public function testTheScheduledTaskRebuildsTheCatalog(): void
    {
        $catalog = new SpCatalog(new ArrayAdapter());

        new SpCatalogUpdateHandler(SpCatalogFixture::updater($catalog))(new SpCatalogUpdateMessage());

        self::assertCount(5, $catalog->all()['items']);
    }
}
