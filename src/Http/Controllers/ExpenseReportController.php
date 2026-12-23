<?php declare(strict_types=1);

namespace Budgetcontrol\Gateway\Http\Controllers;

use Budgetcontrol\Library\Model\User;
use Budgetcontrol\Library\Model\Workspace;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ExpenseReportController extends Controller
{
    public function download(Request $request, Response $response): Response
    {
        $uuid = $this->getWorkspaceUuid($request);
        $requestedWorkspace = $request->getHeaderLine('X-WS');
        if ($requestedWorkspace !== '' && $requestedWorkspace !== $uuid) {
            return response(['message' => 'The active workspace has changed'], 403);
        }

        $userId = User::where('uuid', $this->getUserUuid($request))->value('id');
        $workspace = Workspace::where('uuid', $uuid)->first(['id', 'user_id']);
        if ($userId === null || $workspace === null || (
            (int) $workspace->user_id !== (int) $userId
            && !DB::table('workspaces_users_m_m')->where('workspace_id', $workspace->id)->where('user_id', $userId)->exists()
        )) {
            return response(['message' => 'Forbidden'], 403);
        }

        $query = array_intersect_key($request->getQueryParams(), array_flip(['period', 'timezone', 'locale']));
        try {
            $stats = $this->httpClient()->get($this->routes['stats'] . '/' . rawurlencode($uuid) . '/reports/expenses', $query);
        } catch (RequestException $exception) {
            if ($exception->getResponse()?->getStatusCode() === 400) {
                return response(['message' => 'Invalid report parameters'], 400);
            }
            return response(['message' => 'Could not generate the expense report'], 502);
        } catch (GuzzleException $exception) {
            return response(['message' => 'Could not generate the expense report'], 502);
        }

        if ($stats->getStatusCode() !== 200 || $stats->getHeaderLine('Content-Type') !== 'application/pdf') {
            return response(['message' => 'Could not generate the expense report'], 502);
        }
        return $response->withBody($stats->getBody())
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', $stats->getHeaderLine('Content-Disposition'))
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
