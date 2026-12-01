<?php

declare(strict_types=1);

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Plugin\SchemaHandler;
use KanboardTests\units\Base;

final class RoutesTest extends Base
{
    // Kills removing or changing any of the frozen route registrations.
    public function testFrozenRoutesResolve(): void
    {
        $this->container['request'] = new Request($this->container);
        $routes = $this->container['route']->enable();
        (new Loader($this->container))->initializePlugin('StreetDeal');

        foreach ([
            'street-deal/run/act' => ['StreetDealRunController', 'act'],
            'street-deal/run/new' => ['StreetDealRunController', 'create'],
            'street-deal/run/state' => ['StreetDealRunController', 'state'],
            'street-deal/lanparty/backfill' => ['StreetDealLanPartyController', 'backfill'],
            'street-deal/scores' => ['StreetDealScoreController', 'board'],
            'street-deal' => ['StreetDealDeskController', 'index'],
        ] as $path => [$controller, $action]) {
            $this->assertSame(
                ['controller' => $controller, 'action' => $action, 'plugin' => 'StreetDeal'],
                $routes->findRoute($path),
                "Route $path not found",
            );
        }

        $this->assertSame(2, (new SchemaHandler($this->container))->getSchemaVersion('StreetDeal'));
    }
}
