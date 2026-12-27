# laravel-openapi

Serve an API in Laravel that was defined in TypeScript with `@padosoft/openapi`.

The command line tool generates typed PHP from the definition. This package is the runtime those files use: validation against the same JSON Schema, standard errors (RFC 9457), safe repeats of a request, protection against stale edits, and permission checks.

**Status: in development.** Nothing is released yet and everything may change.

## Requirements

- PHP 8.3 or later
- Laravel 12 or 13

## Licence

MIT. See [LICENSE](LICENSE).
