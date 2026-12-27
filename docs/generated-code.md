# Generated code

This is what the `laravel-server` generator writes and what the runtime reads. The sample in
`tests/Fixtures/Generated` is the generator's own output, so the tests of this package run the real thing.

## How the sample is made

It is a copy of the expected output of the generator, kept by the tests of `@padosoft/openapi-cli`:
`packages/openapi-cli/tests/expected-laravel` in `ts-support`, where every file has `.txt` added to its
name. Copy it again, from the folder of this package, with `ts-support` next to it:

```bash
from=../ts-support/packages/openapi-cli/tests/expected-laravel
rm -rf tests/Fixtures/Generated
(cd "$from" && find . -name '*.txt' ! -path './app/*') | while read -r file; do
  to="tests/Fixtures/Generated/${file%.txt}"
  mkdir -p "$(dirname "$to")" && cp "$from/$file" "$to"
done
```

`app/` holds the scaffolds for the application and is left out; the tests have handlers of their own in
`tests/Fixtures/Library`. Never edit the sample by hand: change the generator.

Generated files hold names, types and facts about the API. They hold no logic.

## Layout

```text
generated/
├── LibraryApi.php                    the API
├── Books/                            one folder for each group
│   ├── EditBook/                     one folder for each endpoint
│   │   ├── EditBookEndpoint.php      metadata the runtime reads
│   │   ├── EditBookHandler.php       interface the application implements
│   │   ├── EditBookInput.php         params, query, headers and body
│   │   ├── EditBookParams.php
│   │   ├── EditBookBody.php          (…Query.php, …Headers.php when declared)
│   │   └── EditBookReply.php         one named constructor for each status
│   └── Errors/BookAlreadyLent.php    a custom error, with BookAlreadyLentDetails.php
├── Schemas/                          data classes shared by endpoints
├── Events/                           events and webhooks, see "Events and webhooks"
├── routes/books.php                  one route file for each group
├── json-schemas/                     JSON Schema files, used for validation
└── manifest.json
```

A public endpoint has the same files; see "Public endpoints".

## Names and case

Linux tells `Schemas` from `schemas` and Windows does not, so:

- A PHP file's path below the output folder is its namespace and class name, **with the same case**.
- No two paths of the output differ only by case. This includes route files (`routes/books.php`) and
  schema files (`Book.json`, `book.json`).
- The generator refuses, in any case, a group called `schemas`, `routes` or `events` (the folders
  `Schemas`, `routes` and `Events` are taken) and an endpoint called `errors` (each group has its
  `Errors` folder).

Every PHP file has one class (PSR-4), `declare(strict_types=1)` and the line
`// Generated from the API definition. Do not edit.` Classes are `final`, and `readonly` where PHP
allows it (not exceptions).

## The API class

Implements `Definition\ApiDefinition`; `define()` returns `Definition\Api`:

| Field | Meaning |
|---|---|
| `title`, `version` | From `defineApi` |
| `modelVersion` | The runtime supports `1`. `openapi:check` says which side to update |
| `errorTypeBase` | Problem `type` is this text followed by the code |
| `schemaBase` | Base URI of every schema `$id`, ending in `/`. Different for each API |
| `schemaDirectory` | `__DIR__.'/json-schemas'` |
| `endpoints` | Every `…Endpoint` class |
| `codeCase`, `fieldCase` | `CaseStyle::Snake` (default) or `Camel`, for names the runtime writes: built-in codes, issue codes, `current_revision`. Operations have the same names in every API |

## Endpoint metadata

Implements `Definition\EndpointDefinition`; `define()` returns `Definition\Endpoint`:

| Field | Value |
|---|---|
| `api` | The API class |
| `id` | `books.edit`. The route is named `openapi.books.edit` |
| `method`, `path` | `PATCH`, `/books/{book_id}`, below the mount point |
| `handler`, `input` | The handler interface and the input class |
| `access` | `Access::Public` for `access: "public"`; left out otherwise (`Access::SignedIn`) |
| `agent` | `Agent::closed($reason)`, `Agent::read(untrustedContent)`, `Agent::write($describe)` or `Agent::propose()` |
| `scopes` | All are needed |
| `actors` | `ActorKind` list; left out when every kind may call |
| `paramsSchema`, `querySchema`, `headersSchema`, `bodySchema` | File names, left out when the part is not declared |
| `bodyRequired`, `contentTypes` | `contentTypes` defaults to `application/json`. `PATCH` has `application/merge-patch+json` and `application/json`: the body is a merge patch in both cases |
| `responses` | Status to schema file, `null` for no body |
| `proposalSchema` | Body of the 202 that agents get, on write endpoints exposed to them |
| `idempotency` | `IdempotencyMode::None`, `Optional` or `Required` |
| `ifMatch` | `concurrency: "if_match"` |
| `subject` | `new SubjectRef('book', 'book_id')`: the kind of record and the path parameter with its id. Needed with `ifMatch` |
| `pagination` | `CursorPagination` with the wire names and limits |
| `deprecation` | `Deprecation(since, sunset, replacement, reason, link)`; dates as `2026-06-01` or RFC 3339. `link` sends `Link: …; rel="deprecation"`; the generator does not write it |
| `serverRules` | Rule name to handler method |
| `errors` | Exception classes the endpoint declares |
| `maxBodyBytes` | Left out to use `openapi.max_body_bytes` |

The effect the policy sees comes from `agent`; for a closed endpoint it is `read` for `GET` and
`write` for anything else.

## Route files

```php
ApiRoutes::add(Books\ListBooks\ListBooksEndpoint::class);
ApiRoutes::add(Books\GetBook\GetBookEndpoint::class);
```

Fixed paths come before paths with parameters (`/books/imports` before `/books/{book_id}`). The
application requires the files inside its own group, which sets the prefix and middleware. The class
name is kept in the route action, so `route:cache` works.

## Data classes

Data classes implement `Data\Data`. Their promoted constructor parameters are the fields; the runtime
builds them from the request and writes them into answers by reading the types, so there is no
mapping code.

| Wire | PHP |
|---|---|
| Name differs from the property | `#[Wire('published_on')]` |
| `string`, `integer`, `number`, `boolean` | `string`, `int`, `float`, `bool` |
| Nullable | `?string`: the field is always there |
| Optional | `string\|Missing $x = Missing::Value` |
| Optional and nullable (`PATCH`) | `string\|Missing\|null $x = Missing::Value` |
| Nested object | Its data class |
| Array | `array` with `#[ListOf(Author::class)]` or `#[ListOf('string')]`, and `@param list<…>` |
| Object with free keys | `array` with `#[MapOf('string')]`, written as `{}` when empty |
| Open enum | A class extending `Data\OpenEnum`, with constants and `known()` |
| Free object, union | `stdClass` or `mixed`: the decoded JSON as it is |

Required parameters come first (PHP rule), so constructor order can differ from the schema order.
Every `array` needs `ListOf` or `MapOf`. Arrays of arrays hold decoded JSON inside.
Dates stay text, as on the wire.

`…Input` declares only the parts the endpoint has, named `params`, `query`, `headers`, `body`.

## Handler and reply

```php
interface EditBookHandler
{
    public function handle(EditBookInput $input, RequestContext $context): EditBookReply;
}
```

The method is called `handle`. The interface is called `<Endpoint>Handler` and lies in the endpoint's
namespace, because that namespace names the class the runtime looks for: with `openapi.handlers`
mapping `App\Api` to `App\Http\Api`, `App\Api\Books\EditBook\EditBookHandler` is handled by
`App\Http\Api\Books\EditBook`.

For each server rule the interface gets one more method, named as in `serverRules`:

```php
/** @return list<Issue> */
public function isbnChecksum(CreateBookInput $input, RequestContext $context): array;
```

On a public endpoint both methods take `Http\PublicRequestContext` instead.

A server rule runs after the schemas pass and **after** the idempotency key is looked up, so it may
depend on data, such as "this name is still free": a repeat of a request that worked gets its first
answer and the rule is not asked again. What a rule refuses is not remembered. Rules run before the
policy, so they also judge a request that will wait for approval.

A reply implements `Http\Reply`. It has a private constructor and one named constructor per status:

| Status | Body |
|---|---|
| `ok`, `created` | `Answer::json($status, $data)`; `->withRevision($book->revision)` when the response declares `ETag`; `created` also takes `string $location` |
| `accepted` | `Answer::operation(Operation $operation)` |
| `noContent` | `Answer::noContent()` |

When the data class has no `revision`, the constructor takes it as a second argument.

`…Input` of an endpoint without params, query, headers or body is an empty class
(`final readonly class GetStatusInput implements Data {}`).

## Public endpoints

`access: Access::Public`, with these differences:

- The handler (and server rules) take `PublicRequestContext`: `actor` is `?Actor`, and there is no
  tenant, subject, `If-Match` or idempotency key.
- `scopes`, `actors`, `idempotency`, `subject` and `ifMatch` are left out, and `agent` is closed or
  `read`. There is no `proposalSchema`.
- An endpoint that declares any of these is answered with 500, and `openapi:check` fails.

The sample is `Books/GetStatus`.

## Custom errors

```php
final class BookAlreadyLent extends ApiProblem
{
    public const CODE = 'book_already_lent';
    public const STATUS = 409;

    public function __construct(BookAlreadyLentDetails $details, ?string $detail = null)
    {
        parent::__construct(self::CODE, self::STATUS, 'Book is already lent', $detail, $details, resolution: '…');
    }
}
```

`details` is a data class. The code is already in the API's case style.

## Events and webhooks

For each event of the API, those of its webhooks included, `Events/` holds:

| File | Holds |
|---|---|
| `BookLent.php` | `TYPE` (the wire type), `SOURCE`, `DATA_SCHEMA`, `toEvent()` to send and `from()` to read |
| `BookLentData.php` | The data class of `data` |
| `BookLentHandler.php` | An abstract `Receiver\EventHandler` whose `on()` gets the typed class |
| `SchemaMap.php` | `all()`: wire type to schema file, for the `schemas` setting of the events |

The class is named after the last two segments of the type (`example.library.book.lent` is `BookLent`),
with `V2`, `V3`, … for later versions; `classNames` takes another name by wire type. `toEvent()` takes the
`EventFactory`, one string for each `{name}` of the source, `subject` and `causedBy`. A source part
called `factory`, `subject`, `causedBy`, `data` or `this` gets a number (`$data2`). When `data` is not an
object with named fields, it is a `stdClass` and there is no `…Data` class.

`DATA_SCHEMA` is written, and sent as `dataschema`, only when the generator is given `schemaBase`.

The schema of each event is `json-schemas/events/<name>.v<version>.json`. It refers to nothing outside
itself: shared and recursive schemas are under its `$defs`, and only the root has an `$id`. It is the
schema of what is on the wire. Unlike request schemas, the runtime does not find these by itself: see
[Events](events.md#generated-classes).

## Schema files

- JSON Schema 2020-12. `$id` is `schemaBase` followed by the file name.
- Shared schemas are named after their class (`Book.json`), others `<endpoint id>.<part>.json`.
- `$ref` uses the file name: `"Book.json"`, `"Book.json#/$defs/x"` or `"#/$defs/x"`.
- **Every object with `properties` in a request has `additionalProperties: false`** (headers excepted).
  `openapi:check` fails otherwise. Response schemas should too.
- A query parameter that may repeat has `type: "array"`. Query objects (`a[b]=1`) are not supported.
- Path, query and header values are converted only where the schema does not allow `string`.
- An open enum in a response is `type: "string"`, never `enum`.
- In a tagged union, each branch gives the tag with `const` and requires it. The runtime then checks only
  that branch ([Limits](runtime.md#limits)).
- `default` is not applied: a field that was not sent stays absent.
- In the operation schema, `progress.stage` and `progress.message` are optional strings, never null, and
  `progress.percent` is required, a number or null. The runtime leaves out what it does not know.

## Manifest

`manifest.json` holds `modelVersion` and `files`: every other generated file, relative to the output
folder with `/`, sorted by byte value, with the case it has on disk. A later run uses it to remove
the files that are no longer needed. The runtime does not read it.
