<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Test;

/**
 * Drops the test's own PDO handle before Base closes the connection. A kept handle leaves the
 * session open, and Postgres then refuses the next test's DROP DATABASE ("being accessed by
 * other users"). MariaDB and SQLite do not notice.
 */
trait ReleasesConnection
{
    protected function tearDown(): void
    {
        unset($this->pdo);
        parent::tearDown();
    }
}
