<?php

use Budgetcontrol\Gateway\Http\Controllers\AuthController;
use Budgetcontrol\Gateway\Service\ClientService;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

// Run without the production bootstrap, AWS credentials, or a database.
require_once __DIR__ . '/../vendor/autoload.php';

final class AuthSessionProxyTest extends TestCase
{
    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
    }

    public function test_check_returns_a_scalar_token_in_header_and_pwa_payload(): void
    {
        $controller = $this->controllerFor('/check', (new Response())->withHeader('Authorization', 'renewed-token'));
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/auth/check')
            ->withHeader('Authorization', 'Bearer expired-token');

        $response = $controller->check($request, new Response());
        $payload = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Bearer renewed-token', $response->getHeaderLine('Authorization'));
        $this->assertSame('renewed-token', $payload['token']);
        $this->assertSame('renewed-token', $payload['authToken']);
    }

    public function test_user_info_forwards_the_renewed_access_token(): void
    {
        $previousKey = $_ENV['APP_KEY'] ?? null;
        $_ENV['APP_KEY'] = base64_encode(str_repeat('a', 32));
        try {
            $upstream = (new Response())->withHeader('Authorization', 'renewed-token');
            $upstream->getBody()->write(json_encode(['username' => 'google_123', 'workspaces' => []]));
            $upstream->getBody()->rewind();
            $controller = $this->controllerFor('/user-info', $upstream);
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/auth/user-info')
                ->withHeader('Authorization', 'Bearer expired-token')->withHeader('X-WS', 'workspace');

            $response = $controller->getUserInfo($request, new Response());
            $payload = json_decode((string) $response->getBody(), true);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('Bearer renewed-token', $response->getHeaderLine('Authorization'));
            $this->assertSame('google_123', $payload['userInfo']['username']);
            $this->assertSame($payload['token'], $response->getHeaderLine('X-BC-Token'));
        } finally {
            if ($previousKey === null) {
                unset($_ENV['APP_KEY']);
            } else {
                $_ENV['APP_KEY'] = $previousKey;
            }
        }
    }

    public function test_check_rejects_an_upstream_response_without_an_access_token(): void
    {
        $controller = $this->controllerFor('/check', new Response());
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/auth/check')
            ->withHeader('Authorization', 'Bearer expired-token');

        $response = $controller->check($request, new Response());

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('', $response->getHeaderLine('Authorization'));
    }

    public function test_rejected_refresh_still_requires_login(): void
    {
        \Illuminate\Support\Facades\Log::swap(new \Psr\Log\NullLogger());
        $controller = $this->controllerFor('/check', (new Response())->withStatus(401));
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/auth/check')
            ->withHeader('Authorization', 'Bearer expired-token');

        $response = $controller->check($request, new Response());

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('', $response->getHeaderLine('Authorization'));
    }

    public function test_missing_authorization_still_requires_login(): void
    {
        $controller = new class extends AuthController {
            public function __construct() {}

            protected function httpClient(): ClientService
            {
                throw new \LogicException('Missing credentials must be rejected before calling Auth');
            }
        };

        foreach (['check', 'getUserInfo'] as $method) {
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/auth');
            $response = $controller->$method($request, new Response());

            $this->assertSame(401, $response->getStatusCode());
            $this->assertSame('', $response->getHeaderLine('Authorization'));
        }
    }

    private function controllerFor(string $path, Response $upstream): AuthController
    {
        $client = $this->createMock(ClientService::class);
        $client->expects($this->once())->method('withToken')->with('expired-token')->willReturnSelf();
        $client->method('withHeader')->with('X-WS', 'workspace')->willReturnSelf();
        $client->expects($this->once())->method('get')->with('http://auth' . $path)->willReturn($upstream);

        return new class($client) extends AuthController {
            public function __construct(private ClientService $client)
            {
                $this->routes = ['auth' => 'http://auth'];
            }

            protected function httpClient(): ClientService
            {
                return $this->client;
            }
        };
    }
}
