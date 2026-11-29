<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Api;

use BadFunctionCallException;
use InvalidArgumentException;
use JsonRPC\Exception\ResponseException;
use Kanboard\Core\Base;
use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\Projection;
use Kanboard\Plugin\StreetDeal\Engine\State;
use Kanboard\Plugin\StreetDeal\Model\AuditLog;
use Kanboard\Plugin\StreetDeal\Model\RunModel;
use Kanboard\Plugin\StreetDeal\Model\RunRejected;
use LogicException;
use PDO;
use Throwable;

final class StreetDealProcedure extends Base
{
    public function beforeProcedure(string $procedure): void
    {
        // Kanboard's JSON-RPC handler discovers methods through reflection.
        if (!in_array($procedure, ['streetDealNewRun', 'streetDealGetState', 'streetDealAct'], true)) {
            throw new BadFunctionCallException('Unable to find the procedure');
        }
    }

    public function streetDealNewRun(mixed $difficulty): array
    {
        return $this->respond(__FUNCTION__, function (int $userId) use ($difficulty): array {
            if (!is_string($difficulty)) {
                throw new RunRejected('bad_request');
            }
            try {
                Difficulty::get($difficulty);
            } catch (InvalidArgumentException $e) {
                throw new RunRejected('bad_request', previous: $e);
            }

            $this->streetDealRateLimiter->consume($userId, 'new');
            return (new RunModel($this->container))->create($userId, $difficulty, true);
        });
    }

    public function streetDealGetState(mixed $run): array
    {
        return $this->respond(__FUNCTION__, function (int $userId) use ($run): array {
            $this->checkRunId($run);
            $statement = $this->db->getConnection()->prepare(
                'SELECT version, status, state FROM streetdeal_runs WHERE id = ? AND user_id = ?',
            );
            $statement->execute([$run, $userId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                throw new RunRejected('not_found');
            }

            $state = State::fromArray(json_decode($row['state'], true, flags: JSON_THROW_ON_ERROR));
            $state->status = $row['status'];
            return ['run' => $run] + Projection::forClient($state, Pack::load('city'), (int) $row['version']);
        }, $run);
    }

    public function streetDealAct(mixed $run, mixed $version, mixed $request_id, mixed $intent): array
    {
        return $this->respond(__FUNCTION__, function (int $userId) use ($run, $version, $request_id, $intent): array {
            $this->checkRunId($run);
            if (!is_int($version) || $version < 0 || $version > 2147483647
                || !is_string($request_id) || preg_match('/\A[a-f0-9]{32}\z/', $request_id) !== 1
                || !is_array($intent) || array_is_list($intent)
            ) {
                throw new RunRejected('bad_request');
            }

            $statement = $this->db->getConnection()->prepare(
                'SELECT is_bot FROM streetdeal_runs WHERE id = ? AND user_id = ?',
            );
            $statement->execute([$run, $userId]);
            $isBot = $statement->fetchColumn();
            if ($isBot === false) {
                throw new RunRejected('not_found');
            }
            if ((int) $isBot !== 1) {
                throw new RunRejected('forbidden');
            }

            $this->streetDealRateLimiter->consume($userId, 'act', true);
            return (new RunModel($this->container))->act($userId, $run, $version, $request_id, $intent);
        }, $run);
    }

    private function checkRunId(mixed $run): void
    {
        if (!is_string($run) || preg_match('/\A[a-f0-9]{32}\z/', $run) !== 1) {
            throw new RunRejected('bad_request');
        }
    }

    private function respond(string $route, callable $action, mixed $run = null): array
    {
        try {
            $userId = $this->userSession->getId();
            if ($userId <= 0) {
                throw new RunRejected('forbidden');
            }

            return $action($userId);
        } catch (RunRejected $e) {
            $reason = $e->getMessage();
            $code = match ($reason) {
                'bad_request' => -32602,
                'forbidden' => 403,
                'not_found' => 404,
                'conflict' => 409,
                'rate_limited' => 429,
                default => -32603,
            };
            if ($code === -32603) {
                $reason = 'internal_error';
            }
        } catch (Throwable $e) {
            $code = -32603;
            $reason = $route === 'streetDealAct' && $e instanceof LogicException ? 'invariant' : 'internal_error';
        }

        (new AuditLog($this->container))->failure($reason, $route, $run);
        throw new ResponseException($code === -32603 ? 'Internal error' : $reason, $code);
    }
}
