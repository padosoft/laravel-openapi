<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

use DateTimeImmutable;
use DateTimeZone;
use Padosoft\OpenApi\Definition\Deprecation;

/** `Deprecation` (RFC 9745) and `Sunset` (RFC 8594). */
final class DeprecationHeaders
{
    /** @return array<string, string> */
    public function for(Deprecation $deprecation): array
    {
        $utc = new DateTimeZone('UTC');
        $headers = ['Deprecation' => '@'.(new DateTimeImmutable($deprecation->since, $utc))->getTimestamp()];

        if ($deprecation->sunset !== null) {
            $headers['Sunset'] = (new DateTimeImmutable($deprecation->sunset, $utc))->setTimezone($utc)->format('D, d M Y H:i:s').' GMT';
        }

        if ($deprecation->link !== null) {
            $headers['Link'] = '<'.$deprecation->link.'>; rel="deprecation"';
        }

        return $headers;
    }
}
