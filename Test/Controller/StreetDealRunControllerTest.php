<?php

declare(strict_types=1);

require_once __DIR__.'/../EndpointHarness.php';

use Kanboard\Plugin\StreetDeal\Test\EndpointHarness;

final class StreetDealRunControllerTest extends EndpointHarness
{
    private const NEW_RUN = 'street-deal/run/new';
    private const ACT = 'street-deal/run/act';
    private const STATE = 'street-deal/run/state';

    // C13. Kills projecting an idle open run before forfeiting it.
    public function testStateForfeitsIdleRunBeforeLookingForAnOpenRun(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $this->pdo->prepare('UPDATE streetdeal_runs SET updated_at = ? WHERE id = ?')
            ->execute([time() - 8 * 86400, $run['run']]);

        [$status, $state] = $this->callEndpoint(self::STATE);
        $this->assertSame(200, $status);
        $this->assertNull($state['run']);
        $this->assertSame('forfeit', $state['last']['status']);
        [$row] = $this->runRows();
        $this->assertSame('forfeit', $row['status']);
        $this->assertSame($run['version'] + 1, (int) $row['version']);
    }

    // D12. Kills losing the end-of-run screen once the run closes, or showing a run from
    // another difficulty, another player, or an older closed run.
    public function testStateWithoutAnOpenRunReturnsTheCallersLatestClosedRun(): void
    {
        $older = $this->runs->create($this->player, 'classic', false);
        $latest = $this->runs->create($this->player, 'classic', false);
        $this->runs->create($this->player, 'fair', false);
        $this->runs->create($this->other, 'classic', false);
        $close = $this->pdo->prepare('UPDATE streetdeal_runs SET status = ?, updated_at = ?, finished_at = ? WHERE id = ?');
        $close->execute(['forfeit', $this->now + 10, null, $older['run']]);
        $close->execute(['dead', $this->now, $this->now + 20, $latest['run']]);
        [, $closed] = $this->callEndpoint(self::STATE, query: ['run' => $latest['run']]);

        $this->assertSame([200, ['run' => null, 'last' => $closed]], $this->callEndpoint(self::STATE, query: ['difficulty' => 'classic']));
        $this->assertSame('dead', $closed['status']);
        $this->assertSame([], $closed['legal']);
        $this->assertSame('open', $this->callEndpoint(self::STATE, query: ['difficulty' => 'fair'])[1]['status']);
    }

    // C1. Kills returning a 404 for an empty difficulty or ignoring an explicit run ID.
    public function testStateDistinguishesNoOpenRunFromAnInaccessibleRunId(): void
    {
        $classic = $this->runs->create($this->player, 'classic', false);
        $foreign = $this->runs->create($this->other, 'fair', false);

        $this->assertSame([200, ['run' => null, 'last' => null]], $this->callEndpoint(self::STATE, query: ['difficulty' => 'fair']));
        $this->assertSame([200, $classic], $this->callEndpoint(self::STATE, query: ['run' => $classic['run']]));
        foreach ([$foreign['run'], str_repeat('0', 32)] as $id) {
            $this->assertError(404, 'not_found', $this->callEndpoint(self::STATE, query: ['run' => $id]));
        }
    }

    // C13/C14. Kills accepting a move over the cap or omitting its endpoint audit.
    public function testActAuditsMoveLimitConflict(): void
    {
        $run = $this->runs->create($this->player, 'classic', true);
        $receipt = $this->pdo->prepare(
            'INSERT INTO streetdeal_requests (run_id, request_id, response, created_at) VALUES (?, ?, ?, ?)'
        );
        for ($move = 1; $move <= 2000; $move++) {
            $receipt->execute([$run['run'], sprintf('%032x', $move), '{}', time()]);
        }
        $this->pdo->prepare('UPDATE streetdeal_runs SET version = 2000 WHERE id = ?')->execute([$run['run']]);
        $run['version'] = 2000;
        $this->captureAudit();

        $this->assertError(409, 'conflict', $this->post(self::ACT, $this->move($run, 2001)));
        $this->assertAudit("streetdeal conflict user={$this->player} run={$run['run']} route=".self::ACT);
    }

