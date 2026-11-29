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
            'street-deal/run/act' => ['RunController', 'act'],
            'street-deal/run/new' => ['RunController', 'create'],
            'street-deal/run/state' => ['RunController', 'state'],
            'street-deal/scores' => ['ScoreController', 'board'],
            'street-deal' => ['DeskController', 'index'],
        ] as $path => [$controller, $action]) {
            $this->assertSame(
                ['controller' => $controller, 'action' => $action, 'plugin' => 'StreetDeal'],
                $routes->findRoute($path),
                "Route $path not found",
            );
        }

        $this->assertSame(1, (new SchemaHandler($this->container))->getSchemaVersion('StreetDeal'));
    }
}
