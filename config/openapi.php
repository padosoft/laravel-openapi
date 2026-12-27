<?php

declare(strict_types=1);

return [
    /*
    | Where handlers are: the namespace of the generated code => the namespace of your classes.
    | With ['App\\Api' => 'App\\Http\\Api'], App\Api\Books\EditBook\EditBookHandler is handled by
    | App\Http\Api\Books\EditBook. A binding in the container wins.
    */
    'handlers' => [],

    /*
    | One SubjectResolver for each kind of record, for example 'book' => BookSubjects::class.
    */
    'subjects' => [],

    /*
    | Largest request body in bytes, unless the endpoint sets its own limit.
    */
    'max_body_bytes' => 1_048_576,

    /*
    | How many objects and lists of a request body may be inside each other.
    */
    'max_body_depth' => 64,

    /*
    | For schemas that refer to themselves through a union without a tag: how many times one value of a
    | body may be checked. The number doubles with every level of such a union. Tagged unions are not
    | counted. The repeated checks of a whole body have a fixed, much larger limit of their own.
    */
    'max_union_branches' => 1024,

    /*
    | The application has no tenants, so the default TenantResolver is what it wants. openapi:check
    | warns about the default until this is true.
    */
    'single_tenant' => false,

    /*
    | Value of WWW-Authenticate on 401.
    */
    'challenge' => 'Bearer',

    /*
    | Key that signs cursors. Null uses APP_KEY and APP_PREVIOUS_KEYS.
    */
    'cursor_key' => env('OPENAPI_CURSOR_KEY'),

    'idempotency' => [
        // Must be the connection the handlers write to, or the record and the change are not atomic.
        'connection' => null,
        'table' => 'openapi_idempotency_keys',
        // Seconds a key is remembered.
        'ttl' => 86_400,
        // Load the package's migration. Set false after publishing it.
        'migrations' => true,
    ],

    'responses' => [
        // 'strict' (error), 'sample' (log), 'off'. Null: strict, and sample in production.
        'validate' => null,
        // Share of answers checked in 'sample' mode.
        'sample_rate' => 0.01,
    ],

    /*
    | Path patterns whose unknown paths belong to an API, for APIs mounted without a prefix:
    | ['api/*' => App\Api\LibraryApi::class]. Prefixes of mounted routes are found by themselves.
    */
    'problem_paths' => [],
];
