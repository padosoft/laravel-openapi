# Idempotency

## The key

`Idempotency-Key` is a quoted string (draft-ietf-httpapi-idempotency-key-header-09); the same text
without quotes is accepted and is the same key. 1 to 255 printable ASCII characters; a key without
quotes has no spaces. A key belongs to a tenant, an actor (kind, id and the person an agent acts for),
an API and an endpoint. It is remembered for 24 hours (`openapi.idempotency.ttl`) from the first answer.
After that the key is new again.

"The same request" means the same endpoint, route (the mount point and every one of its parameters,
such as a project), path parameters, query, declared headers, body and `If-Match`. The order of object members does not matter.

## What is remembered

| Outcome | Record | Changes of the handler |
|---|---|---|
| 2xx, proposals included | Kept | Committed |
| 4xx raised by the handler | Kept | Rolled back |
| 401, 403, 408, 425, 429 raised by the handler | None | Rolled back |
| 5xx, any other exception | None | Rolled back |
| A refusal before the handler (subject, `If-Match`, policy) | None | Nothing was written |

A replay has `Idempotency-Replayed: true`. It repeats the stored body, so a problem keeps the
`instance` of the first failure, and it does not load the subject again.

A request with the same key that arrives while the first one runs gets 409 with `Retry-After`. Its
content cannot be compared yet, so this is also the answer when it differs.

## One transaction

The record and the handler's writes are committed together. This holds only for writes on the
connection named by `openapi.idempotency.connection`. Work outside that database (mail, HTTP calls,
queues that are not `after_commit`) is not undone by a rollback. A handler may use
`DB::transaction()`, but must not commit or roll back what it did not open.

The record holds the answer body until it expires: treat the table like the data in it.

## Databases

| | Claim | A second request while the first runs |
|---|---|---|
| PostgreSQL | `pg_try_advisory_xact_lock` | 409 at once |
| MySQL, MariaDB | Insert of the row first | **Waits** for the first one, then replays it; 409 after the lock wait timeout |
| SQLite | Insert of the row first | **Waits** up to the busy timeout, then 409 |

PostgreSQL is what the guarantees are tested on, at the default isolation level (`READ COMMITTED`).
The insert path is tested on SQLite in one process only; MySQL and MariaDB are not tested.
If a process dies, the database drops its transaction, so no key stays stuck.
