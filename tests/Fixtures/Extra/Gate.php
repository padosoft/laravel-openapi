<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Tests\Fixtures\Extra;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A middleware of the application that lets nobody through, so that whatever passes went around it. */
final class Gate
{
    public const STATUS = 451;

    public function handle(Request $request, Closure $next): Response
    {
        return new \Illuminate\Http\Response('', self::STATUS);
    }
}
