<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Model;

use Closure;
use Kanboard\Core\Base;
use Pimple\Container;
use Throwable;

final class RateLimiter extends Base
{
    /** The clock returns Unix time in microseconds. */
    public function __construct(Container $container, private readonly ?Closure $clock = null)
    {
        parent::__construct($container);
    }

    /** Charge one token to the authenticated user's bucket, or throw rate_limited. */
    public function consume(int $userId, string $action, bool $isBot = false): void
    {
        [$bucket, $capacity, $interval] = match ($action) {
            'new' => ['new', 10, 360_000_000],
            'act' => $isBot ? ['bot_act', 20, 50_000] : ['act', 10, 200_000],
        };
        $key = 'streetdeal.rate.'.$bucket;
        $maximum = $capacity * $interval;

        $pdo = $this->db->getConnection();
        $this->db->startTransaction();
        try {
            // Serialize requests across sessions, including the first write to a bucket.
            $lock = $pdo->prepare('UPDATE users SET id = id WHERE id = ?');
            $lock->execute([$userId]);

            $select = $pdo->prepare('SELECT value FROM user_has_metadata WHERE user_id = ? AND name = ?');
            $select->execute([$userId, $key]);
            $saved = $select->fetchColumn();
            $now = $this->clock === null ? (int) (microtime(true) * 1_000_000) : ($this->clock)();
            $credit = $maximum;
            if ($saved !== false) {
                // Credit is measured in microseconds of refill time to preserve exact token boundaries.
                [$credit, $updatedAt] = array_map('intval', explode(':', $saved, 2));
                $now = max($now, $updatedAt);
                $credit = min($maximum, $credit + $now - $updatedAt);
            }
            if ($credit < $interval) {
                throw new RunRejected('rate_limited');
            }

            $value = ($credit - $interval).':'.$now;
            $changedOn = intdiv($now, 1_000_000);
            if ($saved === false) {
                $write = $pdo->prepare('INSERT INTO user_has_metadata (user_id, name, value, changed_by, changed_on)
                                        VALUES (?, ?, ?, ?, ?)');
                $write->execute([$userId, $key, $value, $userId, $changedOn]);
            } else {
                $write = $pdo->prepare('UPDATE user_has_metadata SET value = ?, changed_by = ?, changed_on = ? WHERE user_id = ? AND name = ?');
                $write->execute([$value, $userId, $changedOn, $userId, $key]);
            }

            $this->db->closeTransaction();
        } catch (Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        }
    }
}
