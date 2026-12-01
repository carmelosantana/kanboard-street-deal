<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Test\Controller;

require_once __DIR__.'/../EndpointHarness.php';

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\LanParty\Model\ScoreRejected;
use Kanboard\Plugin\StreetDeal\Test\EndpointHarness;

final class StreetDealLanPartyControllerTest extends EndpointHarness
{
    private const NOW = 1_800_000_000;
    private array $calls = [];

    public static function deskCases(): array
    {
        return [
            'player with pending scores' => [false, true, true, false],
            'admin with pending scores' => [true, true, true, true],
            'admin with no pending scores' => [true, false, true, false],
            'admin before game registration' => [true, true, false, false],
        ];
    }

    // D9. Kills copying from the Desk GET or offering the form outside the registered admin flow.
    /** @dataProvider deskCases */
    public function testDeskIsReadOnlyAndShowsFormOnlyWhenEligible(bool $admin, bool $pending, bool $registered, bool $show): void
    {
        $this->setAdmin($admin);
        $this->installRecorder($registered);
        if ($pending) {
            $this->seedScore(1, self::NOW, $this->player);
        }
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET']);
        $response = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['html'])->getMock();
        $response->expects($this->once())->method('html')->willReturnCallback(function (string $body) use ($show): void {
            if (!$show) {
                self::assertStringNotContainsString('Copy scores to LAN Party', $body);
                return;
            }
            $url = $this->container['helper']->url->href('StreetDealLanPartyController', 'backfill', ['plugin' => 'StreetDeal']);
            self::assertStringContainsString('<form method="post" action="'.$url.'">', $body);
            self::assertStringContainsString('Copy scores to LAN Party', $body);
            self::assertStringContainsString('Pending scores: 1', $body);
            self::assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $body, $matches));
            self::assertTrue($this->container['token']->validateReusableCSRFToken($matches[1]));
        });
        $this->container['response'] = $response;
        $this->dispatch('street-deal');

        self::assertSame([], $this->calls);
    }

    // D9. Kills rendering a raw value for the count, even if the template receives nonnumeric data.
    public function testDeskTemplateEscapesThePendingCount(): void
    {
        $body = $this->container['template']->render('StreetDeal:desk/index', [
            'lanPartyPending' => '<img src=x onerror=1>',
            'csrfToken' => $this->csrf,
            'city' => [],
        ]);
        self::assertStringContainsString('Pending scores: &lt;img src=x onerror=1&gt;', $body);
    }

    public static function deniedRequests(): array
    {
        return [
            'non-admin with token' => [false, 'POST', 'valid'],
            'admin without token' => [true, 'POST', null],
            'admin with invalid token' => [true, 'POST', 'invalid'],
            'admin using GET' => [true, 'GET', 'valid'],
        ];
    }

    // D9. Kills omitting any one of the admin, POST or CSRF checks.
    /** @dataProvider deniedRequests */
    public function testBackfillRejectsUnauthorizedRequests(bool $admin, string $method, ?string $token): void
    {
        $this->setAdmin($admin);
        $this->installRecorder();
        $this->seedScore(1, self::NOW, $this->player);
        $this->setRequest($method, $token);

        try {
            $this->dispatch('street-deal/lanparty/backfill');
            self::fail('Expected AccessForbiddenException');
        } catch (AccessForbiddenException) {
            self::assertSame([], $this->calls);
        }
    }

    // D9. Kills raising the limit, losing the stable oldest-first order or score fields, filtering disabled users,
    // and showing incorrect flash counts. Run 1 is newest and runs 2 and 3 share a timestamp.
    public function testAdminCopiesAtMostOneBatchPerPost(): void
    {
        $this->setAdmin(true);
        $this->installRecorder();
        $disabled = (new UserModel($this->container))->create(['username' => 'disabled', 'is_active' => 0]);
        for ($index = 101; $index >= 1; --$index) {
            $this->seedScore($index, $index === 1 ? self::NOW + 200 : self::NOW + max(2, $index - 1), $index === 2 ? $disabled : $this->player);
        }

        $this->assertCopy('Copied 100 scores to LAN Party; 0 skipped; 1 left.');
        self::assertSame(range(2, 101), array_column($this->calls, 2));
        self::assertSame(['streetdeal', $disabled, 2, [
            'mode' => 'fair',
            'season' => 'city-1',
            'run_ref' => 'sd-'.sprintf('%032x', 2),
            'bots' => true,
            'finished_at' => self::NOW + 2,
        ]], $this->calls[0]);

        $this->assertCopy('Copied 1 scores to LAN Party; 0 skipped; 0 left.');
        $this->assertCopy('Copied 0 scores to LAN Party; 0 skipped; 0 left.');
        self::assertSame([...range(2, 101), 1], array_column($this->calls, 2));
    }

    // D9. Kills omitting permanent refusals from the flash or retrying them on subsequent POSTs.
    public function testAdminSeesSkippedScoreCount(): void
    {
        if (!class_exists(ScoreRejected::class)) {
            $this->markTestSkipped('LAN Party ScoreRejected is unavailable.');
        }
        $this->setAdmin(true);
        $this->installRecorder(reject: true);
        $this->seedScore(1, self::NOW, $this->player);
        $this->captureAudit();

        $this->assertCopy('Copied 0 scores to LAN Party; 1 skipped; 0 left.');
        $this->assertCopy('Copied 0 scores to LAN Party; 0 skipped; 0 left.');
        self::assertCount(1, $this->calls);
    }

    private function assertCopy(string $message): void
    {
        $this->setRequest('POST', 'valid');
        $response = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['redirect'])->getMock();
        $response->expects($this->once())->method('redirect')->with(
            $this->container['helper']->url->to('StreetDealDeskController', 'index', ['plugin' => 'StreetDeal']),
        );
        $this->container['response'] = $response;

        $this->dispatch('street-deal/lanparty/backfill');
        self::assertSame($message, $this->container['flash']->getMessage('success'));
    }

    private function setRequest(string $method, ?string $token): void
    {
        $form = $token === null ? [] : ['csrf_token' => $token === 'valid' ? $this->csrf : $token];
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => $method], [], $form);
    }

    private function setAdmin(bool $admin): void
    {
        $user = (new UserModel($this->container))->getById($this->player);
        $user['role'] = $admin ? Role::APP_ADMIN : Role::APP_USER;
        $this->container['userSession']->initialize($user);
    }

    private function seedScore(int $index, int $finishedAt, int $userId): void
    {
        $this->pdo->prepare('INSERT INTO streetdeal_scores
            (run_id, user_id, name, difficulty, ruleset, score, day, finished_at, is_bot, is_admin)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([sprintf('%032x', $index), $userId, 'player', 'fair', 'city-1', $index, 30, $finishedAt, (int) ($index === 2), 0]);
    }

    private function installRecorder(bool $registered = true, bool $reject = false): void
    {
        $this->container['gameRegistry'] = new class ($registered) {
            public function __construct(private readonly bool $registered) {}

            public function get(string $slug): ?array
            {
                return $this->registered && $slug === 'streetdeal' ? ['slug' => $slug] : null;
            }
        };
        $this->container['lanpartyScores'] = new class ($this->calls, $reject) {
            public function __construct(private array &$calls, private readonly bool $reject) {}

            public function record(string $game, int $userId, int $score, array $opts): void
            {
                $this->calls[] = [$game, $userId, $score, $opts];
                if ($this->reject) {
                    throw new ScoreRejected('bad_request', 'invalid score');
                }
            }
        };
    }

    private function dispatch(string $path): void
    {
        $route = $this->container['route']->findRoute($path);
        self::assertSame('StreetDeal', $route['plugin'] ?? null, "Route $path not found");
        $class = 'Kanboard\\Plugin\\StreetDeal\\Controller\\'.$route['controller'];
        (new $class($this->container))->{$route['action']}();
    }
}