    // C14. Kills dropping an audit event or logging raw inputs, state or credentials.
    public function testWebRejectionsEmitOneMinimalAuditLineEach(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $foreign = $this->runs->create($this->other, 'classic', false);
        $secret = $this->runRows()[0]['rng_secret'];
        $this->captureAudit();
        $this->assertError(400, 'bad_request', $this->post(self::NEW_RUN, ['difficulty' => 'invalid']));
        $this->assertError(400, 'bad_request', $this->post(self::ACT, array_replace($this->move($run), ['run' => $secret])));
        $this->assertError(403, 'forbidden', $this->callEndpoint(self::ACT, 'POST', $this->move($run)));
        $this->assertError(404, 'not_found', $this->post(self::ACT, $this->move($foreign)));
        $this->assertError(409, 'conflict', $this->post(self::ACT, array_replace($this->move($run), ['version' => '1'])));
        for ($request = 1; $request <= 8; $request++) {
            [$status, $run] = $this->post(self::ACT, $this->move($run, $request));
            $this->assertSame(200, $status);
        }
        $this->assertError(429, 'rate_limited', $this->post(self::ACT, $this->move($run, 9)));
        $this->assertAudit(
            "streetdeal bad_request user={$this->player} run=- route=".self::NEW_RUN,
            "streetdeal bad_request user={$this->player} run=- route=".self::ACT,
            "streetdeal forbidden user={$this->player} run={$run['run']} route=".self::ACT,
            "streetdeal not_found user={$this->player} run={$foreign['run']} route=".self::ACT,
            "streetdeal conflict user={$this->player} run={$run['run']} route=".self::ACT,
            "streetdeal rate_limited user={$this->player} run={$run['run']} route=".self::ACT,
        );
    }

    // C8/C14. Kills skipping the invariant or letting it escape the endpoint.
    public function testActAuditsInvariantAndLeavesTheRunAndVersionUnchanged(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $this->breakGunInvariant($run['run']);
        $before = $this->runRows();
        $this->captureAudit();

        $this->assertSame([500, ['error' => 'Internal error']], $this->post(self::ACT, $this->move($run)));
        $this->assertSame($before, $this->runRows());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_requests')->fetchColumn());
        $this->assertAudit("streetdeal invariant user={$this->player} run={$run['run']} route=".self::ACT);
    }

    // C5. Kills removing checkReusableCSRFParam() from either POST action path.
    public function testPostRequiresReusableCsrfAndDoesNotMutateRunsOnFailure(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $before = $this->runRows();
        foreach ([self::NEW_RUN => ['difficulty' => 'classic'], self::ACT => $this->move($run)] as $path => $fields) {
            foreach ([[], ['csrf_token' => 'invalid']] as $token) {
                $this->assertError(403, 'forbidden', $this->callEndpoint($path, 'POST', $fields + $token));
            }
            $this->assertError(400, 'bad_request', $this->callEndpoint($path, 'GET', $fields + ['csrf_token' => $this->csrf]));
        }
        $this->assertSame($before, $this->runRows());
    }

    // C5/C6. Kills measuring only parsed fields or ignoring extra form keys.
    public function testPostsRejectOversizedBodiesAndUnknownFields(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $before = $this->runRows();
        foreach ([self::NEW_RUN => ['difficulty' => 'fair'], self::ACT => $this->move($run)] as $path => $fields) {
            $form = $fields + ['csrf_token' => $this->csrf];
            $body = str_pad(http_build_query($form), 4097, '&');
            $this->assertError(400, 'bad_request', $this->callEndpoint($path, 'POST', $form, body: $body));
            $this->assertError(400, 'bad_request', $this->callEndpoint($path, 'POST', $form + ['is_bot' => '1']));
        }
        $this->assertSame($before, $this->runRows());
    }

    // C6. An array or scalar never gets as far as version checking, even on a stale request.
    public function testActRequiresAJsonObjectAndBoundedVersion(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $before = $this->runRows();
        foreach (['[{"t":"deposit","n":1}]', 'null', '42', '"deposit"', '{'] as $intent) {
            $form = array_replace($this->move($run), ['version' => '1', 'intent' => $intent]);
            $this->assertError(400, 'bad_request', $this->post(self::ACT, $form));
        }
        foreach (['-1', '1e0', '2147483648', ['0']] as $version) {
            $this->assertError(400, 'bad_request', $this->post(self::ACT, array_replace($this->move($run), ['version' => $version])));
        }
        $this->assertSame($before, $this->runRows());
    }

