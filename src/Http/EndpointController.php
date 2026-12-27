<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Http;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;
use Padosoft\OpenApi\Problems\ExceptionMapper;
use Padosoft\OpenApi\Problems\ProblemRenderer;
use Padosoft\OpenApi\Routing\ApiRoutes;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** The action of every API route. It runs the steps and writes the answer. */
final class EndpointController
{
    /**
     * In the order of a request. `AddHeaders` and `ValidateAnswer` act on the way back, so the
     * answer is validated first and gets its headers afterwards.
     *
     * @var list<class-string>
     */
    public const STEPS = [
        Steps\SignIn::class,
        Steps\ResolveTenant::class,
        Steps\CheckActorKind::class,
        Steps\CheckScopes::class,
        Steps\ValidateInput::class,
        Steps\Idempotency::class,
        Steps\CheckServerRules::class,
        Steps\AddHeaders::class,
        Steps\ValidateAnswer::class,
        Steps\LoadSubject::class,
        Steps\ApplyPolicy::class,
        Steps\CallHandler::class,
    ];

    public function __construct(private readonly Container $container) {}

    public function __invoke(Request $request): Response
    {
        $route = $request->route();
        $endpoint = is_object($route) ? ApiRoutes::endpointOf($route) : null;

        if ($endpoint === null) {
            throw new LogicException('This route was not registered with ApiRoutes::add().');
        }

        $exchange = new Exchange($request, $endpoint, ApiRoutes::api($endpoint->api), (string) Str::uuid7());

        try {
            $answer = $this->run($exchange, 0);
        } catch (HttpResponseException $exception) {
            return $exception->getResponse();
        } catch (Throwable $exception) {
            $problem = $this->container->make(ExceptionMapper::class)->map($exception);

            if ($problem->status >= 500) {
                $this->container->make(ExceptionHandler::class)->report($exception);
            }

            $answer = $this->container->make(ProblemRenderer::class)->render($problem, $exchange->api, $exchange->requestId);
        }

        $headers = $answer->headers;

        if ($endpoint->deprecation !== null) {
            foreach ($this->container->make(DeprecationHeaders::class)->for($endpoint->deprecation) as $name => $value) {
                $headers[$name] = isset($headers[$name]) ? $headers[$name].', '.$value : $value;
            }
        }

        $content = $answer->content();

        if ($content !== null) {
            $headers += ['Content-Type' => 'application/json'];
        }

        $response = new \Illuminate\Http\Response($content ?? '', $answer->status, $headers + ['X-Request-Id' => $exchange->requestId]);

        if ($content === null) {
            $response->headers->remove('Content-Type');
        }

        return $response;
    }

    /** Whatever the application bound to the name of a step. */
    private function step(string $class): Step
    {
        $step = $this->container->make($class);

        if (! $step instanceof Step) {
            throw new LogicException("What is bound for $class does not implement Step.");
        }

        return $step;
    }

    private function run(Exchange $exchange, int $index): Answer
    {
        $class = self::STEPS[$index] ?? throw new LogicException('No step answered the request.');
        $step = $this->step($class);

        /** @var Closure(Exchange): Answer $next */
        $next = fn (Exchange $exchange): Answer => $this->run($exchange, $index + 1);

        return $step->handle($exchange, $next);
    }
}
