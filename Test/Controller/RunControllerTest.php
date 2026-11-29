<?php

declare(strict_types=1);

require_once __DIR__.'/../EndpointHarness.php';

use Kanboard\Plugin\StreetDeal\Test\EndpointHarness;

final class RunControllerTest extends EndpointHarness
{
    private const NEW_RUN = 'street-deal/run/new';
    private const ACT = 'street-deal/run/act';
    private const STATE = 'street-deal/run/state';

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
        $this->assertError(404, 'not_found', $this->callEndpoint(self::STATE));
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
        $this->assertError(404, 'not_found', $this->callEndpoint(self::STATE));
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
