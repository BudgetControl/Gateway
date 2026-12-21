<?php declare(strict_types=1);

use Budgetcontrol\Gateway\Http\Middleware\CacheInvalidationMiddleware;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

require_once __DIR__ . '/../vendor/autoload.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RelatedWalletCacheInvalidationTest extends TestCase
{
    protected function setUp(): void
    {
        $db = new DB();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->setAsGlobal();
        DB::statement('CREATE TABLE workspaces (id INTEGER, uuid TEXT)');
        DB::statement('CREATE TABLE entries (uuid TEXT, workspace_id INTEGER, transfer_relation TEXT, deleted_at TEXT)');
        DB::statement("INSERT INTO workspaces VALUES (1,'source'),(2,'destination'),(3,'unrelated')");
        DB::statement("INSERT INTO entries VALUES ('a',1,'b',NULL),('b',2,'a',NULL),('c',3,NULL,NULL)");
        $container = new Container();
        $container->instance('log', new NullLogger());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    public function testTransferCreationInvalidatesBothWorkspaces(): void
    {
        $response = new Response();
        $response->getBody()->write(json_encode(['transfer_this' => ['uuid' => 'a'], 'to_this' => ['uuid' => 'b']]));
        self::assertSame(['source', 'destination'], $this->invalidated('POST', '/api/entry/transfer', $response));
    }

    public function testDeletedOrConvertedCounterpartsStillInvalidateTheirWorkspace(): void
    {
        DB::table('entries')->update(['deleted_at' => '2026-12-21']);
        DB::table('entries')->where('uuid', 'a')->update(['transfer_relation' => null]);
        self::assertSame(['source', 'destination'], $this->invalidated('DELETE', '/api/entry/a', (new Response())->withStatus(204)));
    }

    public function testFailedWritesAndUnrelatedEntriesDoNotInvalidateAnotherWorkspace(): void
    {
        self::assertSame([], $this->invalidated('DELETE', '/api/entry/a', (new Response())->withStatus(404)));
        self::assertSame(['source'], $this->invalidated('DELETE', '/api/entry/c', new Response()));
    }

    private function invalidated(string $method, string $path, ResponseInterface $response): array
    {
        $middleware = new class extends CacheInvalidationMiddleware {
            public array $workspaces = [];
            protected function invalidateCacheForPath(string $path, string $workspaceUuid): void { $this->workspaces[] = $workspaceUuid; }
        };
        $handler = new class($response) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response) {}
            public function handle(ServerRequestInterface $request): ResponseInterface { return $this->response; }
        };
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)->withHeader('X-WS', 'source')
            ->withParsedBody(['token' => ['current_ws' => 'source']]);
        $middleware->process($request, $handler);
        return $middleware->workspaces;
    }
}
