# Events and webhooks

**Deliveries are at least once and may arrive out of order.** The receiver ignores duplicates for you,
but it cannot put events in order: your handler must look at `$event->time` and `$event->subject`
before overwriting anything with what an event says.

Events are CloudEvents 1.0 in JSON. Webhooks are signed with HTTP Message Signatures (RFC 9421) over a
Content-Digest (RFC 9530), with Ed25519 by default and `hmac-sha256` for receivers that cannot do it.

## Required settings

There are no defaults for these, and nothing works without the ones for your side.

**To receive**, for each sender profile (`openapi-events.receiver.profiles.<name>`):

| Setting | Value |
|---|---|
| `url` | Your public address, exactly as that sender has it, or a list of them |
| `allowed_sources` | The `source` values it may use. `['*']` allows any, and only when written |
| `allowed_types` | The event types it may send. `['*']` allows any. With a single profile it may be left out: the handlers are the list |
| `keys`, `jwks_url` or `verifier` | How its signature is checked |

A profile with a missing setting answers 500, the reason is reported, and the sender keeps trying.

**To send**: `openapi-events.signing.key_id` and `private_key` (HMAC endpoints bring their own secret), a
`Scope` for every endpoint and every event, and the relay in the scheduler.

## Setup

The package registers its events service provider by itself. Then:

```bash
php artisan vendor:publish --tag=openapi-events-config
php artisan migrate
```

The inbox and the outbox must be on the same database connection as your business tables
(`openapi-events.database.connection`). The guarantees below come from sharing a transaction.

Requires `ext-sodium` and, to send or to fetch a JWK Set, `ext-curl`.

An application that neither sends nor receives events sets `openapi-events.database.migrations` to
`false`, and gets none of the tables.

## Keys

```php
$key = \Padosoft\OpenApi\Events\Testing\Webhooks::key('2026-12');
$key['privateKey']; // OPENAPI_EVENTS_PRIVATE_KEY, keep it secret
$key['jwks'];       // the public JWK Set, for receivers
```

Set `OPENAPI_EVENTS_KEY_ID`, `OPENAPI_EVENTS_PRIVATE_KEY` and, to publish the public keys,
`OPENAPI_EVENTS_JWKS_PATH` (for example `.well-known/jwks.json`).

**Rotating.** Put the next public key in `OPENAPI_EVENTS_PUBLISHED_KEYS` (a JWK Set). Wait until
receivers have seen it (they cache for an hour, and fetch again on an unknown key id). Then make it the
signing key, and keep the old public key published for a few minutes.

## Sending

```php
DB::transaction(function () use ($release, $factory, $outbox) {
    $release->publish();

    $outbox->append(Scope::of($release->tenant_id), [$factory->make(
        'com.padosoft.editorial.release.published.v1',
        ['version' => $release->version],
        subject: $release->slug,
    )]);
});
```

`append()` refuses to run outside a transaction. It writes one delivery for each subscribed endpoint of
the scope; an event nobody subscribes to is not kept.

Before writing anything, `append()` checks the data of every event against the schema registered for its
type (`schemas` in the configuration) and throws `InvalidEvent`, naming the type and the fields, never the
values. Your transaction rolls back, so no change is saved with an event that every receiver would refuse.
Nothing is dropped on sending: a field the schema refuses (`additionalProperties: false`) is an error.
A type **without** a registered schema is sent unchecked, as a receiver without one accepts it. (In
TypeScript every event is built from a definition with a schema, so the question does not come up there.)

### Generated classes

