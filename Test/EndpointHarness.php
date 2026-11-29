<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Test;

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\StreetDeal\Model\RateLimiter;
use Kanboard\Plugin\StreetDeal\Model\RunModel;
use KanboardTests\units\Base;
use PDO;

abstract class EndpointHarness extends Base
{
    protected const PLAYER_NAME = '<img src=x onerror=1>';

    use \Kanboard\Plugin\StreetDeal\Test\ReleasesConnection;

    protected PDO $pdo;
    protected int $player;
    protected int $other;
    protected RunModel $runs;
    protected string $csrf;
    protected int $now = 1_000_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['request'] = new Request($this->container);
        $this->container['route']->enable();
        (new Loader($this->container))->initializePlugin('StreetDeal');
        $this->container['streetDealRateLimiter'] = fn ($container) => new RateLimiter($container, fn (): int => $this->now);
        $this->pdo = $this->container['db']->getConnection();
        $users = new UserModel($this->container);
        $this->player = $users->create(['username' => 'player', 'name' => self::PLAYER_NAME]);
        $this->other = $users->create(['username' => 'other']);
        $this->container['userSession']->initialize($users->getById($this->player));
        $this->csrf = $this->container['token']->getReusableCSRFToken();
        $this->runs = new RunModel($this->container);
    }

    protected function callEndpoint(
        string $path,
        string $method = 'GET',
        array $form = [],
        array $query = [],
        ?string $body = null,
    ): array {
        $body ??= http_build_query($form);
        $server = [
            'REQUEST_METHOD' => $method,
            'CONTENT_LENGTH' => (string) strlen($body),
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ];
        $request = $this->getMockBuilder(Request::class)
            ->setConstructorArgs([$this->container, $server, $query, $form])
            ->onlyMethods(['getBody'])
            ->getMock();
        $request->method('getBody')->willReturn($body);
        $this->container['request'] = $request;
        $response = new class ($this->container) extends Response {
            public int $status = 200;
            public string $body = '';

            public function withStatusCode($statusCode)
            {
                $this->status = $statusCode;
                return parent::withStatusCode($statusCode);
            }

            public function withBody($body)
            {
                $this->body = $body;
                return parent::withBody($body);
            }

            public function send()
            {
            }
        };
        $this->container['response'] = $response;

        $route = $this->container['route']->findRoute($path);
        $this->assertSame('StreetDeal', $route['plugin'], "Route $path not found");
        $class = 'Kanboard\\Plugin\\StreetDeal\\Controller\\'.$route['controller'];
        (new $class($this->container))->{$route['action']}();

        // C1. Kills serializing a run row or its RNG internals on any response path.
        $this->assertStringNotContainsString('"rng_secret"', $response->body);
        $this->assertStringNotContainsString('"rng_counter"', $response->body);
        foreach ($this->pdo->query('SELECT rng_secret FROM streetdeal_runs')->fetchAll(PDO::FETCH_COLUMN) as $secret) {
            $this->assertStringNotContainsString($secret, $response->body);
        }

        return [$response->status, json_decode($response->body, true, flags: JSON_THROW_ON_ERROR)];
    }

    protected function assertError(int $status, string $code, array $response): void
    {
        $this->assertSame($status, $response[0]);
        $this->assertSame($code, $response[1]['error']['code']);
    }

    protected function runRows(): array
    {
        return $this->pdo->query('SELECT * FROM streetdeal_runs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }
}
