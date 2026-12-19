<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use const Kanboard\Plugin\StreetDeal\Schema\VERSION;

final class SchemaReplayTest extends Base
{
    public function testRerunningEveryVersionOnAMigratedSchemaIsANoOp(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $migrate = static function () use ($pdo): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\StreetDeal\Schema\version_'.$version)($pdo);
            }
        };
        $migrate();
        $this->container['configModel']->save(['streetdeal_lanparty_backfill' => 'done']);

        // A second first request can start at version zero before the first one commits.
        $migrate();

        $this->assertSame('done', $db->table('settings')->eq('option', 'streetdeal_lanparty_backfill')->findOneColumn('value'));
    }
}
