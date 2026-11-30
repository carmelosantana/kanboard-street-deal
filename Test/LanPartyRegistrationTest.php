<?php

declare(strict_types=1);

require_once 'tests/units/Base.php';

use Kanboard\Core\Plugin\Loader;
use Kanboard\Plugin\LanParty\Model\GameRegistry;
use Kanboard\Plugin\LanParty\Model\ManifestValidator;
use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Plugin;
use KanboardTests\units\Base;
use Symfony\Contracts\EventDispatcher\Event;

final class LanPartyRegistrationTest extends Base
{
    private const GAME_PATH = __DIR__.'/../Games/streetdeal';

    // D9. Kills a missing manifest, stale Desk action, baked-in cover text or scoring drift.
    public function testManifestMatchesStreetDeal(): void
    {
        $path = self::GAME_PATH.'/game.json';
        $this->assertFileExists($path);
        $manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('streetdeal', $manifest['slug']);
        $this->assertSame('original', $manifest['kind']);
        $this->assertSame('MIT', $manifest['licence']);
        $this->assertSame('MIT', $manifest['content_licence']);
        $this->assertSame(['min' => 1, 'max' => 1], $manifest['players']);
        $this->assertSame(['solo'], $manifest['modes']);
        $this->assertSame(
            ['plugin' => 'StreetDeal', 'controller' => 'StreetDealDeskController', 'action' => 'index'],
            $manifest['launch'],
        );

        $cover = self::GAME_PATH.'/'.$manifest['art']['cover'];
        $this->assertStringEndsWith('.svg', $cover);
        $this->assertFileExists($cover);
        $svg = simplexml_load_file($cover);
        $this->assertSame('svg', $svg->getName());
        $this->assertSame([], $svg->xpath('//*[local-name() = "text" or local-name() = "foreignObject"]'));

        $this->assertSame([
            'order' => 'high',
            'unit' => '$',
            'max' => 9_007_199_254_740_991, // JavaScript's Number.MAX_SAFE_INTEGER.
            'ruleset' => Pack::load('city')->ruleset,
            'modes' => [
                ['id' => Difficulty::get('classic')->id, 'label' => 'Classic'],
                ['id' => Difficulty::get('fair')->id, 'label' => 'Fair'],
            ],
            'shared' => false,
        ], $manifest['scoring']);
    }

    // D9. Kills a plugin version bump that leaves the game manifest version behind.
    public function testManifestVersionMatchesPluginVersion(): void
    {
        $manifest = json_decode(file_get_contents(self::GAME_PATH.'/game.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame((new Plugin($this->container))->getPluginVersion(), $manifest['version']);
    }

    // D9. Kills replacing other plugins' entries or forgetting to register Street Deal.
    public function testInitializeAppendsWhenScoreHostingIsAvailable(): void
    {
        $other = ['plugin' => 'LanParty', 'path' => '/plugins/LanParty/Games/pop'];
        $this->container['lanpartyGames'] = [$other];
        $this->container['lanpartyScores'] = new stdClass();

        (new Plugin($this->container))->initialize();

        $this->assertSame([
            $other,
            ['plugin' => 'StreetDeal', 'path' => dirname(__DIR__).'/Games/streetdeal'],
        ], $this->container['lanpartyGames']);
    }

    // D9. Kills registering the scored manifest with a launcher that cannot validate it.
    public function testInitializeLeavesLegacyLauncherEntriesAlone(): void
    {
        $other = ['plugin' => 'LanParty', 'path' => '/plugins/LanParty/Games/pop'];
        $this->container['lanpartyGames'] = [$other];

        (new Plugin($this->container))->initialize();

        $this->assertSame([$other], $this->container['lanpartyGames']);
    }

    // D9. Kills relying on plugin directory order or appending on every bootstrap.
    public function testBootstrapRegistersWhenLanPartyLoadsAfterStreetDeal(): void
    {
        (new Loader($this->container))->initializePlugin('StreetDeal');
        $this->assertFalse(isset($this->container['lanpartyGames']));
        $this->container['lanpartyScores'] = new stdClass();

        $this->dispatcher->dispatch(new Event(), 'app.bootstrap');
        $this->dispatcher->dispatch(new Event(), 'app.bootstrap');

        $this->assertSame([
            ['plugin' => 'StreetDeal', 'path' => dirname(__DIR__).'/Games/streetdeal'],
        ], $this->container['lanpartyGames'] ?? []);
    }

    // D9. Kills a manifest or folder the real launcher would reject.
    public function testRealLauncherAcceptsRegisteredManifest(): void
    {
        if (!class_exists(ManifestValidator::class) || !class_exists(GameRegistry::class)) {
            $this->markTestSkipped('LanParty is unavailable.');
        }

        $this->container['lanpartyScores'] = new stdClass();
        (new Plugin($this->container))->initialize();

        $path = self::GAME_PATH.'/game.json';
        $this->assertFileExists($path);
        $manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], (new ManifestValidator())->validate($manifest));

        // allForAdmin() exercises the registry's private inspect() and returns its validation errors.
        $registry = new GameRegistry($this->container);
        $entries = $registry->allForAdmin();
        $this->assertCount(1, $entries);
        $this->assertSame([], $entries[0]['errors']);
        $this->assertTrue($entries[0]['launch_out']);
        $this->assertSame($manifest['scoring'], $entries[0]['scoring']);
    }
}
