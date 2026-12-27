<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Definition;

/** What the runtime needs to know about an API as a whole. */
final readonly class Api
{
    /** The model versions this package can serve. */
    public const SUPPORTED_MODEL_VERSIONS = [1];

    /**
     * @param  string  $errorTypeBase  Problem `type` is this text followed by the error code.
     * @param  string  $schemaBase  Base URI of the `$id` of every schema file. It ends with a slash.
     * @param  string  $schemaDirectory  Folder that holds the schema files.
     * @param  list<class-string<EndpointDefinition>>  $endpoints
     */
    public function __construct(
        public string $title,
        public string $version,
        public int $modelVersion,
        public string $errorTypeBase,
        public string $schemaBase,
        public string $schemaDirectory,
        public array $endpoints,
        public CaseStyle $codeCase = CaseStyle::Snake,
        public CaseStyle $fieldCase = CaseStyle::Snake,
    ) {}
}
