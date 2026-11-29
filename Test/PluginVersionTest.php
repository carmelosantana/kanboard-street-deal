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

        // Mutation: returning 0.0.1 from getPluginVersion() breaks agreement with the 0.1.0 manifest.
        $this->assertSame($manifest['version'], $plugin->getPluginVersion());
        $this->assertSame('StreetDeal', $plugin->getPluginName());
        $this->assertSame(
            [
                ['plugin' => 'LanParty', 'min_version' => '0.2.0', 'reason' => 'lists Street Deal in the launcher'],
                ['plugin' => 'Agents', 'min_version' => '0.5.0', 'reason' => 'routes agent players to the Bots list'],
            ],
            $manifest['recommends']
        );
    }
}
