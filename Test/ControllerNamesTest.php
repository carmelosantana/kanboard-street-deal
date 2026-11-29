<?php

declare(strict_types=1);

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;

// Kanboard's AccessMap keys rules by the bare short class name, so a Street Deal controller named like
// another plugin's or core's shares that ACL entry. Every controller carries the plugin prefix.
final class ControllerNamesTest extends Base
{
    public function testEveryControllerCarriesThePluginPrefix(): void
    {
        $files = glob(__DIR__ . '/../Controller/*Controller.php');
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $this->assertMatchesRegularExpression(
                '/^StreetDeal\w+Controller$/',
                basename($file, '.php'),
                basename($file) . ' needs the StreetDeal prefix'
            );
        }
    }
}
