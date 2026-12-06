<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request an id, adds it to every log line written during the request,
 * and returns it in the X-Request-Id response header so support can find the logs
 * for a single customer request.
 */
class AssignRequestId
{
    public const HEADER = 'X-Request-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $this->incomingId($request) ?? (string) Str::uuid();

        Log::withContext(['request_id' => $requestId]);

        $response = $next($request);
        $response->headers->set(self::HEADER, $requestId);

        return $response;
    }

    /**
     * Reuse the caller's id (e.g. from a gateway or the frontend) so one id follows the
     * request across services. It must be short and plain, so it cannot be used to inject
     * fake lines or huge values into our logs.
     */
    private function incomingId(Request $request): ?string
    {
        $id = $request->header(self::HEADER);

        return is_string($id) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) ? $id : null;
    }
}
