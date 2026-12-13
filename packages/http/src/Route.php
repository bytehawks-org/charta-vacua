<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * One HTTP route, declared by a module and contributed to `http.routes`.
 *
 * The path template uses OpenAPI syntax (ADR-010): it starts with `/`; each
 * segment is either literal (`[A-Za-z0-9._~-]+`) or a parameter `{name}` with
 * `name` matching `[a-zA-Z_][a-zA-Z0-9_]*`. A parameter name occurs once. A
 * trailing slash is invalid, except for the root `/`. There are no regular
 * expressions, wildcards or optional segments.
 *
 * The handler service must implement `Psr\Http\Server\RequestHandlerInterface`;
 * the dispatcher checks this at request time because the container resolves
 * lazily.
 */
final readonly class Route
{
    public const array METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    private const string LITERAL = '/\A[A-Za-z0-9._~-]+\z/D';
    private const string PARAM = '/\A\{([a-zA-Z_][a-zA-Z0-9_]*)\}\z/D';
    private const string OPERATION_ID = '/\A[A-Za-z][A-Za-z0-9_.-]{0,127}\z/D';
    public const int MAX_SEGMENTS = 32;
    public const int MAX_TEMPLATE_BYTES = 512;

    /** @var list<string> path segments; a parameter is stored as `{name}` */
    public array $segments;

    /**
     * @throws HttpRouteException on any invalid field
     */
    public function __construct(
        public string $method,
        public string $pathTemplate,
        public string $operationId,
        public string $owner,
        public string $handlerServiceId,
    ) {
        if (!in_array($method, self::METHODS, true)) {
            throw new HttpRouteException(HttpErrorCode::RouteInvalid, 'Unsupported HTTP method.', ['operationId' => $operationId]);
        }
        if (preg_match(self::OPERATION_ID, $operationId) !== 1) {
            throw new HttpRouteException(HttpErrorCode::RouteInvalid, 'Invalid operation ID.');
        }
        if ($owner === '' || $handlerServiceId === '') {
            throw new HttpRouteException(HttpErrorCode::RouteInvalid, 'Owner and handler service ID are required.', ['operationId' => $operationId]);
        }
        $this->segments = self::parseTemplate($pathTemplate, $operationId);
    }

    /**
     * Template with every parameter replaced by `{}`: two routes with the same
     * method and shape conflict whatever the parameter names are.
     */
    public function shape(): string
    {
        return '/' . implode('/', array_map(static fn(string $s): string => $s[0] === '{' ? '{}' : $s, $this->segments));
    }

    /**
     * @return list<string>
     */
    private static function parseTemplate(string $template, string $operationId): array
    {
        $invalid = static fn(string $why): HttpRouteException => new HttpRouteException(
            HttpErrorCode::RouteInvalidTemplate,
            'Invalid path template: ' . $why . '.',
            ['operationId' => $operationId],
        );
        if ($template === '' || $template[0] !== '/' || strlen($template) > self::MAX_TEMPLATE_BYTES) {
            throw $invalid('must start with "/" and stay short');
        }
        if ($template === '/') {
            return [];
        }
        $segments = explode('/', substr($template, 1));
        if (count($segments) > self::MAX_SEGMENTS) {
            throw $invalid('too many segments');
        }
        $names = [];
        foreach ($segments as $segment) {
            if (preg_match(self::PARAM, $segment, $m) === 1) {
                if (isset($names[$m[1]])) {
                    throw $invalid('duplicate parameter name');
                }
                $names[$m[1]] = true;
            } elseif (preg_match(self::LITERAL, $segment) !== 1) {
                throw $invalid('empty segment, trailing slash or invalid character');
            }
        }

        return $segments;
    }
}
