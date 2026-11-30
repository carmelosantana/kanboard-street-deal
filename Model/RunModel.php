<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Model;

use Closure;
use InvalidArgumentException;
use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\HmacRng;
use Kanboard\Plugin\StreetDeal\Engine\IntentRejected;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\Projection;
use Kanboard\Plugin\StreetDeal\Engine\State;
use PDO;
use PDOException;
use PDOStatement;
use Pimple\Container;
use Throwable;

final class RunModel extends Base
{
    public const IDLE_SECONDS = 7 * 86400;
    public const MAX_MOVES = 2000;
    public const RECEIPT_TTL = 86400;
    public const SWEEP_SECONDS = 60;
    public const MAX_INTENT_STRING = 32;
    private const INTENT_FIELDS = ['t', 'g', 'p', 'v', 'n'];
    private const SWEEP_SETTING = 'streetdeal_sweep_at';

    /** The clock returns Unix time in seconds. */
    public function __construct(Container $container, private readonly ?Closure $clock = null)
    {
        parent::__construct($container);
    }

    public function create(int $userId, string $difficulty, bool $isBot): array
    {
        try {
            $preset = Difficulty::get($difficulty);
        } catch (InvalidArgumentException $e) {
            throw new RunRejected('bad_request', previous: $e);
        }

        $id = bin2hex(random_bytes(16));
        $pack = Pack::load('city');
        $rng = HmacRng::fresh();
        $state = Engine::newRun($pack, $preset, $rng);
        $response = ['run' => $id] + Projection::forClient($state, $pack, 0);

        $this->sweepIfDue();
        $this->db->startTransaction();
        try {
            // Serialize restarts on the player's existing row, even when they have no run yet.
            $this->execute('UPDATE users SET id = id WHERE id = ?', [$userId]);
            // D16. A disable that landed after authentication has already forfeited; start nothing new.
            $active = $this->execute('SELECT COUNT(*) FROM users WHERE id = ? AND is_active = TRUE', [$userId])->fetchColumn();
            if ((int) $active !== 1) {
                throw new RunRejected('forbidden');
            }
            $now = $this->now();
            // The row status is authoritative for lifecycle changes outside a game move.
            $this->execute(
                "UPDATE streetdeal_runs SET status = 'forfeit', version = version + 1, updated_at = ?
                 WHERE user_id = ? AND difficulty = ? AND status = 'open'",
                [$now, $userId, $difficulty],
            );
            $this->execute(
                'INSERT INTO streetdeal_runs
                    (id, user_id, difficulty, ruleset, status, version, state, rng_secret, rng_counter,
                     is_bot, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $id, $userId, $difficulty, $pack->ruleset, $state->status, 0,
                    json_encode($state->toArray(), JSON_THROW_ON_ERROR),
                    bin2hex($rng->secret()), $rng->counter(), (int) $isBot, $now, $now,
                ],
            );
            $this->db->closeTransaction();
        } catch (Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        }

        return $response;
    }

    public function forfeitInactive(): void
    {
        $now = $this->now();
        $this->expireIdle($now);
        $this->execute(
            "UPDATE streetdeal_runs SET status = 'forfeit', version = version + 1, updated_at = ?
             WHERE status = 'open' AND user_id IN (SELECT id FROM users WHERE is_active = FALSE)",
            [$now],
        );
    }

    /** Runs the lifecycle sweep at most once per SWEEP_SECONDS across all requests. */
    public function sweepIfDue(): bool
    {
        $now = $this->now();
        $option = $this->db->escapeIdentifier('option');
        $last = $this->execute("SELECT value FROM settings WHERE $option = ?", [self::SWEEP_SETTING])->fetchColumn();
        if ($last === false) {
            try {
                $this->execute("INSERT INTO settings ($option, value) VALUES (?, ?)", [self::SWEEP_SETTING, (string) $now]);
            } catch (PDOException $e) {
                // Integrity violation (SQLSTATE class 23): another request claimed the first sweep.
                if (!str_starts_with((string) $e->getCode(), '23')) {
                    throw $e;
                }
                return false;
            }
        } elseif ($now - (int) $last < self::SWEEP_SECONDS && (int) $last <= $now) {
            return false;
        } elseif ($this->execute(
            "UPDATE settings SET value = ? WHERE $option = ? AND value = ?",
            [(string) $now, self::SWEEP_SETTING, $last],
        )->rowCount() !== 1) {
            return false;
        }

        $this->forfeitInactive();
        return true;
    }

