<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

/**
 * The use cases of the content module, built once by the module entrypoint
 * (`content.use_cases`). The CLI and the HTTP API call the same instances
 * (ADR-024 section 1).
 */
final readonly class ContentUseCases
{
    public function __construct(
        public ContentRequestParser $parser,
        public ListContentTypes $listTypes,
        public CreateContent $create,
        public ReviseContent $revise,
        public GetContent $get,
        public ListContents $list,
        public ListRevisions $listRevisions,
        public GetRevision $getRevision,
        public DeleteContent $delete,
        public PublishContent $publish,
        public UnpublishContent $unpublish,
        public PreviewContent $preview,
        public ContentAccess $access,
    ) {}
}
