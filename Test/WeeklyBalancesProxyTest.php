<?php declare(strict_types=1);

use Budgetcontrol\Gateway\Http\Controllers\StatsController;
use Budgetcontrol\Gateway\Service\ClientService;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

// Allows this isolated test to run without the production bootstrap or external services.
$loader = require getenv('GATEWAY_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
$loader->addPsr4('Budgetcontrol\\Gateway\\', __DIR__ . '/../src/');
if (!function_exists('response')) require_once __DIR__ . '/../config/helpers.php';

final class WeeklyBalancesProxyTest extends TestCase
{
    public function testTheRouteAuthenticatesEveryRefreshAndDoesNotUseTheIndefiniteCache(): void
    {
        $container = new \Illuminate\Container\Container();
        $auth = $this->createMock(\Budgetcontrol\Gateway\Http\Middleware\AuthMiddleware::class);
        $auth->expects(self::exactly(2))->method('process')
            ->willReturnCallback(static fn ($request, $handler) => $handler->handle($request));
        $controller = $this->createMock(StatsController::class);
        $controller->expects(self::exactly(2))->method('weeklyBalances')->willReturn(response(['weeks' => []]));
        $container->instance(\Budgetcontrol\Gateway\Http\Middleware\AuthMiddleware::class, $auth);
        $container->instance(StatsController::class, $controller);
        $app = new \Slim\App(new \Slim\Psr7\Factory\ResponseFactory(), $container);
        require __DIR__ . '/../routes/microservice/stats.php';
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/stats/weekly-balances')
            ->withHeader('X-WS', 'current-workspace')->withParsedBody(['weeks' => ['2026-11-30']]);

        self::assertSame(200, $app->handle($request)->getStatusCode());
        self::assertSame(200, $app->handle($request)->getStatusCode());
    }

    public function testForwardsOnlySupportedParametersUsingTheAuthenticatedWorkspace(): void
    {
        $client = $this->createMock(ClientService::class);
        $data = ['weeks' => [['week_start' => '2026-11-30', 'balances' => [['total' => 100]]]]];
        $upstream = new Response();
        $upstream->getBody()->write(json_encode($data));
        $upstream->getBody()->rewind();
        $client->expects(self::once())->method('post')->with('http://stats/authenticated-workspace/weekly-balances', [
            'weeks' => ['2026-11-30'], 'timezone' => 'Europe/Rome', 'wallet' => '2',
        ])->willReturn($upstream);

        $controller = new class($client) extends StatsController {
            public function __construct(private ClientService $client)
            {
                $this->routes = ['stats' => 'http://stats'];
            }
            protected function httpClient(): ClientService { return $this->client; }
        };
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/stats/weekly-balances')
            ->withParsedBody([
                'token' => ['current_ws' => 'authenticated-workspace'],
                'workspace_id' => 'untrusted-workspace', 'weeks' => ['2026-11-30'],
                'timezone' => 'Europe/Rome', 'wallet' => '2',
            ]);
        $response = $controller->weeklyBalances($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame($data, json_decode((string) $response->getBody(), true));
    }
}