    /** D16. Forfeits a player's open runs when Kanboard disables them, before any re-enable. */
    public function forfeitUser(int $userId): int
    {
        $now = $this->now();
        return $this->execute(
            "UPDATE streetdeal_runs SET status = 'forfeit', version = version + 1, updated_at = ?, finished_at = ?
             WHERE user_id = ? AND status = 'open'",
            [$now, $now, $userId],
        )->rowCount();
    }

    /** C6. Bounds an intent's width, keys and string lengths before any lookup. */
    public static function checkIntent(array $intent): void
    {
        if (count($intent) > 3) {
            throw new RunRejected('bad_request');
        }
        foreach ($intent as $key => $value) {
            if (!in_array($key, self::INTENT_FIELDS, true) || !is_scalar($value)
                || (is_string($value) && strlen($value) > self::MAX_INTENT_STRING)
            ) {
                throw new RunRejected('bad_request');
            }
        }
    }

    public function expireIdle(?int $now = null): int
    {
        $now ??= $this->now();
        $expired = $this->forfeitIdle($now);
        $cutoff = $now - self::RECEIPT_TTL;
        $this->execute(
            "DELETE FROM streetdeal_requests WHERE created_at < ? AND run_id IN (
                SELECT id FROM streetdeal_runs
                WHERE status <> 'open' AND COALESCE(finished_at, updated_at) < ?
             )",
            [$cutoff, $cutoff],
        );