    // C1/C9. Kills omitting ownership, open status or the version check.
    public function testStateAndActOnlyExposeTheCallersRunAndMapConflicts(): void
    {
        $other = $this->runs->create($this->other, 'classic', false);
        $this->assertSame([200, ['run' => null, 'last' => null]], $this->callEndpoint(self::STATE));
        $this->assertError(404, 'not_found', $this->post(self::ACT, $this->move($other)));
        [$status, $run] = $this->post(self::NEW_RUN, ['difficulty' => 'classic']);
        $this->assertSame(200, $status);
        $this->assertSame([200, $run], $this->callEndpoint(self::STATE));

        $fair = $this->runs->create($this->player, 'fair', false);
        $this->assertSame([200, $fair], $this->callEndpoint(self::STATE, query: ['difficulty' => 'fair']));

        [$status, $after] = $this->post(self::ACT, $this->move($run));
        $this->assertSame(200, $status);
        $this->assertSame($run['cash'] - 1, $after['cash']);
        $this->assertSame([200, $after], $this->callEndpoint(self::STATE, query: ['difficulty' => 'classic']));
        $before = $this->runRows();
        $this->assertError(409, 'conflict', $this->post(self::ACT, $this->move($run, 2)));
        $this->assertSame($before, $this->runRows());

        $this->pdo->exec("UPDATE streetdeal_runs SET status = 'forfeit'");
        [$status, $closed] = $this->callEndpoint(self::STATE);
        $this->assertSame(200, $status);
        $this->assertNull($closed['run']);
        $this->assertContains($closed['last']['run'], [$run['run'], $fair['run']]);
        $this->assertSame('forfeit', $closed['last']['status']);
    }

    // C13. Kills bypassing the act limiter, using the human bucket for bots or refilling too fast.
    public function testActLimitsHumanAndBotBurstsAndRefillsAtTheirOwnPace(): void
    {
        foreach ([false, true] as $bot) {
            $run = $this->runs->create($this->player, 'classic', $bot);
            $burst = $bot ? 20 : 10;
            $interval = $bot ? 50_000 : 200_000;
            for ($request = 1; $request <= $burst; $request++) {
                [$status, $run] = $this->post(self::ACT, $this->move($run, $request));
                $this->assertSame(200, $status);
            }

            $before = $this->runRows();
            $form = $this->move($run, $request);
            $this->assertError(429, 'rate_limited', $this->post(self::ACT, $form));
            $this->now += $interval - 1;
            $this->assertError(429, 'rate_limited', $this->post(self::ACT, $form));
            $this->assertSame($before, $this->runRows());
            $this->now++;
            $this->assertSame(200, $this->post(self::ACT, $form)[0]);
        }
    }

    // C13. Kills bypassing the create limiter or charging each difficulty to a separate bucket.
    public function testNewRunLimitsTenStartsAcrossDifficultiesAndRefills(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(200, $this->post(self::NEW_RUN, ['difficulty' => $i % 2 ? 'fair' : 'classic'])[0]);
        }
        $before = $this->runRows();
        $form = ['difficulty' => 'classic'];
        $this->now += 359_999_999;
        $this->assertError(429, 'rate_limited', $this->post(self::NEW_RUN, $form));
        $this->assertSame($before, $this->runRows());
        $this->now++;
        $this->assertSame(200, $this->post(self::NEW_RUN, $form)[0]);
    }

    private function move(array $run, int $request = 1): array
    {
        return [
            'run' => $run['run'],
            'version' => (string) $run['version'],
            'request_id' => sprintf('%032x', $request),
            'intent' => '{"t":"deposit","n":1}',
        ];
    }

    private function post(string $path, array $fields): array
    {
        return $this->callEndpoint($path, 'POST', $fields + ['csrf_token' => $this->csrf]);
    }
}
