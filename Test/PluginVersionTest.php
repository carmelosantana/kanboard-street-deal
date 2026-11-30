<?php

require_once 'tests/units/Base.php';

use Kanboard\Plugin\StreetDeal\Plugin;
use KanboardTests\units\Base;

class PluginVersionTest extends Base
{
    public function testPluginMetadataMatchesManifest(): void
    {
        $plugin = new Plugin($this->container);
        $manifest = json_decode(file_get_contents(__DIR__ . '/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);

        $game = json_decode(file_get_contents(__DIR__ . '/../Games/streetdeal/game.json'), true, 512, JSON_THROW_ON_ERROR);

        // Mutation: leaving any version at 1.0.2 breaks the 1.1.0 release metadata.
        $this->assertSame('1.1.0', $manifest['version']);
        $this->assertSame($manifest['version'], $plugin->getPluginVersion());
        $this->assertSame($manifest['version'], $game['version']);
        $this->assertSame('StreetDeal', $plugin->getPluginName());
        $this->assertSame(
            [
                ['plugin' => 'LanParty', 'min_version' => '0.4.0', 'reason' => 'shares scores on LAN Party lists'],
                ['plugin' => 'Agents', 'min_version' => '0.5.0', 'reason' => 'routes agent players to the Bots list'],
            ],
            $manifest['recommends']
        );
    }
}
