<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Routing;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;

/**
 * Finds the class that handles an endpoint. A binding in the container wins. Otherwise the class is
 * named after the namespace of the handler interface, moved by `openapi.handlers`:
 * `App\Api\Books\EditBook\EditBookHandler` is handled by `App\Http\Api\Books\EditBook` when the
 * configuration maps `App\Api` to `App\Http\Api`.
 */
final class HandlerLocator
{
    public function __construct(private readonly Repository $config, private readonly Container $container) {}

    /** The class expected for an interface; null when its namespace is not configured. */
    public function classFor(string $interface): ?string
    {
        $namespace = substr($interface, 0, (int) strrpos($interface, '\\'));
        $map = $this->config->get('openapi.handlers');
        $class = null;
        $longest = 0;

        foreach (is_array($map) ? $map : [] as $generated => $handlers) {
            $prefix = trim((string) $generated, '\\').'\\';

            if (is_string($handlers) && strlen($prefix) > $longest && str_starts_with($namespace, $prefix)) {
                $longest = strlen($prefix);
                $class = trim($handlers, '\\').'\\'.substr($namespace, $longest);
            }
        }

        return $class;
    }

    /** Null when nothing is bound and there is no class of the expected name. */
    public function make(string $interface): mixed
    {
        if ($this->container->bound($interface)) {
            return $this->container->make($interface);
        }

        $class = $this->classFor($interface);

        return $class !== null && class_exists($class) ? $this->container->make($class) : null;
    }

    public function exists(string $interface): bool
    {
        $class = $this->classFor($interface);

        return $this->container->bound($interface) || ($class !== null && class_exists($class));
    }
}
