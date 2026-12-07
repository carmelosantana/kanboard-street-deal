<?php

declare(strict_types=1);

require_once __DIR__.'/../EndpointHarness.php';

use JsonRPC\Request\RequestParser;
use Kanboard\Plugin\StreetDeal\Model\AgentFilter;
use Kanboard\Plugin\StreetDeal\Model\RateLimiter;
use Kanboard\Plugin\StreetDeal\Model\RunRejected;
use Kanboard\Plugin\StreetDeal\Model\ScoreModel;
use Kanboard\Plugin\StreetDeal\Plugin;
use Kanboard\Plugin\StreetDeal\Test\EndpointHarness;
use Kanboard\ServiceProvider\ApiProvider;

final class StreetDealProcedureTest extends EndpointHarness
{
    private const USER_TOKEN = 'streetdeal-test-user-token';
    private const REQUEST_ID = '00000000000000000000000000000001';

    // C13. Kills returning open state or accepting a new move on a directly accessed idle run.
    public function testApiGetStateAndActForfeitIdleRuns(): void
    {
        $viewed = $this->runs->create($this->other, 'classic', true);
        $played = $this->runs->create($this->other, 'fair', true);
        $this->pdo->prepare('UPDATE streetdeal_runs SET updated_at = ? WHERE user_id = ?')
            ->execute([time() - 8 * 86400, $this->other]);

        $this->assertSame('conflict', $this->rpc('streetDealAct', $this->move($played))['error']['message']);
        $state = $this->procedureResult('streetDealGetState', ['run' => $viewed['run']]);
        $this->assertSame('forfeit', $state['status']);
        $this->assertSame([], $state['legal']);
        $this->assertSame($viewed['version'] + 1, $state['version']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_requests')->fetchColumn());
    }

    // C6. Kills deferring width or scalar checks until after the version check or receipt lookup.
    public function testApiRejectsOversizedAndNestedIntentsBeforeCheckingVersion(): void
    {
        $run = $this->runs->create($this->other, 'classic', true);
        $before = $this->runRows();
        $run['version']++;

        foreach ([array_fill_keys(range(1, 10000), 1), ['t' => 'deposit', 'n' => [1]], ['t' => null]] as $intent) {
            $this->assertSame('bad_request', $this->rpc('streetDealAct', $this->move($run, $intent))['error']['message']);
        }
        $this->assertSame($before, $this->runRows());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_requests')->fetchColumn());
    }

    // C6. Kills letting an unbounded intent string reach the run lookup or the rate limiter.
    public function testApiRejectsLongIntentStringsBeforeLookingUpTheRun(): void
    {
        $missing = ['run' => str_repeat('0', 32), 'version' => 0];
        foreach ([
            ['t' => str_repeat('go', 5000)],
            ['t' => 'go', 'p' => str_repeat('x', 33)],
            ['t' => 'answer', 'v' => str_repeat('r', 1000)],
            ['t' => 'buy', 'g' => str_repeat('g', 33), 'n' => 1],
            [str_repeat('k', 33) => 1],
        ] as $intent) {
            $this->assertSame('bad_request', $this->rpc('streetDealAct', $this->move($missing, $intent))['error']['message']);
        }
    }

    // Core's unit harness omits the API provider. Register the real middleware and dispatcher.
    protected function setUp(): void
    {
        parent::setUp();
        $this->container['userModel']->update(['id' => $this->other, 'api_access_token' => self::USER_TOKEN]);
        $this->container['configModel']->save(['api_token' => 'streetdeal-test-app-token']);
    }

    // C8/C14. Kills swallowing the invariant without auditing or persisting the failed move.
    public function testApiActAuditsInvariantAndLeavesTheRunAndVersionUnchanged(): void
    {
        $run = $this->runs->create($this->other, 'classic', true);
        $this->breakGunInvariant($run['run']);
        $before = $this->runRows();
        $this->captureAudit();

        $error = $this->rpc('streetDealAct', $this->move($run))['error'];
        $this->assertSame(-32603, $error['code']);
        $this->assertSame('Internal error', $error['message']);
        $this->assertSame($before, $this->runRows());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_requests')->fetchColumn());
        $this->assertAudit("streetdeal invariant user={$this->other} run={$run['run']} route=streetDealAct");
    }

    // C14. Kills letting unexpected rejection messages fall through the match or reach the log.
    public function testApiUnknownRejectionUsesTheGenericErrorAndAuditLine(): void
    {
        $this->procedureResult('streetDealNewRun', ['difficulty' => 'classic']);
        [$row] = $this->runRows();
        // Replace the limiter service already resolved by the first RPC call.
        unset($this->container['streetDealRateLimiter']);
        $this->container['streetDealRateLimiter'] = new RateLimiter(
            $this->container,
            static fn () => throw new RunRejected($row['rng_secret']),
        );
        $this->captureAudit();

        $error = $this->rpc('streetDealNewRun', ['difficulty' => 'classic'])['error'];
        $this->assertSame(-32603, $error['code']);
        $this->assertSame('Internal error', $error['message']);
        $this->assertAudit("streetdeal internal_error user={$this->other} run=- route=streetDealNewRun");
    }

    // C14. Kills logging agent detection failures on every lookup or including the database error.
    public function testAgentDetectionFailureIsLoggedOnlyOncePerRequest(): void
    {
        $this->captureAudit();
        $filter = new AgentFilter($this->container, StreetDealFailingAgentRoster::class);
        $this->assertSame([], $filter->agentIds([$this->player]));
        $this->assertSame([], $filter->agentIds([$this->other]));
        $this->assertAudit('StreetDeal: agent detection failed.');
    }

    // D15/C11. Kills taking is_bot or user_id from parameters, or ranking API play as human.
    public function testApiRunBelongsToTheAuthenticatedUserAndRanksAsBot(): void
    {
        foreach (['is_bot' => false, 'user_id' => $this->player] as $field => $value) {
            $this->assertSame(-32602, $this->rpc('streetDealNewRun', ['difficulty' => 'classic', $field => $value])['error']['code']);
        }
        $this->assertSame([], $this->runRows());

        $run = $this->procedureResult('streetDealNewRun', ['difficulty' => 'classic']);
        [$row] = $this->runRows();
        $this->assertSame($this->other, (int) $row['user_id']);
        $this->assertSame(1, (int) $row['is_bot']);

        $state = json_decode($row['state'], true, flags: JSON_THROW_ON_ERROR);
        $state['day'] = 30;
        $state['pending'] = ['type' => 'coat', 'cost' => 400, 'capacity' => 20];
        $this->pdo->prepare('UPDATE streetdeal_runs SET state = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_THROW_ON_ERROR), $run['run']]);
        $finished = $this->procedureResult('streetDealAct', $this->move($run, ['t' => 'answer', 'v' => 'no']));
        $this->assertSame('finished', $finished['status']);
        $this->assertSame($finished, $this->procedureResult('streetDealGetState', ['run' => $run['run']]));

        $scores = new ScoreModel($this->container);
        $this->assertSame(['other'], array_column($scores->top('classic', 'city-1', 'bots'), 'name'));
        $this->assertSame([], $scores->top('classic', 'city-1', 'humans'));
    }

    // C1/C9. Kills removing ownership, returning private state, or bypassing RunModel's version and replay checks.
    public function testApiSharesWebProjectionAndEnforcesVersionAndIdempotency(): void
    {
        $foreign = $this->runs->create($this->player, 'classic', false);
        $run = $this->procedureResult('streetDealNewRun', ['difficulty' => 'classic']);
        $this->assertSame([200, $run], $this->callEndpoint('street-deal/run/state'));
        $this->assertSame($run, $this->procedureResult('streetDealGetState', ['run' => $run['run']]));
        $this->captureAudit();
        $this->assertSame('not_found', $this->rpc('streetDealGetState', ['run' => $foreign['run']])['error']['message']);
        $this->assertSame('not_found', $this->rpc('streetDealAct', $this->move($foreign))['error']['message']);

        $move = $this->move($run);
        $after = $this->procedureResult('streetDealAct', $move);
        $this->assertSame($run['version'] + 1, $after['version']);
        $this->assertSame($run['cash'] - 1, $after['cash']);
        $this->assertSame([200, $after], $this->callEndpoint('street-deal/run/state'));
        $rows = $this->runRows();
        $this->assertSame($after, $this->procedureResult('streetDealAct', $move));
        $this->assertSame('conflict', $this->rpc('streetDealAct', $this->move($run, ['t' => 'deposit', 'n' => 2]))['error']['message']);
        $this->assertSame('conflict', $this->rpc('streetDealAct', array_replace($move, ['request_id' => str_repeat('2', 32)]))['error']['message']);
        $this->assertSame($rows, $this->runRows());
        $this->assertAudit(
            "streetdeal not_found user={$this->other} run={$foreign['run']} route=streetDealGetState",
            "streetdeal not_found user={$this->other} run={$foreign['run']} route=streetDealAct",
            "streetdeal conflict user={$this->other} run={$run['run']} route=streetDealAct",
            "streetdeal conflict user={$this->other} run={$run['run']} route=streetDealAct",
        );
    }

    // D11/D15. Kills reading the superseded status from serialized state or letting API moves rank as human.
    public function testApiCannotMoveHumanRunsAndReportsForfeits(): void
    {
        $human = $this->runs->create($this->other, 'classic', false);
        $before = $this->runRows();
        $this->assertSame('forbidden', $this->rpc('streetDealAct', $this->move($human))['error']['message']);
        $this->assertSame($before, $this->runRows());

        $this->procedureResult('streetDealNewRun', ['difficulty' => 'classic']);
        $forfeit = $this->procedureResult('streetDealGetState', ['run' => $human['run']]);
        $this->assertSame('forfeit', $forfeit['status']);
        $this->assertSame([], $forfeit['legal']);
    }

    // C1. Kills treating an authenticated app token as a player identity.
    public function testAppTokenWithoutUserContextCannotCallTheProcedures(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $before = $this->runRows();
        unset($_SESSION['user']);
        foreach ([
            'streetDealNewRun' => ['difficulty' => 'classic'],
            'streetDealGetState' => ['run' => $run['run']],
            'streetDealAct' => $this->move($run),
        ] as $method => $params) {
            $this->assertSame('forbidden', $this->rpc($method, $params, app: true)['error']['message']);
        }
        $this->assertSame($before, $this->runRows());
    }

    // D15. Kills hard-coding human web runs, or requiring the optional Agents plugin.
    public function testWebCreationUsesAgentFilterAndDefaultsToHumanWithoutAgents(): void
    {
        foreach ([1 => StreetDealTestAgentRoster::class, 0 => 'StreetDealMissingAgentRoster'] as $isBot => $roster) {
            $this->container['streetDealAgentFilter'] = new AgentFilter($this->container, $roster);
            [$status, $run] = $this->callEndpoint('street-deal/run/new', 'POST', [
                'difficulty' => 'classic',
                'csrf_token' => $this->csrf,
            ]);
            $this->assertSame(200, $status);
            $read = $this->pdo->prepare('SELECT is_bot FROM streetdeal_runs WHERE id = ?');
            $read->execute([$run['run']]);
            $this->assertSame($isBot, (int) $read->fetchColumn());
        }
    }

    // D15/C13. Kills using only the run's stored flag for an agent acting on an older human run.
    public function testWebAgentUsesBotActRateLimitOnExistingRun(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $this->container['streetDealAgentFilter'] = new AgentFilter($this->container, StreetDealTestAgentRoster::class);

        for ($request = 1; $request <= 20; $request++) {
            [$status, $run] = $this->callEndpoint('street-deal/run/act', 'POST', $this->webMove($run, $request));
            $this->assertSame(200, $status, "Agent move $request");
        }

        $form = $this->webMove($run, $request);
        $this->assertError(429, 'rate_limited', $this->callEndpoint('street-deal/run/act', 'POST', $form));
        $this->now += 49_999;
        $this->assertError(429, 'rate_limited', $this->callEndpoint('street-deal/run/act', 'POST', $form));
        $this->now++;
        $this->assertSame(200, $this->callEndpoint('street-deal/run/act', 'POST', $form)[0]);
    }

    // D15/C12. Kills omitting the promotion write or demoting a run after agent detection stops.
    public function testWebAgentPromotesAnOldHumanRunAndItsScoreStaysOnTheBotsList(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $this->container['streetDealAgentFilter'] = new AgentFilter($this->container, StreetDealTestAgentRoster::class);
        [$status, $run] = $this->callEndpoint('street-deal/run/act', 'POST', $this->webMove($run, 1));
        $this->assertSame(200, $status);
        [$row] = $this->runRows();
        $this->assertSame(1, (int) $row['is_bot']);

        $state = json_decode($row['state'], true, flags: JSON_THROW_ON_ERROR);
        $state['day'] = 30;
        $state['pending'] = ['type' => 'coat', 'cost' => 400, 'capacity' => 20];
        $this->pdo->prepare('UPDATE streetdeal_runs SET state = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_THROW_ON_ERROR), $run['run']]);
        $this->container['streetDealAgentFilter'] = new AgentFilter($this->container, 'StreetDealMissingAgentRoster');
        $form = array_replace($this->webMove($run, 2), ['intent' => '{"t":"answer","v":"no"}']);
        [$status, $finished] = $this->callEndpoint('street-deal/run/act', 'POST', $form);
        $this->assertSame(200, $status);
        $this->assertSame('finished', $finished['status']);
        $scores = new ScoreModel($this->container);
        $this->assertSame([self::PLAYER_NAME], array_column($scores->top('classic', 'city-1', 'bots'), 'name'));
        $this->assertSame([], $scores->top('classic', 'city-1', 'humans'));
    }

    private function webMove(array $run, int $request): array
    {
        return [
            'run' => $run['run'],
            'version' => (string) $run['version'],
            'request_id' => sprintf('%032x', $request),
            'intent' => '{"t":"deposit","n":1}',
            'csrf_token' => $this->csrf,
        ];
    }

    private function move(array $run, array $intent = ['t' => 'deposit', 'n' => 1]): array
    {
        return ['run' => $run['run'], 'version' => $run['version'], 'request_id' => self::REQUEST_ID, 'intent' => $intent];
    }

    private function procedureResult(string $method, array $params): array
    {
        $response = $this->rpc($method, $params);
        $this->assertArrayHasKey('result', $response, json_encode($response, JSON_THROW_ON_ERROR));
        return $response['result'];
    }

    private function rpc(string $method, array $params, bool $app = false): array
    {
        if (!isset($this->container['api'])) {
            $this->container->register(new ApiProvider());
            (new Plugin($this->container))->initialize();
        }
        $api = $this->container['api'];
        $middleware = $api->getMiddlewareHandler()
            ->withUsername($app ? 'jsonrpc' : 'other')
            ->withPassword($app ? 'streetdeal-test-app-token' : self::USER_TOKEN);
        $body = RequestParser::create()
            ->withPayload(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])
            ->withMiddlewareHandler($middleware)
            ->withProcedureHandler($api->getProcedureHandler())
            ->parse();
        foreach ($this->runRows() as $row) {
            $this->assertStringNotContainsString($row['rng_secret'], $body);
        }
        $this->assertStringNotContainsString('"rng_secret"', $body);
        $this->assertStringNotContainsString('"rng_counter"', $body);
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }
}

final class StreetDealTestAgentRoster
{
    public function agentIds(array $userIds): array
    {
        return $userIds;
    }
}

final class StreetDealFailingAgentRoster
{
    public function agentIds(array $userIds): array
    {
        throw new \PicoDb\SQLException('Private database details');
    }
}