        return $expired;
    }

    public function getState(int $userId, string $runId): array
    {
        $this->forfeitIdle($this->now(), $userId, $runId);
        $row = $this->execute(
            'SELECT id, version, status, state FROM streetdeal_runs WHERE id = ? AND user_id = ?',
            [$runId, $userId],
        )->fetch(PDO::FETCH_ASSOC);

        return $this->projectRow($row);
    }

    public function getOpenState(int $userId, ?string $difficulty): ?array
    {
        $this->forfeitIdle($this->now(), $userId);
        $sql = "SELECT id, version, status, state FROM streetdeal_runs WHERE user_id = ? AND status = 'open'";
        $params = [$userId];
        if ($difficulty !== null) {
            $sql .= ' AND difficulty = ?';
            $params[] = $difficulty;
        }
        $sql .= ' ORDER BY updated_at DESC, created_at DESC, id DESC LIMIT 1';

        $row = $this->execute($sql, $params)->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->projectRow($row);
    }

    /** D12. The caller's most recently closed run, so the end-of-run screen survives a refresh. */
    public function getLastClosedState(int $userId, ?string $difficulty): ?array
    {
        $sql = "SELECT id, version, status, state FROM streetdeal_runs WHERE user_id = ? AND status <> 'open'";
        $params = [$userId];
        if ($difficulty !== null) {
            $sql .= ' AND difficulty = ?';
            $params[] = $difficulty;
        }
        $sql .= ' ORDER BY COALESCE(finished_at, updated_at) DESC, created_at DESC, id DESC LIMIT 1';

        $row = $this->execute($sql, $params)->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->projectRow($row);
    }

    public function act(int $userId, string $runId, int $version, string $requestId, array $intent, bool $isBot = false): array
    {
        self::checkIntent($intent);
        if (preg_match('/\A[a-f0-9]{32}\z/', $requestId) !== 1) {
            throw new RunRejected('bad_request');
        }

        $row = $this->execute(
            'SELECT * FROM streetdeal_runs WHERE id = ? AND user_id = ?',
            [$runId, $userId],
        )->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RunRejected('not_found');
        }

        $now = $this->now();
        $idle = $row['status'] === 'open' && (int) $row['updated_at'] < $now - self::IDLE_SECONDS;
        if ($idle) {
            $this->forfeitIdle($now, $userId, $runId);
        }
        ksort($intent);
        $request = ['version' => $version, 'intent' => $intent];
        $saved = $this->replay($runId, $requestId, $request);
        if ($saved !== null) {
            return $saved;
        }
        if ($idle || (int) $row['version'] !== $version || $row['status'] !== 'open') {
            throw new RunRejected('conflict');
        }
        // Each receipt for an open run advances its version in the same transaction.
        $moves = $this->execute('SELECT COUNT(*) FROM streetdeal_requests WHERE run_id = ?', [$runId])->fetchColumn();
        if ((int) $moves >= self::MAX_MOVES) {
            // A concurrent move may have just stored the last receipt.
            return $this->replay($runId, $requestId, $request) ?? throw new RunRejected('conflict');
        }

        $state = State::fromArray(json_decode($row['state'], true, flags: JSON_THROW_ON_ERROR));
        $pack = Pack::load('city');
        $rng = new HmacRng(hex2bin($row['rng_secret']), (int) $row['rng_counter']);
        try {
            Engine::apply($state, $intent, $pack, $rng);
        } catch (IntentRejected $e) {
            throw new RunRejected($e->getMessage(), previous: $e);
        }

        $nextVersion = $version + 1;
        $response = ['run' => $runId] + Projection::forClient($state, $pack, $nextVersion);

        // Start with the conditional write so SQLite need not upgrade a read transaction.
        $this->db->startTransaction();
        try {
            $now = $this->now();
            $finishedAt = $state->status === 'open' ? null : $now;
            $updated = $this->execute(
                'UPDATE streetdeal_runs
                 SET state = ?, status = ?, rng_counter = ?, version = ?, updated_at = ?, finished_at = ?,
                     is_bot = CASE WHEN is_bot = 1 THEN 1 ELSE ? END
                 WHERE id = ? AND version = ? AND updated_at >= ?',
                [
                    json_encode($state->toArray(), JSON_THROW_ON_ERROR), $state->status,
                    $rng->counter(), $nextVersion, $now, $finishedAt, (int) $isBot,
                    $runId, $version, $now - self::IDLE_SECONDS,
                ],
            );
            $applied = $updated->rowCount() === 1;
            if ($applied) {
                $this->execute(
                    'INSERT INTO streetdeal_requests (run_id, request_id, response, created_at) VALUES (?, ?, ?, ?)',
                    [$runId, $requestId, json_encode($request + ['response' => $response], JSON_THROW_ON_ERROR), $now],
                );
                if ($state->status === 'finished') {
                    $this->recordScore($runId, $state);
                }
                $this->db->closeTransaction();
            } else {
                $this->db->cancelTransaction();
            }
        } catch (Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        }

        if ($applied) {
            if ($state->status === 'finished') {
                (new LanPartyMirror($this->container))->mirror($runId);
            }
            return $response;
        }

        if ((int) $row['updated_at'] < $now - self::IDLE_SECONDS) {
            $this->forfeitIdle($now, $userId, $runId);
        }
        // A concurrent exact retry can lose the write race after missing the first lookup.
        return $this->replay($runId, $requestId, $request) ?? throw new RunRejected('conflict');
    }

    private function forfeitIdle(int $now, ?int $userId = null, ?string $runId = null): int
    {
        $sql = "UPDATE streetdeal_runs SET status = 'forfeit', finished_at = ?, version = version + 1
                WHERE status = 'open' AND updated_at < ?";
        $params = [$now, $now - self::IDLE_SECONDS];
        if ($userId !== null) {
            $sql .= ' AND user_id = ?';
            $params[] = $userId;
        }
        if ($runId !== null) {
            $sql .= ' AND id = ?';
            $params[] = $runId;
        }

        return $this->execute($sql, $params)->rowCount();
    }

    private function projectRow(array|false $row): array
    {
        if ($row === false) {
            throw new RunRejected('not_found');
        }

        $state = State::fromArray(json_decode($row['state'], true, flags: JSON_THROW_ON_ERROR));
        $state->status = $row['status'];
        return ['run' => $row['id']] + Projection::forClient($state, Pack::load('city'), (int) $row['version']);
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function recordScore(string $runId, State $state): void
    {
        // The conditional run update serializes writers for this run. Preserve its first score.
        $this->execute(
            "INSERT INTO streetdeal_scores
                (run_id, user_id, name, difficulty, ruleset, score, day, finished_at, is_bot, is_admin)
             SELECT r.id, r.user_id, COALESCE(NULLIF(u.name, ''), u.username), r.difficulty, r.ruleset,
                    ?, ?, r.finished_at, r.is_bot, CASE WHEN u.role = ? THEN 1 ELSE 0 END
             FROM streetdeal_runs r
             JOIN users u ON u.id = r.user_id
             WHERE r.id = ? AND NOT EXISTS (SELECT 1 FROM streetdeal_scores s WHERE s.run_id = r.id)",
            [$state->cash + $state->bank - $state->debt, $state->day, Role::APP_ADMIN, $runId],
        );
    }

    private function replay(string $runId, string $requestId, array $request): ?array
    {
        $json = $this->execute(
            'SELECT response FROM streetdeal_requests WHERE run_id = ? AND request_id = ?',
            [$runId, $requestId],
        )->fetchColumn();
        if ($json === false) {
            return null;
        }

        $saved = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if ($saved['version'] !== $request['version'] || $saved['intent'] !== $request['intent']) {
            throw new RunRejected('conflict');
        }

        return $saved['response'];
    }

    private function execute(string $sql, array $values): PDOStatement
    {
        // Prepare directly on PicoDb's connection to keep bound values out of its query logs.
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($values);
        return $statement;
    }
}
