<?php

namespace Budgetcontrol\Gateway\Http\Middleware;

use Illuminate\Support\Facades\Log;
use Budgetcontrol\Gateway\Traits\Cache;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Throwable;
use Illuminate\Database\Capsule\Manager as DB;

class CacheInvalidationMiddleware implements MiddlewareInterface
{
    use Cache;

    /**
     * Process an incoming server request.
     *
     * @param Request $request
     * @param RequestHandler $handler
     * @return Response
     */
    public function process(Request $request, RequestHandler $handler): Response
    {

        $method = $request->getMethod();

        // Processa prima la richiesta
        $response = $handler->handle($request);

        // Verifica se è un'operazione di scrittura e se è stata completata con successo
        if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH']) && $response->getStatusCode() < 400) {
            // Ottieni il percorso per determinare quali chiavi di cache invalidare
            $path = $request->getUri()->getPath();
            if (str_starts_with($path, '/api/sync/') && $path !== '/api/sync/sync') return $response;

            Log::info('Invalidazione cache per ' . $path . ' dopo richiesta ' . $method);

            $wsHeaders = $request->getHeader('X-WS');
            $wsUuid = !empty($wsHeaders) ? $wsHeaders[0] : '';

            // Invalida la cache in base al percorso
            try {
                $this->invalidateCacheForPath($path, $wsUuid);
                foreach ($this->relatedEntryWorkspaces($request, $response) as $relatedUuid) {
                    if ($relatedUuid !== $wsUuid) $this->invalidateCacheForPath($path, $relatedUuid);
                }
            } catch (Throwable $e) {
                Log::warning("Something went wrong on clear cache " . $e->getMessage());
            }
        }

        return $response;
    }

    /**
     * Invalida le chiavi di cache in base al percorso della richiesta
     * 
     * @param string $path
     */
    protected function invalidateCacheForPath(string $path, string $workspaceUuid): void
    {
        // Estrai la risorsa dal percorso
        $segments = explode('/', trim($path, '/'));

        if (count($segments) > 1 && $segments[0] === 'api') {
            $resource = $segments[1]; // es. 'budget', 'entry', ecc.

            // Mappa delle dipendenze tra risorse
            try {
                $cacheTags = cache_tags_mapping($workspaceUuid, $resource);
                $this->cacheTags($cacheTags)->clearCache();
            } catch (Throwable $e) {
                Log::warning("Something went wrong on clear cache " . $e->getMessage());
            }
        }
    }

    private function relatedEntryWorkspaces(Request $request, Response $response): array
    {
        $segments = explode('/', trim($request->getUri()->getPath(), '/'));
        if (($segments[0] ?? '') !== 'api' || ($segments[1] ?? '') !== 'entry') return [];
        $body = $request->getParsedBody() ?: [];
        $sourceUuid = $body['token']['current_ws'] ?? $request->getHeaderLine('X-WS');
        $sourceId = DB::table('workspaces')->where('uuid', $sourceUuid)->value('id');
        if (!$sourceId) return [];
        $data = json_decode((string) $response->getBody(), true) ?: [];
        $ids = array_values(array_filter([end($segments), $data['uuid'] ?? null,
            $data['transfer_this']['uuid'] ?? null, $data['to_this']['uuid'] ?? null], 'is_string'));
        // Include soft-deleted rows so deletes and conversions can still locate both workspaces.
        $sources = DB::table('entries')->where('workspace_id', $sourceId)->whereIn('uuid', $ids)
            ->get(['uuid', 'transfer_relation']);
        if ($sources->isEmpty()) return [];
        return DB::table('entries as e')->join('workspaces as w', 'w.id', '=', 'e.workspace_id')
            ->where(function ($query) use ($sources): void {
                $query->whereIn('e.uuid', $sources->pluck('transfer_relation')->filter()->all())
                    ->orWhereIn('e.transfer_relation', $sources->pluck('uuid')->all());
            })->distinct()->pluck('w.uuid')->all();
    }
}
