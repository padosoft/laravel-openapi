<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Problems;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Padosoft\OpenApi\Definition\Api;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Answers exceptions that happen outside the API's own request handling: an unknown path, a wrong
 * method, or a failure in the application's middleware. Routes that are not part of an API are
 * left to Laravel.
 */
final class ApiExceptionRenderer
{
    public function __construct(
        private readonly Router $router,
        private readonly ExceptionMapper $mapper,
        private readonly ProblemRenderer $renderer,
        private readonly Repository $config,
    ) {}

    /** Null lets Laravel answer as usual. */
    public function render(Throwable $exception, Request $request): ?Response
    {
        if ($exception instanceof HttpResponseException) {
            return null;
        }

        $api = $this->apiFor($request);

        if ($api === null) {
            return null;
        }

        // Without a matched route, "not found" means that the path does not exist.
        $problem = $exception instanceof NotFoundHttpException && ! $request->route() instanceof Route
            ? Problems::routeNotFound()
            : $this->mapper->map($exception);

        $requestId = (string) Str::uuid7();
        $answer = $this->renderer->render($problem, $api, $requestId);

        return new Response($answer->content() ?? '', $answer->status, $answer->headers + ['X-Request-Id' => $requestId]);
    }

    private function apiFor(Request $request): ?Api
    {
        $route = $request->route();

        if ($route instanceof Route) {
            return ApiRoutes::apiOf($route);
        }

        $byPrefix = null;

        foreach ($this->router->getRoutes()->getRoutes() as $candidate) {
            $api = ApiRoutes::apiOf($candidate);

            if ($api === null) {
                continue;
            }

            if ($candidate->matches($request, false)) {
                return $api;
            }

            // A prefix made only of parameters would claim every path of the application.
            $prefix = (string) preg_replace('/\{[^}]*\}/', '*', trim((string) $candidate->getPrefix(), '/'));

            if ($byPrefix === null && trim($prefix, '*/') !== '' && $request->is($prefix, $prefix.'/*')) {
                $byPrefix = $api;
            }
        }

        if ($byPrefix !== null) {
            return $byPrefix;
        }

        $paths = $this->config->get('openapi.problem_paths');

        if (is_array($paths)) {
            foreach ($paths as $pattern => $class) {
                if (is_string($pattern) && is_string($class) && $request->is($pattern)) {
                    return ApiRoutes::api($class);
                }
            }
        }

        return null;
    }
}
