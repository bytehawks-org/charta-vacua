<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Http;

use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpErrorCode;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Reads the small JSON bodies of the auth operations: `application/json`, strict decoding (duplicate keys and bad
 * UTF-8 are errors), one flat object whose members are all strings, with exactly the expected keys.
 * Failures never echo a submitted value.
 */
final class JsonBody
{
    private const int MAX_DEPTH = 4;

    private function __construct() {}

    /**
     * Reads a JSON object whose member names are in `$allowed` (members may be of any JSON type; the caller checks the types).
     *
     * @param list<string> $allowed
     *
     * @return array<string, mixed>
     *
     * @throws HttpProblem 415 (media type), 400 (not valid JSON), 422 (not an object, or an unknown member)
     */
    public static function fields(ServerRequestInterface $request, array $allowed): array
    {
        $data = self::object($request);
        $errors = [];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowed, true)) {
                $errors[] = new FieldError('/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', substr($key, 0, 64)), 'input.unknown');
            }
        }
        if ($errors !== []) {
            throw new HttpProblem(422, IdentityErrorCode::ValidationFailed, 'The request body is not valid.', $errors);
        }

        return $data;
    }

    /**
     * @param list<string> $keys the required member names; every member must be a string
     *
     * @return array<string, string>
     *
     * @throws HttpProblem 415 (media type), 400 (not valid JSON), 422 (not an object of strings with exactly these members)
     */
    public static function strings(ServerRequestInterface $request, array $keys): array
    {
        $data = self::object($request);
        $errors = [];
        $result = [];
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;
            if (!array_key_exists($key, $data)) {
                $errors[] = new FieldError('/' . $key, 'input.required');
            } elseif (!is_string($value)) {
                $errors[] = new FieldError('/' . $key, 'input.type');
            } else {
                $result[$key] = $value;
            }
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $keys, true)) {
                $errors[] = new FieldError('/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', substr($key, 0, 64)), 'input.unknown');
            }
        }
        if ($errors !== []) {
            throw new HttpProblem(422, IdentityErrorCode::ValidationFailed, 'The request body is not valid.', $errors);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function object(ServerRequestInterface $request): array
    {
        $type = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        if ($type !== 'application/json') {
            throw new HttpProblem(415, HttpErrorCode::UnsupportedMediaType, 'The request body must be application/json.');
        }
        $text = (string) $request->getBody();
        try {
            $data = (new StrictJsonDecoder(max(1, strlen($text)), self::MAX_DEPTH))->decode($text, 'request body');
        } catch (InvalidJson $e) {
            throw new HttpProblem(400, HttpErrorCode::BadRequest, 'The request body is not valid JSON.', previous: $e);
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new HttpProblem(422, IdentityErrorCode::ValidationFailed, 'The request body must be an object.', [new FieldError('/', 'input.type')]);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
