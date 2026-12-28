<?php

declare(strict_types=1);

return [
    // Null means the default connection. The outbox and the inbox must be on the connection
    // your business tables are on, or the "both or neither" guarantees do not hold.
    'database' => [
        'connection' => env('OPENAPI_EVENTS_DB_CONNECTION'),
        // Create the tables. Set false when the application neither sends nor receives events.
        'migrations' => true,
    ],

    // The default "source" of events built with EventFactory, e.g. "urn:padosoft:product:x".
    'source' => env('OPENAPI_EVENTS_SOURCE'),

    // Data schemas by wire type: a JSON Schema as an array, JSON text or a file path.
    'schemas' => [],

    'signing' => [
        'key_id' => env('OPENAPI_EVENTS_KEY_ID'),
        // Base64url of the 32 byte Ed25519 private key, the "d" member of a JWK.
        'private_key' => env('OPENAPI_EVENTS_PRIVATE_KEY'),
        // JWK Set of further public keys to publish: the old or the next one during a rotation.
        'published_keys' => env('OPENAPI_EVENTS_PUBLISHED_KEYS'),
        // Path that serves our public keys, or null to serve nothing.
        'jwks_path' => env('OPENAPI_EVENTS_JWKS_PATH'),
    ],

    'receiver' => [
        'max_bytes' => 1_048_576,
        'max_batch' => 100,
        'max_hops' => 8,
        'tolerance' => 300,
        // The longest time any of our senders may retry, in seconds. Inbox ids are never
        // pruned before it has passed.
        'sender_retry_window' => 259_200,
        // Handler classes (EventHandler) by wire type.
        'handlers' => [],
        // One entry per sender, chosen with the middleware parameter: openapi.webhook:name
        'profiles' => [
            'default' => [
                // Required. The public address this sender calls, exactly as registered with
                // it, or a list of them. Signatures are checked against it, never against
                // the Host of the request.
                'url' => env('OPENAPI_EVENTS_WEBHOOK_URL'),
                // Required. Accepted "source" values; ['*'] allows any.
                'allowed_sources' => [],
                // Accepted event types; ['*'] allows any. Required when there is more than
                // one profile. With one, the handlers are the list.
                'allowed_types' => [],
                // One of the three below is required.
                // A JWK Set as JSON text. "oct" keys are HMAC secrets.
                'keys' => env('OPENAPI_EVENTS_TRUSTED_KEYS'),
                // The sender's published JWK Set, fetched and cached.
                'jwks_url' => env('OPENAPI_EVENTS_JWKS_URL'),
                // A class implementing EventVerifier, to read another signature scheme.
                'verifier' => null,
            ],
        ],
    ],

    // What openapi-events:prune removes. It never runs by itself.
    'prune' => [
        'inbox_days' => 30,
        'delivery_days' => 30,
    ],

    'sender' => [
        'timeout_ms' => 10_000,
        'connect_timeout_ms' => 5_000,
        'response_limit' => 4096,
        // Waits between attempts, in seconds; the last one repeats until max_age.
        'backoff' => [60, 300, 900, 3600, 10800, 21600, 43200],
        'max_age' => 259_200,
        'client_error_attempts' => 4,
        // A 401 (wrong clock, key just changed) is retried for this long.
        'unauthorized_max_age' => 86_400,
        // Claims in a row that never report (the relay died) before a delivery is given up.
        'max_unfinished_claims' => 5,
        'lease' => 120,
        // Allows loopback and private network addresses, over http too, for development.
        // It counts only when the application environment is "local" or "testing".
        'allow_local_targets_in_development' => (bool) env('OPENAPI_EVENTS_ALLOW_LOCAL_TARGETS', false),
    ],
];
