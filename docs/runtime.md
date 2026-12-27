# Using the runtime

## Setup

```php
// routes/api.php
Route::prefix('v1')->group(base_path('generated/routes/books.php'));

// a service provider
$this->app->bind(ActorResolver::class, TokenActors::class);       // who is calling (required)
$this->app->bind(TenantResolver::class, OrgTenants::class);       // default: one tenant
$this->app->bind(ProposalGateway::class, Proposals::class);       // needed for agent writes
$this->app->bind(ActionPolicy::class, AgentGrants::class);        // default: agents ask before writing
```

```php
// config/openapi.php: where your handlers are
'handlers' => ['App\\Api' => 'App\\Http\\Api'],
```

For each endpoint write one class. `App\Api\Books\EditBook\EditBookHandler` is implemented by
`App\Http\Api\Books\EditBook`, with nothing to register. A container binding of the interface wins.

List a `SubjectResolver` for each kind of record in `config/openapi.php` (`subjects`), run the
migration, then `php artisan openapi:check`. `openapi:routes` lists the endpoints and `openapi:prune`
deletes expired idempotency records.

`openapi:check` also warns, without failing:

| Code | When | What to do |
| --- | --- | --- |
| `tenant_resolver_default` | Every caller is in one tenant | Bind a `TenantResolver`, or set `openapi.single_tenant` to true |
| `idempotency_prune_not_scheduled` | An endpoint takes a key | `Schedule::command('openapi:prune')->daily();` |
| `webhook_relay_not_scheduled` | An active webhook endpoint exists | `Schedule::command('openapi-events:relay')->everyMinute();` |
| `events_prune_not_scheduled` | Webhooks are sent or received | `Schedule::command('openapi-events:prune')->daily();` |

Only `Schedule::command` is seen: a command that something else starts is still warned about.

Every endpoint needs a signed in actor, unless its definition says `access: "public"`.

On a public endpoint nobody needs to sign in. Credentials that are sent are still recognised
(`$context->actor`, which may be null), and an agent is refused when the endpoint is closed to agents.
**The tenant resolver and the policy are not asked**: there may be nobody to ask about, and a caller
could get around a refusal by leaving the credentials out. So a public handler must return only what
anyone may see, and find any tenant itself. An `ActorResolver` that throws on bad credentials still
refuses them; one that returns null makes the caller anonymous.

## A request

| Step | Refuses with |
|---|---|
| `SignIn` | 401 `unauthorized` |
| `ResolveTenant` | 404 `not_found` |
| `CheckActorKind` | 403, also for agents on endpoints closed to them |
| `CheckScopes` | 403 with `details.missing_scopes` and `WWW-Authenticate: … error="insufficient_scope"` |
| `ValidateInput` | 413, 415, 400 `invalid_json`, 422 `validation_failed` (limits below) |
| `Idempotency` | 400, 409, 422 |
| `CheckServerRules` | 422 `validation_failed` from the handler's server rules |
| `LoadSubject` | 404, 428, 412 |
| `ApplyPolicy` | 403, or 202 with a proposal |
| `CallHandler` | what the handler throws |
| `ValidateAnswer`, `AddHeaders` | on the way back |

The steps are in `Http\Steps`, their order in `EndpointController::STEPS`. To replace one, bind its
class name to your own `Http\Step`.

## Errors

Throw `Problems::…()` or a generated error. Laravel's authentication, authorisation, validation,
model and HTTP exceptions are translated. Any other exception is reported and answered as
`internal_error`, with nothing about it in the answer, even with `app.debug`.

Only routes of an API are affected. An unknown path gets `route_not_found` when it is under the prefix
of an API; this includes unknown paths under that prefix which you might have meant for other routes.
For an API mounted without a prefix, set `openapi.problem_paths`.

## Limits

A request body may nest 64 objects and lists (`openapi.max_body_depth`), or it is refused with
`too_deep`.

A union is **tagged** when every branch takes objects only and requires the same field with its own
`const` (or `enum` of one value), directly or through `$ref` and `allOf`; one branch may also be
`{"type": "null"}`. Only the branch the tag names is checked, so a document of thousands of nested
blocks costs what its size costs. A tag that names no branch is one `invalid_value` issue at the tag,
with the names there are; a missing tag is one `required` issue.

Other unions are tried branch by branch. In a schema that refers to itself through such a union, the
work doubles with every level: a few hundred bytes could use all the memory. So one value of a body
may be checked 1024 times (`openapi.max_union_branches`), and a whole body may cause 100,000 repeated
checks, or it is refused with `too_complex`. The first is about ten levels of a union of two, in any
number of places; the second is what a long list of such values adds up to. Branching through
`dependentSchemas`, `if`, `then`, `else` and `not` counts too. Give the branches a tag instead of
raising the limit: every further level needs twice the memory. Schemas that do not refer to
themselves are not counted.

A `$ref` may point into the branches of a tagged union, from any file of the schema directory.

## Middleware of the application

Put checks on the routes (the group that requires the route files). Route middleware runs for every
spelling of a path that reaches an endpoint. A check that compares the path as text, such as
`$request->is('v1/admin*')` in a global middleware, is not covered by this.

## Responses thrown by a handler

On a request with an idempotency key, the status of an `HttpResponseException` counts as that of any
other answer: below 400 the changes are kept, a lasting 4xx undoes them, and both are remembered;
other failures undo them and free the key. A repeat has the same status, headers and body, without
cookies. The body of a streamed response cannot be repeated.

## Edits

`If-Match` is compared early, but the record can change afterwards. The handler must repeat the check
in the update (`WHERE revision = ?`, with `$context->subject()->revision`) and throw
`Problems::preconditionFailed()` when nothing was updated.

For a merge patch, `MergePatch::apply()` works on decoded JSON; `$context->body` is the patch as sent.

## Proposals

`ProposalGateway::propose()` returns a `Proposal`, whose `location` is required: it is where the
caller reads the decision. It receives the validated input, the filled `describe` sentence, `If-Match`
and the idempotency key. When the endpoint takes a key, the call happens in the same transaction.
The sentence shows at most 200 characters of each value. It is a summary, not what is approved: the
approval screen must also show the whole input (`ProposalRequest::$input`).
The package has no entry point to run an approved proposal: build the input again with
`Data\Hydrator` and call the handler, after checking policy and revision yourself.

## Cursors

`$context->page()` gives `limit` and `position`; `cursorAfter()` makes `next_cursor`. A cursor is
signed and bound to its list (API, endpoint, tenant, path parameters) and to the filters. A changed
filter is refused with `cursor_filters_changed`, anything else with `invalid_cursor`. It is not encrypted.
Put a unique column in the position, so that the order is total.

## Answers

A field is declared when a schema that applies to the value names it: through `$ref`, `allOf`, the
branches of a union that can hold the value, `dependentSchemas`, and `if` with `then` or `else`. When
no branch can hold an object the answer is wrong, and only what every branch declares is kept. When
there are too many unions to try in every combination (4096 per answer), only what is declared outside
them is kept.

Undeclared fields are removed. A wrong answer is a 500 outside production; in production it is logged
for a sample (`openapi.responses`).

## Tests

`new Testing\ApiClient($this->app)` calls endpoints by class; the trait `Testing\AssertsApi` adds
`assertMatchesApi()`. `Testing\FakeProposalGateway` records proposals, and
`Idempotency\InMemoryIdempotencyStore` replaces the database (without transactions).
