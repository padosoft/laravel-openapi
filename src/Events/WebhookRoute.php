<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Symfony\Component\HttpFoundation\Response;

/** Declares a webhook endpoint. Keep it outside the "web" group, which asks for a CSRF token. */
final class WebhookRoute
{
    public static function post(string $uri, string $profile = 'default'): Route
    {
        // The middleware answers; the action is never reached.
        return Router::post($uri, static fn (): Response => new \Illuminate\Http\Response('', 204))
            ->middleware("openapi.webhook:$profile");
    }
}
