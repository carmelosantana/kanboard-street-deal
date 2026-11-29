<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Model;

use Kanboard\Core\Base;

final class AuditLog extends Base
{
    public function failure(string $code, string $route, mixed $run = null): void
    {
        $userId = (int) $this->userSession->getId();
        $runId = is_string($run) && preg_match('/\A[a-f0-9]{32}\z/', $run) === 1 ? $run : '-';
        $this->logger->error("streetdeal $code user=$userId run=$runId route=$route");
    }
}
