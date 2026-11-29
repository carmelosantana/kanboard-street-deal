<?php

declare(strict_types=1);

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\StreetDeal\Model\ForfeitingUserModel;
use Kanboard\Plugin\StreetDeal\Plugin;
use KanboardTests\units\Base;

final class UserModelHookTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->container['request'] = new Request($this->container);
        $this->container['route']->enable();
    }

    // D16. Kills leaving the stock user model in place, so a disable no longer forfeits at once.
    public function testStockUserModelForfeitsOnDisable(): void
    {
        unset($this->container['userModel']);
        $this->container['userModel'] = static fn ($container) => new UserModel($container);

        (new Plugin($this->container))->initialize();

        $this->assertInstanceOf(ForfeitingUserModel::class, $this->container['userModel']);
    }

    // Kills discarding another plugin's user model: Street Deal only wraps the stock class.
    public function testAnotherPluginsUserModelIsKept(): void
    {
        unset($this->container['userModel']);
        $this->container['userModel'] = static fn ($container) => new StreetDealTestAuditedUserModel($container);

        (new Plugin($this->container))->initialize();

        $this->assertInstanceOf(StreetDealTestAuditedUserModel::class, $this->container['userModel']);
    }

    // Kills aborting plugin start when the user model was resolved before Street Deal loads.
    public function testAResolvedUserModelDoesNotStopThePlugin(): void
    {
        $resolved = $this->container['userModel'];

        (new Plugin($this->container))->initialize();

        $this->assertSame($resolved, $this->container['userModel']);
        $this->assertSame('StreetDeal', $this->container['route']->findRoute('street-deal')['plugin']);
    }
}

final class StreetDealTestAuditedUserModel extends UserModel
{
}
