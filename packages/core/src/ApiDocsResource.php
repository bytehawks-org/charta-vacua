<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

/**
 * The five resources of the API documentation (ADR-010 rev. 2, "Serving and Swagger UI"). The set is closed: a route exists
 * only for a case of this enum, and a case names a fixed file under `packages/core/assets`, never a request value, so no
 * path can be traversed.
 */
enum ApiDocsResource: string
{
    case Document = 'document';
    case Page = 'page';
    case Bundle = 'bundle';
    case Stylesheet = 'stylesheet';
    case Initializer = 'initializer';

    public const string DOCUMENT_PATH = '/api/openapi.json';
    public const string PAGE_PATH = '/api/docs';
    public const string BUNDLE_PATH = '/api/docs/swagger-ui-bundle.js';
    public const string STYLESHEET_PATH = '/api/docs/swagger-ui.css';
    public const string INITIALIZER_PATH = '/api/docs/swagger-initializer.js';

    /** Content-Security-Policy of the page: scripts and styles only from this origin; no frames, no forms, no base URI. */
    public const string PAGE_CSP = "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    /** The HTML page: no inline script, no inline event handler, no external URL. */
    public const string PAGE_HTML = <<<'HTML'
        <!doctype html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <title>Charta Vacua API documentation</title>
        <link rel="stylesheet" href="/api/docs/swagger-ui.css">
        </head>
        <body>
        <div id="swagger-ui"></div>
        <script src="/api/docs/swagger-ui-bundle.js"></script>
        <script src="/api/docs/swagger-initializer.js"></script>
        </body>
        </html>
        HTML;

    /** The literal path of the route (no parameters). */
    public function path(): string
    {
        return match ($this) {
            self::Document => self::DOCUMENT_PATH,
            self::Page => self::PAGE_PATH,
            self::Bundle => self::BUNDLE_PATH,
            self::Stylesheet => self::STYLESHEET_PATH,
            self::Initializer => self::INITIALIZER_PATH,
        };
    }

    public function operationId(): string
    {
        return 'core.api_docs.' . $this->value;
    }

    public function contentType(): string
    {
        return match ($this) {
            self::Document => 'application/json',
            self::Page => 'text/html; charset=utf-8',
            self::Bundle, self::Initializer => 'application/javascript; charset=utf-8',
            self::Stylesheet => 'text/css; charset=utf-8',
        };
    }

    /** The fixed file of a static asset, relative to `packages/core/assets`; null for the document and the page. */
    public function assetFile(): ?string
    {
        return match ($this) {
            self::Bundle => 'swagger-ui/swagger-ui-bundle.js',
            self::Stylesheet => 'swagger-ui/swagger-ui.css',
            self::Initializer => 'swagger-initializer.js',
            self::Document, self::Page => null,
        };
    }

    /** The document and the page change with a release or a configuration; the assets change only with the vendored version. */
    public function isAsset(): bool
    {
        return $this->assetFile() !== null;
    }
}
