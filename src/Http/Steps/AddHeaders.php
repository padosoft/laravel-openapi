<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http\Steps;

use Closure;
use Padosoft\OpenApi\Http\Answer;
use Padosoft\OpenApi\Http\Exchange;
use Padosoft\OpenApi\Http\Step;
use stdClass;

/** Acts on the way back: `ETag` from the revision and `Link` to the next page. */
final class AddHeaders implements Step
{
    public function handle(Exchange $exchange, Closure $next): Answer
    {
        $answer = $next($exchange)->withEntityTag();
        $pagination = $exchange->endpoint->pagination;

        if ($pagination === null || ! $answer->body instanceof stdClass) {
            return $answer;
        }

        $cursor = $answer->body->{$pagination->nextField} ?? null;

        if (! is_string($cursor)) {
            return $answer;
        }

        $query = $exchange->request->server->get('QUERY_STRING');
        $pairs = array_filter(
            explode('&', is_string($query) ? $query : ''),
            fn (string $pair): bool => $pair !== '' && urldecode(explode('=', $pair, 2)[0]) !== $pagination->cursorParameter,
        );
        $pairs[] = rawurlencode($pagination->cursorParameter).'='.rawurlencode($cursor);
        $path = $exchange->request->getBaseUrl().$exchange->request->getPathInfo();

        // A relative reference, so that the Host header of the request is never echoed.
        return $answer->withHeader('Link', '<'.$path.'?'.str_replace(['<', '>'], ['%3C', '%3E'], implode('&', $pairs)).'>; rel="next"');
    }
}
