<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Problems;

/** The built-in errors. Handlers, resolvers and gateways may throw any of them. */
final class Problems
{
    public static function invalidJson(): BuiltInProblem
    {
        return new BuiltInProblem('invalid_json', 400, 'Body is not JSON', 'The request body could not be read as JSON.');
    }

    public static function badRequest(): BuiltInProblem
    {
        return new BuiltInProblem('bad_request', 400, 'Bad request');
    }

    public static function idempotencyKeyMissing(): BuiltInProblem
    {
        return new BuiltInProblem('idempotency_key_missing', 400, 'Idempotency key is missing', 'Send the Idempotency-Key header, for example "0199f3a2-8f1c-7cc1-b0a4-2f8f6d1f7a10" with the quotes.');
    }

    public static function unauthorized(string $challenge = 'Bearer'): BuiltInProblem
    {
        return new BuiltInProblem('unauthorized', 401, 'Sign-in is needed', headers: ['WWW-Authenticate' => $challenge]);
    }

    /** @param int $maxAge Seconds since sign-in that are still accepted (RFC 9470). */
    public static function stepUpRequired(int $maxAge, string $challenge = 'Bearer'): BuiltInProblem
    {
        return new BuiltInProblem('step_up_required', 401, 'A recent sign-in is needed', headers: [
            'WWW-Authenticate' => self::challengeWith($challenge, 'error="insufficient_user_authentication", error_description="A more recent sign-in is required", max_age="'.$maxAge.'"'),
        ]);
    }

    /**
     * With missing scopes the answer says so in `WWW-Authenticate` too (RFC 6750, section 3.1).
     *
     * @param  list<string>  $missingScopes
     * @param  list<string>  $requiredScopes  All that the request needs; the missing ones when left out.
     */
    public static function forbidden(?string $detail = null, array $missingScopes = [], string $challenge = 'Bearer', array $requiredScopes = []): BuiltInProblem
    {
        if ($missingScopes === []) {
            return new BuiltInProblem('forbidden', 403, 'Not allowed', $detail);
        }

        $scope = implode(' ', $requiredScopes === [] ? $missingScopes : $requiredScopes);

        return new BuiltInProblem('forbidden', 403, 'Not allowed', $detail, ['missing_scopes' => $missingScopes], headers: [
            'WWW-Authenticate' => self::challengeWith($challenge, 'error="insufficient_scope", scope="'.$scope.'"'),
        ]);
    }

    /** Adds parameters to a challenge, which may have some already. */
    private static function challengeWith(string $challenge, string $parameters): string
    {
        return $challenge.(str_contains($challenge, ' ') ? ', ' : ' ').$parameters;
    }

    public static function routeNotFound(): BuiltInProblem
    {
        return new BuiltInProblem('route_not_found', 404, 'No such path');
    }

    public static function notFound(): BuiltInProblem
    {
        return new BuiltInProblem('not_found', 404, 'Not found');
    }

    /** @param array<string, string> $headers Must hold `Allow`. */
    public static function methodNotAllowed(array $headers): BuiltInProblem
    {
        return new BuiltInProblem('method_not_allowed', 405, 'Method not allowed', headers: $headers);
    }

    public static function conflict(): BuiltInProblem
    {
        return new BuiltInProblem('conflict', 409, 'Conflict');
    }

    public static function idempotencyInProgress(int $retryAfter = 1): BuiltInProblem
    {
        return new BuiltInProblem('idempotency_in_progress', 409, 'The first request is still running', 'A request with this idempotency key has not finished.', headers: ['Retry-After' => (string) $retryAfter]);
    }

    public static function preconditionFailed(int|string|null $currentRevision = null): BuiltInProblem
    {
        return new BuiltInProblem('precondition_failed', 412, 'The record has changed', 'If-Match does not match the current version.', $currentRevision === null ? null : ['current_revision' => $currentRevision]);
    }

    public static function payloadTooLarge(): BuiltInProblem
    {
        return new BuiltInProblem('payload_too_large', 413, 'Body is too large');
    }

    /** @param array<string, string> $headers */
    public static function unsupportedMediaType(array $headers = []): BuiltInProblem
    {
        return new BuiltInProblem('unsupported_media_type', 415, 'Unsupported media type', headers: $headers);
    }

    /** @param list<Issue> $issues */
    public static function validation(array $issues): BuiltInProblem
    {
        return new BuiltInProblem('validation_failed', 422, 'The request is not valid', issues: $issues);
    }

    public static function idempotencyKeyReused(): BuiltInProblem
    {
        return new BuiltInProblem('idempotency_key_reused', 422, 'Idempotency key was used before', 'This key belongs to a different request.');
    }

    public static function preconditionRequired(): BuiltInProblem
    {
        return new BuiltInProblem('precondition_required', 428, 'If-Match is needed', 'Read the record and send its ETag in If-Match.');
    }

    /** @param array<string, string> $headers */
    public static function rateLimited(int $retryAfter, array $headers = []): BuiltInProblem
    {
        return new BuiltInProblem('rate_limited', 429, 'Too many requests', headers: ['Retry-After' => (string) $retryAfter] + $headers);
    }

    public static function internal(): BuiltInProblem
    {
        return new BuiltInProblem('internal_error', 500, 'Something went wrong', 'Quote the instance value when you ask for support.');
    }

    public static function unavailable(int $retryAfter = 60): BuiltInProblem
    {
        return new BuiltInProblem('unavailable', 503, 'The service is not available', headers: ['Retry-After' => (string) $retryAfter]);
    }

    public static function httpError(int $status): BuiltInProblem
    {
        return new BuiltInProblem('http_error', $status, 'The request was refused');
    }
}
