# laravel-openapi

Serve an API in Laravel that was defined in TypeScript with `@padosoft/openapi`.

The command line tool generates typed PHP from the definition. This package is the runtime those files use: validation against the same JSON Schema, standard errors (RFC 9457), safe repeats of a request, protection against stale edits, and permission checks.

**Status: in development.** Nothing is released yet and everything may change.

## Requirements

- PHP 8.3 or later
- Laravel 12 or 13

## The PHP client

`openapi` can also generate a typed client, for a Laravel application that calls an API. It uses the HTTP client of the framework, so `Http::fake()` works with it.

```php
use Padosoft\OpenApi\Client\Connection;

$library = new LibraryClient(new Connection('https://api.example/v1', token: fn (): ?string => $tokens->current()));

// Input and answer are typed. `$book->data` is a Book.
$book = $library->books->create(new CreateBookBody('Baudolino', '9780306406157', [new Author('Umberto Eco', null)]));

// A change names the version that was read.
$library->books->edit(new EditBookParams($book->data->id), new EditBookBody(subtitle: null), $book->etag());

// Lists are read page by page, when needed.
foreach ($library->books->list()->items() as $item) {
    // ...
}

// Long work: wait for it, and follow its progress.
$report = $library->books->import(new ImportBooksBody('https://files.example/books.csv'))
    ->wait(fn (OperationState $state) => logger($state->status));
```

The connection does what a caller should not have to repeat:

- Safe requests are tried again after a network failure, 408, 429, 502, 503 or 504, with growing waits and `Retry-After`. A request with `If-Match` is tried again only after 429.
- An endpoint that takes an `Idempotency-Key` gets one for each call, kept over its retries. To repeat one action safely across calls, give your own key in `CallOptions`.
- After a 401 the `refresh` callback gets a new token and the request is sent once more. `onStepUp` is called when the server asks for a stronger sign-in.
- Redirects are never followed, and an address the server gives must be on the origin of the API.
- `timeout` limits a whole call, retries included.

Failures are exceptions:

| Exception | When |
| --- | --- |
| A class of the endpoint, such as `BookAlreadyLent` | The server answered with an error the endpoint declares; `details` is typed. |
| `GenericApiError` | Any other problem answer. `errorCode`, `status` and `issues()` say what it was. |
| `ApprovalRequired` | A person must approve the action first. Nothing was done yet. |
| `OperationFailed`, `OperationCancelled` | The long work ended without a result. |
| `ConnectionError` | No usable answer: network, time limit or an unexpected body (`reason`). |

The first two are both `ApiError`.

## Documentation

- [Using the runtime](docs/runtime.md)
- [Idempotency](docs/idempotency.md)
- [Format of the generated code](docs/generated-code.md)
- [Events and webhooks](docs/events.md)

## Licence

MIT. See [LICENSE](LICENSE).