The `laravel-server` generator writes a class for each event of the API definition
([Generated code](generated-code.md#events-and-webhooks)). Register their schemas in
`config/openapi-events.php`, without listing them one by one:

```php
'schemas' => App\Api\Events\SchemaMap::all(),
```

To send, give the typed data and let the class make the event:

```php
$outbox->append(Scope::of($tenantId), [
    (new BookLent(new BookLentData(bookId: $book->id, memberId: $member->id, dueOn: $due)))
        ->toEvent($factory, branch: $branch->code, subject: $book->id),
]);
```

`append()` checks the data of these events too: `SchemaMap::all()` registers a schema for each of them.

To receive, extend the generated handler and name your class in `receiver.handlers`:

```php
final class RecordLoan extends BookLentHandler
{
    protected function on(BookLent $event, CloudEvent $envelope): void
    {
        // $event->data->bookId
    }
}

'handlers' => [BookLent::TYPE => RecordLoan::class],
```

`BookLent::from($envelope)` reads the same class anywhere else.

### Scopes

An endpoint belongs to a scope, usually a tenant, and gets only the events of that scope.
`Scope::of($tenantId)` and `Scope::global()` have no default: write `Scope::global()` if your application
has no tenants, or for events that concern nobody in particular. A global endpoint gets global events only.
The database holds a digest of the scope, so names that differ only in case stay apart.

```php
$endpoints = app(Endpoints::class);
$scope = Scope::of($tenantId);

$id = $endpoints->register($scope, $customerUrl, ['com.padosoft.editorial.release.published.v1']); // or ['*']
$endpoints->register($scope, $otherUrl, ['*'], 'k1', $secretOfAtLeast32Bytes);                      // HMAC

$endpoints->all($scope);          // without secrets
$endpoints->pause($scope, $id);   // waiting deliveries are kept, new events are not added
$endpoints->resume($scope, $id);  // also after a 410
$endpoints->retry($scope, $id);   // puts its failed deliveries back in the queue
$endpoints->delete($scope, $id);  // with its deliveries and attempts
```

Each takes the scope: with the id of another scope's endpoint it does nothing and returns `false`, or 0.

Schedule the relay **in the background**, so that a long run does not delay your other tasks:

```php
Schedule::command('openapi-events:relay')->everyMinute()->runInBackground();
```

It is safe to run it in several processes and on several machines. Endpoints take turns, one delivery
each, the longest waiting first. A run makes at most 100 attempts (`--limit`) and at most 10 for one
endpoint (`--per-endpoint`), so a slow endpoint costs a run at most 10 timeouts.

| Answer | What happens |
|---|---|
| 2xx | Done |
| 410 | The endpoint is disabled, its waiting deliveries fail, `EndpointDisabled` is dispatched: tell the owner |
| 429, 503 | Waits as `Retry-After` says (at least 5 seconds), otherwise the schedule |
| 401 | The schedule, for up to 24 hours (a wrong clock or a new key usually repairs itself). Another answer in between starts the 24 hours again; a timeout or a failed connection is no answer and does not |
| Other 4xx, 3xx, a forbidden address | 4 attempts, then `DeliveryFailed` |
| 5xx, timeout, no connection, unknown host | Waits of 1 min, 5 min, 15 min, 1 h, 3 h, 6 h, then 12 h, until 3 days; then `DeliveryFailed` |

Each attempt is recorded in `openapi_webhook_attempts`: time, outcome, status, duration and at most
200 escaped characters of the answer.

An attempt is counted when a relay takes the delivery. If the relay dies before reporting, the attempt is
recorded as `unfinished` once the lease (2 minutes) has passed. After 5 such claims in a row the delivery
fails with the outcome `abandoned`, so a delivery that crashes the relay cannot do it for ever.
What goes wrong with one delivery, or in your listener of `DeliveryFailed` or `EndpointDisabled`, is logged
with the class of the error and the run goes on with the others. Such a listener is not called again.

### Pruning

**Nothing is removed by itself:** the inbox, the deliveries (with their payloads) and the attempts grow
until you prune them.

```php
Schedule::command('openapi-events:prune')->daily();
```

By default it keeps inbox ids and finished deliveries for 30 days (`prune.inbox_days`,
`prune.delivery_days`, or `--inbox-days`, `--delivery-days`). Waiting deliveries and endpoints are never
removed.

An inbox id is what stops a repeated delivery from taking effect twice, so it must outlive the sender's
retries. The command refuses fewer days than `receiver.sender_retry_window` plus one (4 days at least).
If a sender of yours retries for longer than three days, or its relay may be stopped for longer, raise the
window.

### Addresses typed by customers

Only `https` to public addresses. The name is resolved and checked at every attempt, and the request is
made to exactly the addresses that were checked. No redirects, no proxy, 10 seconds, 4 KB of answer.

For development, `OPENAPI_EVENTS_ALLOW_LOCAL_TARGETS=true`
(`sender.allow_local_targets_in_development`) allows loopback and private network addresses, over
`http` too. Link-local addresses, and so cloud metadata services, stay forbidden. The setting counts
only when the environment is `local` or `testing`.

## Receiving

```php
// routes/api.php, or anywhere outside the "web" group (CSRF)
\Padosoft\OpenApi\Events\WebhookRoute::post('webhooks/billing', 'billing');
```

```php
// config/openapi-events.php
'receiver' => [
    'handlers' => ['com.example.invoice.paid.v1' => \App\Webhooks\InvoicePaid::class],
    'profiles' => [
        'billing' => [
            'url' => 'https://app.example.com/api/webhooks/billing',
            'jwks_url' => 'https://billing.example.com/.well-known/jwks.json',
            'allowed_sources' => ['urn:padosoft:product:billing'],
            'allowed_types' => ['com.example.invoice.paid.v1'],
        ],
    ],
],
'schemas' => ['com.example.invoice.paid.v1' => resource_path('schemas/invoice-paid.json')],
```

```php
final class InvoicePaid implements EventHandler
{
    public function handle(CloudEvent $event): void { /* ... */ }
}
```

**The signature is checked against `url`, never against the address of the request**, whose `Host` the
caller chooses: a delivery made for somebody else cannot be replayed to you. Write the address as the
sender registered it, query included; case of the host, a default port and dot segments do not matter.
Proxies need no special setup for this.

A fetched `jwks_url` set is fresh for an hour. While it is fetched again, or while its host cannot be
reached, the known keys stay valid for up to 24 hours; a removed key ends at the next successful fetch.
A set that holds an HMAC secret is refused whole.

A body over 1 MB (`receiver.max_bytes`) is answered **413** before anything else is looked at, and a
method other than POST **405**. Then, in order, the middleware:

1. checks that `@method`, `@target-uri`, `content-type` and `content-digest` are signed
   with the tag `padosoft-webhook`, the key and its algorithm, `created` within 5 minutes, the digest and
   the signature. Every failure is the same **401** (`WWW-Authenticate: Signature`); the reason is in the
   log. A signed delivery with another content type than CloudEvents JSON is **415**;
2. reads the event or the batch (at most 100) and checks hop count, source, type and schema. Anything wrong is
   **422**, and nothing of the batch is processed;
3. for each event, in one transaction, records profile + `source` + `id` (so one sender cannot make
   another's event look like a duplicate) and runs the handler. A duplicate does
   nothing. The answer is **204**; a handler that throws gives **500** and leaves no trace, so the sender
   tries again.

What the transaction cannot undo, such as a mail or a call to another service, must be queued to run
after the commit.

Data fields your schema does not know are **dropped and logged**, so a newer sender can talk to you.

Events have the same limits as request bodies, from `config/openapi.php`, answered with **422**:
`max_body_depth` (objects and lists inside each other, over the whole body; rule `too_deep`) and
`max_union_branches` (how often data under a recursive union may have to be checked; rule `too_complex`).
A data schema may only refer to itself, with `#` or `#/...`. Registering one with another `$ref`, a
`$dynamicRef` or a nested `$id` fails, because the cost of checking it could not be worked out.
An event type without a handler is logged and recorded as received: it will not be handled later.

**Loops.** An event built with `EventFactory` inside a handler copies the correlation id and raises
`hopcount`. Above 8 it is rejected and `HopLimitExceeded` is dispatched: raise an alert. In a queued job,
pass `causedBy: $event`.

To read another signature scheme, give a profile a `verifier` class implementing `EventVerifier`. The
body must still be a CloudEvent. The verifier gets all request headers.

## Testing

```php
$receiver = new FakeReceiver(new HttpVerifier(new KeySet($signer->verificationKey())));
app()->instance(WebhookTransport::class, $receiver);
app()->instance(Resolver::class, new FakeResolver(['hooks.example.test' => ['93.184.216.34']]));
// ... append, run the relay, then $receiver->events()

$request = Webhooks::request($signer, 'http://localhost/webhooks', $event); // the profile's `url`
$this->call('POST', $request->targetUri, [], [], [], Webhooks::server($request), $request->body);
```

`tests/Fixtures/Vectors` holds the RFC 9421 and 9530 vectors and one webhook signed by this package.
Other implementations, such as the TypeScript one, should read the same files.

The package's own tests run on SQLite. Set `OPENAPI_TEST_PGSQL_URL=pgsql://user:password@host:port/db`
to run the locking tests with several processes, and `OPENAPI_TEST_DB=pgsql` to run all of them there.
**That database is wiped.**
