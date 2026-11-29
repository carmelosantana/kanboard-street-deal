<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\Projection;
use Kanboard\Plugin\StreetDeal\Engine\State;
use Kanboard\Plugin\StreetDeal\Model\AuditLog;
use Kanboard\Plugin\StreetDeal\Model\RunModel;
use Kanboard\Plugin\StreetDeal\Model\RunRejected;
use LogicException;
use PDO;
use stdClass;

final class RunController extends BaseController
{
    use JsonErrors;

    private const MAX_BODY_BYTES = 4096;

    public function create(): void
    {
        try {
            $userId = $this->userId();
            $form = $this->postForm(['difficulty']);
            $difficulty = $this->difficulty($form['difficulty']);
            $this->streetDealRateLimiter->consume($userId, 'new');

            $this->response->json((new RunModel($this->container))->create($userId, $difficulty, $this->isAgent($userId)));
        } catch (RunRejected $e) {
            $this->rejected($e, 'street-deal/run/new');
        }
    }

    public function state(): void
    {
        try {
            $userId = $this->userId();
            if ($this->request->getMethod() !== 'GET') {
                throw new RunRejected('bad_request');
            }

            $difficulty = $this->request->getStringParam('difficulty', null);
            $sql = "SELECT id, version, state FROM streetdeal_runs WHERE user_id = ? AND status = 'open'";
            $params = [$userId];
            if ($difficulty !== null) {
                $sql .= ' AND difficulty = ?';
                $params[] = $this->difficulty($difficulty);
            }
            $sql .= ' ORDER BY updated_at DESC, created_at DESC, id DESC LIMIT 1';
            $statement = $this->db->getConnection()->prepare($sql);
            $statement->execute($params);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                throw new RunRejected('not_found');
            }

            $state = State::fromArray(json_decode($row['state'], true, flags: JSON_THROW_ON_ERROR));
            $projection = Projection::forClient($state, Pack::load('city'), (int) $row['version']);
            $this->response->json(['run' => $row['id']] + $projection);
        } catch (RunRejected $e) {
            $this->rejected($e, 'street-deal/run/state');
        }
    }

    public function act(): void
    {
        $route = 'street-deal/run/act';
        $run = $this->request->getRawFormValues()['run'] ?? null;
        try {
            $userId = $this->userId();
            $form = $this->postForm(['run', 'version', 'request_id', 'intent']);
            $run = $form['run'];
            $requestId = $form['request_id'];
            $version = filter_var($form['version'], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'max_range' => 2147483647],
            ]);
            $intent = json_decode($form['intent'], false, 32);
            if ($version === false || (string) $version !== $form['version'] || !$intent instanceof stdClass
                || preg_match('/\A[a-f0-9]{32}\z/', $run) !== 1
                || preg_match('/\A[a-f0-9]{32}\z/', $requestId) !== 1
            ) {
                throw new RunRejected('bad_request');
            }

            $statement = $this->db->getConnection()->prepare('SELECT is_bot FROM streetdeal_runs WHERE id = ? AND user_id = ?');
            $statement->execute([$run, $userId]);
            $isBot = (int) $statement->fetchColumn() === 1 || $this->isAgent($userId);
            $this->streetDealRateLimiter->consume($userId, 'act', $isBot);

            $result = (new RunModel($this->container))->act($userId, $run, $version, $requestId, (array) $intent);
            $this->response->json($result);
        } catch (RunRejected $e) {
            $this->rejected($e, $route, $run);
        } catch (LogicException) {
            (new AuditLog($this->container))->failure('invariant', $route, $run);
            $this->response->json(['error' => 'Internal error'], 500);
        }
    }

    private function isAgent(int $userId): bool
    {
        return $this->streetDealAgentFilter->agentIds([$userId]) !== [];
    }

    /** @return array<string, string> */
    private function postForm(array $fields): array
    {
        if (!$this->request->isPost()
            || (int) $this->request->getServerVariable('CONTENT_LENGTH') > self::MAX_BODY_BYTES
            || strlen($this->request->getBody()) > self::MAX_BODY_BYTES
        ) {
            throw new RunRejected('bad_request');
        }

        try {
            $this->checkReusableCSRFParam();
        } catch (AccessForbiddenException $e) {
            throw new RunRejected('forbidden', previous: $e);
        }

        $form = $this->request->getRawFormValues();
        unset($form['csrf_token']);
        if (count($form) !== count($fields) || array_diff(array_keys($form), $fields) !== []) {
            throw new RunRejected('bad_request');
        }
        foreach ($form as $value) {
            if (!is_string($value)) {
                throw new RunRejected('bad_request');
            }
        }

        return $form;
    }
}
