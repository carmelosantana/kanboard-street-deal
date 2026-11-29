<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use PDO;

final class ScoreModel extends Base
{
    /** @return list<array{name: string, score: int, day: int, finished_at: int, is_admin: int}> */
    public function top(string $difficulty, string $ruleset, string $list): array
    {
        $isBot = self::botFlag($list);

        // Reads stay read-only; run creation owns the throttled lifecycle sweep.
        $activeUsers = $ruleset === Pack::load('city')->ruleset
            ? 'JOIN users u ON u.id = s.user_id AND u.is_active = TRUE'
            : '';

        $statement = $this->db->getConnection()->prepare(
            "SELECT name, score, day, finished_at, is_admin
             FROM (
                 SELECT s.run_id, s.name, s.score, s.day, s.finished_at, s.is_admin,
                        ROW_NUMBER() OVER (
                            PARTITION BY s.user_id ORDER BY s.score DESC, s.finished_at ASC, s.run_id ASC
                        ) AS player_rank
                 FROM streetdeal_scores s
                 $activeUsers
                 WHERE s.difficulty = ? AND s.ruleset = ? AND s.is_bot = ?
             ) ranked
             WHERE player_rank = 1
             ORDER BY score DESC, finished_at ASC, run_id ASC
             LIMIT 10",
        );
        $statement->execute([$difficulty, $ruleset, $isBot]);
        return array_map(self::normalizeRow(...), $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{name: string, score: int, day: int, finished_at: int, is_admin: int}|null */
    public function best(int $userId, string $difficulty, string $season, string $list): ?array
    {
        $statement = $this->db->getConnection()->prepare(
            'SELECT name, score, day, finished_at, is_admin
             FROM streetdeal_scores
             WHERE user_id = ? AND difficulty = ? AND ruleset = ? AND is_bot = ?
             ORDER BY score DESC, finished_at ASC, run_id ASC
             LIMIT 1',
        );
        $statement->execute([$userId, $difficulty, $season, self::botFlag($list)]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::normalizeRow($row);
    }

    /** @return list<string> */
    public function seasons(): array
    {
        $seasons = $this->db->getConnection()
            ->query('SELECT DISTINCT ruleset FROM streetdeal_scores')
            ->fetchAll(PDO::FETCH_COLUMN);
        rsort($seasons, SORT_NATURAL);
        return $seasons;
    }

    private static function botFlag(string $list): int
    {
        return match ($list) {
            'humans' => 0,
            'bots' => 1,
            default => throw new InvalidArgumentException('Unknown score list'),
        };
    }

    private static function normalizeRow(array $row): array
    {
        $row['score'] = (int) $row['score'];
        $row['day'] = (int) $row['day'];
        $row['finished_at'] = (int) $row['finished_at'];
        $row['is_admin'] = (int) $row['is_admin'];
        return $row;
    }
}
