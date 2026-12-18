<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Content;

use ChartaVacua\Core\Application;
use ChartaVacua\Tests\Fixtures\Core\ProjectRoot;
use ChartaVacua\Tests\Fixtures\Identity\IdentityKit;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\Fixtures\OpenApi\ContractValidator;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/ContentDatabase.php';
require_once __DIR__ . '/ContentKit.php';
require_once __DIR__ . '/../core/Support.php';
require_once __DIR__ . '/../openapi/ContractValidator.php';
require_once __DIR__ . '/../identity/IdentityKit.php';
require_once __DIR__ . '/../kernel/Support.php';

/**
 * Contract tests of the `/api/v1` content API (ADR-024 section 6, ADR-010 rev. 2):
 * in-process requests through `Application::handleHttp`, a real engine, and every
 * response checked against the committed OpenAPI document. Concrete classes name the engine.
 */
abstract class ContentApiCases extends TestCase
{
    private const string DOCUMENT_FILE = __DIR__ . '/../../../docs/api/openapi.json';
    private const string SITE_ORIGIN = 'https://cms.example.com';
    private const string PASSWORD = 'correct horse battery staple';

    private static ?ContentDatabase $db = null;

    private ProjectRoot $project;
    private ContractValidator $contract;
    private Application $app;
    private string $cookie = '';
    private string $csrf = '';

    abstract protected static function dsnVariable(): string;

    public static function setUpBeforeClass(): void
    {
        self::$db = ContentDatabase::create(static::dsnVariable());
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->drop();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::db()->clear();
        $this->project = new ProjectRoot();
        $this->project->config('{"i18n": {"supported_locales": ["en", "it"]}, "content": {"locales": ["en", "it"], "default_locale": "en"}, "http": {"allowed_origins": ["' . self::SITE_ORIGIN . '"]}}');
        // The API builds its request schemas from the module fragments: the project root has no docs/ directory.
        $this->contract = new ContractValidator(self::DOCUMENT_FILE);
        $this->app = $this->application();
        // The API needs authentication: create a synthetic user and sign in once per test.
        IdentityKit::useCases(self::db()->connection(), new FixedClock())->createUser->execute('editor', null, 'Editor', self::PASSWORD);
        // Every existing API test runs as an editor (ADR-027 section 3): the permissions of the role are what the assertions need.
        self::db()->connection()->execute("INSERT INTO cv_identity_user_role (user_id, role_key) SELECT id, 'editor' FROM cv_identity_user WHERE username = 'editor'");
        $login = $this->send('POST', '/api/v1/auth/login', '{"username":"editor","password":"' . self::PASSWORD . '"}', ['Content-Type' => 'application/json'], authenticated: false);
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
        $this->cookie = explode(';', $login->getHeaderLine('Set-Cookie'))[0];
        $this->csrf = self::text(self::data($login)['csrfToken']);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    private static function db(): ContentDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private function application(): Application
    {
        // A cheap Argon2id configuration keeps the login fast.
        $env = [
            ...self::db()->env(),
            'CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST' => '64',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST' => '1',
            'CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS' => '1',
        ];

        return new Application($this->project->dir, $env, static function (string $line): void {});
    }

    /**
     * @param array<string, string> $headers
     * @param string|null $body raw body text
     * @param bool $authenticated send the session cookie and, for an unsafe method, the CSRF token and the Origin header
     */
    private function send(string $method, string $target, ?string $body = null, array $headers = [], bool $authenticated = true): ResponseInterface
    {
        if ($authenticated) {
            $headers += ['Cookie' => $this->cookie];
            if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                $headers += ['X-CSRF-Token' => $this->csrf, 'Origin' => self::SITE_ORIGIN];
            }
        }
        $url = parse_url($target);
        $request = new ServerRequest($method, $target, $headers, $body);
        if (isset($url['query'])) {
            parse_str($url['query'], $query);
            $request = $request->withQueryParams($query);
        }

        return $this->app->handleHttp($request);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function sendJson(string $method, string $target, array $body, array $headers = []): ResponseInterface
    {
        return $this->send($method, $target, json_encode($body, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json', ...$headers]);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function data(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * The `items` list of a page response.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function items(ResponseInterface $response): array
    {
        $items = self::data($response)['items'] ?? null;
        self::assertIsArray($items);
        $list = [];
        foreach ($items as $item) {
            self::assertIsArray($item);
            $list[] = $item;
        }

        return $list;
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return list<mixed> the values of one key of every row
     */
    private static function column(array $row, string $key): array
    {
        return array_column($row, $key);
    }

    /**
     * `<field> <code>` of every field error of a problem, sorted.
     *
     * @return list<string>
     */
    private static function errorLines(ResponseInterface $response): array
    {
        $errors = self::data($response)['errors'] ?? null;
        self::assertIsArray($errors);
        $lines = [];
        foreach ($errors as $error) {
            self::assertIsArray($error);
            $lines[] = self::text($error['field'] ?? null) . ' ' . self::text($error['code'] ?? null);
        }
        sort($lines);

        return $lines;
    }

    /** A string member: fails the test when it is not one. */
    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * @param array<array-key, mixed> $content a `Content` response body
     */
    private static function idOf(array $content, string $key = 'id'): string
    {
        return self::text(ContentKit::at($content, 'item', $key));
    }

    /**
     * A valid document. An empty `attrs` must be the object `{}` in JSON.
     *
     * @return array<string, mixed>
     */
    private static function document(string $text = 'Hello'): array
    {
        $document = ContentKit::document($text);
        $document['blocks'][0]['attrs'] = new \stdClass();

        return $document;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function createBody(array $overrides = []): array
    {
        return ContentKit::createBody(['document' => self::document(), ...$overrides]);
    }

    /**
     * Creates an item, checks the 201 against the document and returns the content.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<array-key, mixed>
     */
    private function create(array $overrides = []): array
    {
        $response = $this->sendJson('POST', '/api/v1/contents', self::createBody($overrides));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->contract->assertDocumented('POST', '/api/v1/contents', $response);

        return self::data($response);
    }

    private function assertProblem(ResponseInterface $response, string $method, string $path, int $status, string $code, bool $declared = true): void
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->contract->assertDocumented($method, $path, $response);
        if ($declared) {
            $this->contract->assertStatusDeclared($method, $path, $status);
        }
        self::assertSame($code, self::data($response)['code']);
    }

    // ------------------------------------------------------ authentication

    /**
     * Replaces the three M1 guard tests (`everyOperationIsForbiddenWhileTheGuardIsOn`,
     * `theGuardAlsoCoversUnknownApiPathsAndSparesTheProbes`, `theApiIsOffByDefault`): the same eight operations,
     * the unknown path and the probes, now behind authentication (401 instead of 403).
     */
    #[Test]
    public function everyOperationNeedsAuthentication(): void
    {
        $id = 'a5e26a9e-9f5c-7c3a-8f26-0123456789ab';
        $cases = [
            ['GET', '/api/v1/content-types', '/api/v1/content-types'],
            ['GET', '/api/v1/contents', '/api/v1/contents'],
            ['POST', '/api/v1/contents', '/api/v1/contents'],
            ['GET', "/api/v1/contents/$id", '/api/v1/contents/{id}'],
            ['DELETE', "/api/v1/contents/$id", '/api/v1/contents/{id}'],
            ['GET', "/api/v1/contents/$id/revisions", '/api/v1/contents/{id}/revisions'],
            ['POST', "/api/v1/contents/$id/revisions", '/api/v1/contents/{id}/revisions'],
            ['GET', "/api/v1/contents/$id/revisions/1", '/api/v1/contents/{id}/revisions/{number}'],
        ];
        foreach ($cases as [$method, $target, $template]) {
            $response = $this->send($method, $target, $method === 'POST' ? '{}' : null, ['Content-Type' => 'application/json'], authenticated: false);

            $this->assertProblem($response, $method, $template, 401, 'identity.auth.required', declared: false);
            self::assertStringNotContainsString('PDO', (string) $response->getBody());
        }
    }

    #[Test]
    public function unknownApiPathsAreUnauthorizedAndTheProbesStayOpen(): void
    {
        $unknown = $this->send('GET', '/api/v1/nothing-here', null, [], authenticated: false);
        $probe = $this->send('GET', '/readyz', null, [], authenticated: false);
        $health = $this->send('GET', '/healthz', null, [], authenticated: false);

        self::assertSame(401, $unknown->getStatusCode());
        self::assertSame('identity.auth.required', self::data($unknown)['code']);
        self::assertSame(200, $probe->getStatusCode());
        self::assertSame(200, $health->getStatusCode());
        $this->contract->assertDocumented('GET', '/readyz', $probe);
    }

    // -------------------------------------------------------- happy path

    #[Test]
    public function typesAreListed(): void
    {
        $response = $this->send('GET', '/api/v1/content-types');

        self::assertSame(200, $response->getStatusCode());
        $this->contract->assertDocumented('GET', '/api/v1/content-types', $response);
        $ids = self::column(self::items($response), 'id');
        self::assertSame(['core/article', 'core/page'], $ids);
    }

    #[Test]
    public function createReviseReadListAndDeleteFollowTheContract(): void
    {
        $created = $this->create(['slug' => 'flow', 'title' => 'First']);
        $item = $created['item'];
        self::assertIsArray($item);
        $id = self::text($item['id']);
        self::assertSame(0, $item['lockVersion'], 'The lock version starts at 0.');
        self::assertSame('flow', $item['slug']);
        self::assertSame(1, self::data($this->send('GET', "/api/v1/contents/$id/revisions/1"))['number']);

        $response = $this->send('GET', "/api/v1/contents/$id");
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('"0"', $response->getHeaderLine('ETag'));
        $this->contract->assertDocumented('GET', '/api/v1/contents/{id}', $response);
        $read = self::data($response);
        self::assertSame('First', ContentKit::at($read, 'revision', 'title'));
        self::assertStringContainsString('"attrs":{}', (string) $response->getBody(), 'An empty attrs stays an object.');
        self::assertStringContainsString('"fields":{', (string) $response->getBody());

        $revised = $this->sendJson('POST', "/api/v1/contents/$id/revisions", ['title' => 'Second', 'fields' => ['summary' => 'S2'], 'document' => self::document('Two')], ['If-Match' => '"0"']);
        self::assertSame(201, $revised->getStatusCode(), (string) $revised->getBody());
        $this->contract->assertDocumented('POST', '/api/v1/contents/{id}/revisions', $revised);
        self::assertSame('"1"', $revised->getHeaderLine('ETag'));
        self::assertSame("/api/v1/contents/$id/revisions/2", $revised->getHeaderLine('Location'));
        self::assertSame(2, ContentKit::at(self::data($revised), 'revision', 'number'));

        $list = $this->send('GET', "/api/v1/contents/$id/revisions");
        self::assertSame(200, $list->getStatusCode());
        $this->contract->assertDocumented('GET', '/api/v1/contents/{id}/revisions', $list);
        self::assertSame([1, 2], self::column(self::items($list), 'number'));
        self::assertArrayNotHasKey('document', self::items($list)[0]);

        $revision = $this->send('GET', "/api/v1/contents/$id/revisions/1");
        $this->contract->assertDocumented('GET', '/api/v1/contents/{id}/revisions/{number}', $revision);
        self::assertSame('First', self::data($revision)['title']);

        $items = $this->send('GET', '/api/v1/contents');
        $this->contract->assertDocumented('GET', '/api/v1/contents', $items);
        self::assertSame([$id], self::column(self::items($items), 'id'));
        self::assertNull(self::data($items)['nextCursor']);

        $deleted = $this->send('DELETE', "/api/v1/contents/$id", null, ['If-Match' => '"1"']);
        self::assertSame(204, $deleted->getStatusCode());
        $this->contract->assertDocumentedWithoutBody('DELETE', '/api/v1/contents/{id}', $deleted);
        $this->assertProblem($this->send('GET', "/api/v1/contents/$id"), 'GET', '/api/v1/contents/{id}', 404, 'content.item.not_found');
    }

    #[Test]
    public function theApiRunsWithoutADocsDirectoryInTheProjectRoot(): void
    {
        self::assertDirectoryDoesNotExist($this->project->dir . '/docs');

        $created = $this->create();

        self::assertArrayHasKey('item', $created);
        self::assertDirectoryDoesNotExist($this->project->dir . '/docs');
        // A request schema violation still comes from the runtime schemas (422), not from a missing file (500).
        $invalid = $this->sendJson('POST', '/api/v1/contents', ['unknown' => 1]);
        self::assertSame(422, $invalid->getStatusCode(), (string) $invalid->getBody());
    }

    #[Test]
    public function createReturnsLocationAndETag(): void
    {
        $response = $this->sendJson('POST', '/api/v1/contents', self::createBody(['slug' => 'loc']));

        self::assertSame(201, $response->getStatusCode());
        $id = self::idOf(self::data($response));
        self::assertSame('/api/v1/contents/' . $id, $response->getHeaderLine('Location'));
        self::assertSame('"0"', $response->getHeaderLine('ETag'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function aRevisionWithoutFieldsShowsAnEmptyObject(): void
    {
        $response = $this->sendJson('POST', '/api/v1/contents', ContentKit::createBody(['type' => 'core/page', 'fields' => new \stdClass(), 'document' => self::document()]));

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('"fields":{}', (string) $response->getBody());
        $this->contract->assertDocumented('POST', '/api/v1/contents', $response);
    }

    #[Test]
    public function listPaginatesAndFilters(): void
    {
        $a = $this->create(['slug' => 'a', 'type' => 'core/page', 'fields' => new \stdClass()]);
        $this->create(['slug' => 'b']);
        $this->create(['slug' => 'c', 'locale' => 'it']);

        $first = $this->send('GET', '/api/v1/contents?limit=2');
        $this->contract->assertDocumented('GET', '/api/v1/contents', $first);
        $firstData = self::data($first);
        self::assertCount(2, self::items($first));
        self::assertIsString($firstData['nextCursor']);
        $second = $this->send('GET', '/api/v1/contents?limit=2&cursor=' . rawurlencode($firstData['nextCursor']));
        $this->contract->assertDocumented('GET', '/api/v1/contents', $second);
        self::assertCount(1, self::items($second));
        self::assertNull(self::data($second)['nextCursor']);

        self::assertCount(1, self::items($this->send('GET', '/api/v1/contents?type=core/page')));
        self::assertCount(1, self::items($this->send('GET', '/api/v1/contents?locale=it')));
        $group = self::idOf($a, 'translationGroupId');
        self::assertCount(1, self::items($this->send('GET', '/api/v1/contents?translationGroup=' . $group)));
    }

    #[Test]
    public function aTranslationJoinsAnExistingGroupOnce(): void
    {
        $en = $this->create(['slug' => 'tr-en']);
        $group = self::idOf($en, 'translationGroupId');

        $it = $this->create(['slug' => 'tr-it', 'locale' => 'it', 'translationGroupId' => $group]);
        self::assertSame($group, ContentKit::at($it, 'item', 'translationGroupId'));

        $again = $this->sendJson('POST', '/api/v1/contents', self::createBody(['slug' => 'tr-it-2', 'locale' => 'it', 'translationGroupId' => $group]));
        $this->assertProblem($again, 'POST', '/api/v1/contents', 409, 'content.translation.exists');
    }

    // --------------------------------------------------------- 404 / 412 / 428

    #[Test]
    public function unknownResourcesAreNotFound(): void
    {
        $missing = 'a5e26a9e-9f5c-7c3a-8f26-0123456789ab';
        $item = $this->create(['slug' => 'nf']);
        $id = self::idOf($item);

        $this->assertProblem($this->send('GET', "/api/v1/contents/$missing"), 'GET', '/api/v1/contents/{id}', 404, 'content.item.not_found');
        $this->assertProblem($this->send('GET', '/api/v1/contents/not-a-uuid'), 'GET', '/api/v1/contents/{id}', 404, 'content.item.not_found');
        $this->assertProblem($this->send('GET', "/api/v1/contents/$missing/revisions"), 'GET', '/api/v1/contents/{id}/revisions', 404, 'content.item.not_found');
        $this->assertProblem($this->send('GET', "/api/v1/contents/$id/revisions/9"), 'GET', '/api/v1/contents/{id}/revisions/{number}', 404, 'content.revision.not_found');
        $this->assertProblem($this->send('GET', "/api/v1/contents/$id/revisions/abc"), 'GET', '/api/v1/contents/{id}/revisions/{number}', 404, 'content.revision.not_found');
        $this->assertProblem($this->send('DELETE', "/api/v1/contents/$missing", null, ['If-Match' => '"1"']), 'DELETE', '/api/v1/contents/{id}', 404, 'content.item.not_found');
        $this->assertProblem(
            $this->sendJson('POST', "/api/v1/contents/$missing/revisions", ['title' => 'T', 'document' => self::document()], ['If-Match' => '"1"']),
            'POST',
            '/api/v1/contents/{id}/revisions',
            404,
            'content.item.not_found',
        );
        $this->assertProblem($this->send('GET', '/api/v1/unknown'), 'GET', '/api/v1/contents', 404, 'http.not_found', declared: false);
    }

    #[Test]
    public function aStaleIfMatchIsPreconditionFailed(): void
    {
        $id = self::idOf($this->create(['slug' => 'st']));
        $this->sendJson('POST', "/api/v1/contents/$id/revisions", ['title' => 'T2', 'document' => self::document()], ['If-Match' => '"0"']);

        $revise = $this->sendJson('POST', "/api/v1/contents/$id/revisions", ['title' => 'T3', 'document' => self::document()], ['If-Match' => '"0"']);
        $delete = $this->send('DELETE', "/api/v1/contents/$id", null, ['If-Match' => '"0"']);

        $this->assertProblem($revise, 'POST', '/api/v1/contents/{id}/revisions', 412, 'content.item.stale');
        $this->assertProblem($delete, 'DELETE', '/api/v1/contents/{id}', 412, 'content.item.stale');
        self::assertSame(2, ContentKit::at(self::data($this->send('GET', "/api/v1/contents/$id")), 'revision', 'number'), 'The stale writes changed nothing.');
    }

    #[Test]
    public function aMissingIfMatchIsPreconditionRequired(): void
    {
        $id = self::idOf($this->create(['slug' => 'pr']));

        $revise = $this->sendJson('POST', "/api/v1/contents/$id/revisions", ['title' => 'T', 'document' => self::document()]);
        $delete = $this->send('DELETE', "/api/v1/contents/$id");

        $this->assertProblem($revise, 'POST', '/api/v1/contents/{id}/revisions', 428, 'http.precondition_required');
        $this->assertProblem($delete, 'DELETE', '/api/v1/contents/{id}', 428, 'http.precondition_required');
    }

    #[Test]
    public function aMalformedIfMatchIsABadRequest(): void
    {
        $id = self::idOf($this->create(['slug' => 'bm']));

        foreach (['0', '*', 'W/"0"', '"0", "1"', '"x"'] as $value) {
            $response = $this->send('DELETE', "/api/v1/contents/$id", null, ['If-Match' => $value]);

            $this->assertProblem($response, 'DELETE', '/api/v1/contents/{id}', 400, 'http.bad_request', declared: false);
        }
    }

    // ------------------------------------------------------------------ 422

    #[Test]
    public function aBodyThatBreaksTheSchemaIsUnprocessableWithPointers(): void
    {
        $response = $this->send('POST', '/api/v1/contents', '{"type":5,"title":"","bogus":"do-not-echo-this","document":[]}', ['Content-Type' => 'application/json']);

        $this->assertProblem($response, 'POST', '/api/v1/contents', 422, 'content.validation.failed');
        self::assertSame(['/bogus input.unknown_key', '/document input.type', '/locale input.required', '/title input.empty', '/type input.type'], self::errorLines($response));
        self::assertStringNotContainsString('do-not-echo-this', (string) $response->getBody());
    }

    #[Test]
    public function aBodyThatBreaksTheTypeRulesIsUnprocessable(): void
    {
        $response = $this->sendJson('POST', '/api/v1/contents', self::createBody(['fields' => ['summary' => str_repeat('x', 501), 'secret' => 'do-not-echo-this']]));

        $this->assertProblem($response, 'POST', '/api/v1/contents', 422, 'content.validation.failed');
        $lines = self::errorLines($response);
        self::assertContains('/fields/summary field.max_length', $lines);
        self::assertContains('/fields/secret field.unknown', $lines);
        self::assertStringNotContainsString('do-not-echo-this', (string) $response->getBody());
    }

    #[Test]
    public function aBadDocumentInARevisionIsUnprocessable(): void
    {
        $id = self::idOf($this->create(['slug' => 'bd']));
        $document = self::document();
        $document['blocks'] = [['id' => ContentKit::document()['blocks'][0]['id'], 'type' => 'core/heading', 'v' => 1, 'attrs' => new \stdClass(), 'text' => [['t' => 'x']]]];

        $response = $this->sendJson('POST', "/api/v1/contents/$id/revisions", ['title' => 'T', 'document' => $document], ['If-Match' => '"0"']);

        $this->assertProblem($response, 'POST', '/api/v1/contents/{id}/revisions', 422, 'content.validation.failed');
        self::assertNotSame([], self::errorLines($response));
    }

    #[Test]
    public function domainRulesAreReportedWithTheirCodes(): void
    {
        $unknownType = $this->sendJson('POST', '/api/v1/contents', self::createBody(['type' => 'core/nope']));
        $badLocale = $this->sendJson('POST', '/api/v1/contents', self::createBody(['locale' => 'fr']));
        $badSlug = $this->sendJson('POST', '/api/v1/contents', self::createBody(['slug' => 'Bad Slug']));

        $this->assertProblem($unknownType, 'POST', '/api/v1/contents', 422, 'content.type.unknown');
        $this->assertProblem($badLocale, 'POST', '/api/v1/contents', 422, 'content.locale.not_allowed');
        $this->assertProblem($badSlug, 'POST', '/api/v1/contents', 422, 'content.slug.invalid');
        self::assertSame(['/type content.type.unknown'], self::errorLines($unknownType));
    }

    #[Test]
    public function aSlugCollisionIsAConflict(): void
    {
        $this->create(['slug' => 'dup']);

        $response = $this->sendJson('POST', '/api/v1/contents', self::createBody(['slug' => 'dup']));

        $this->assertProblem($response, 'POST', '/api/v1/contents', 409, 'content.slug.conflict');
    }

    // ----------------------------------------------------- transport errors

    #[Test]
    public function aWrongMediaTypeIsRejected(): void
    {
        $id = self::idOf($this->create(['slug' => 'mt']));
        $body = json_encode(self::createBody(), JSON_THROW_ON_ERROR);

        $create = $this->send('POST', '/api/v1/contents', $body, ['Content-Type' => 'text/plain']);
        $none = $this->send('POST', '/api/v1/contents', $body);
        $revise = $this->send('POST', "/api/v1/contents/$id/revisions", $body, ['Content-Type' => 'application/xml', 'If-Match' => '"1"']);

        $this->assertProblem($create, 'POST', '/api/v1/contents', 415, 'http.unsupported_media_type');
        $this->assertProblem($none, 'POST', '/api/v1/contents', 415, 'http.unsupported_media_type');
        $this->assertProblem($revise, 'POST', '/api/v1/contents/{id}/revisions', 415, 'http.unsupported_media_type');
        $ok = $this->send('POST', '/api/v1/contents', $body, ['Content-Type' => 'Application/JSON; charset=utf-8']);
        self::assertSame(201, $ok->getStatusCode());
    }

    #[Test]
    public function badJsonIsABadRequest(): void
    {
        $headers = ['Content-Type' => 'application/json'];

        foreach (['{not json', '', '{"type":"a","type":"b"}', "{\"title\":\"\xff\"}"] as $body) {
            $this->assertProblem($this->send('POST', '/api/v1/contents', $body, $headers), 'POST', '/api/v1/contents', 400, 'http.bad_request', declared: false);
        }
    }

    #[Test]
    public function badPagingParametersAreABadRequest(): void
    {
        foreach (['limit=0', 'limit=101', 'limit=abc', 'limit=-1', 'cursor=***', 'cursor=bm90LWEtdXVpZA'] as $query) {
            $this->assertProblem($this->send('GET', '/api/v1/contents?' . $query), 'GET', '/api/v1/contents', 400, $query[0] === 'l' ? 'content.pagination.invalid_limit' : 'content.pagination.invalid_cursor', declared: false);
        }
        $id = self::idOf($this->create(['slug' => 'pg']));
        $this->assertProblem($this->send('GET', "/api/v1/contents/$id/revisions?limit=0"), 'GET', '/api/v1/contents/{id}/revisions', 400, 'content.pagination.invalid_limit', declared: false);
    }

    #[Test]
    public function aBadFilterIsUnprocessable(): void
    {
        $this->assertProblem($this->send('GET', '/api/v1/contents?translationGroup=nope'), 'GET', '/api/v1/contents', 422, 'content.validation.failed');
        $this->assertProblem($this->send('GET', '/api/v1/contents?locale=%20%20'), 'GET', '/api/v1/contents', 422, 'content.locale.invalid');
    }

    #[Test]
    public function aMethodThatIsNotRoutedIsNotAllowed(): void
    {
        $response = $this->send('PUT', '/api/v1/contents');

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('http.method_not_allowed', self::data($response)['code']);
        self::assertStringContainsString('POST', $response->getHeaderLine('Allow'));
    }

    #[Test]
    public function problemMessagesAreLocalized(): void
    {
        $missing = 'a5e26a9e-9f5c-7c3a-8f26-0123456789ab';

        $response = $this->send('GET', "/api/v1/contents/$missing", null, ['Accept-Language' => 'it']);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('content.item.not_found', self::data($response)['code']);
        self::assertSame('it', $response->getHeaderLine('Content-Language'));
        self::assertNotSame('', self::data($response)['title']);
    }

    // ------------------------------------------------------ publishing (ADR-027)

    #[Test]
    public function publishUnpublishAndPreviewFollowTheContract(): void
    {
        $id = self::idOf($this->create());
        self::assertSame('draft', ContentKit::at(self::data($this->send('GET', "/api/v1/contents/$id")), 'item', 'state'));

        $published = $this->send('POST', "/api/v1/contents/$id/publish", null, ['If-Match' => '"0"']);
        self::assertSame(200, $published->getStatusCode(), (string) $published->getBody());
        $this->contract->assertDocumented('POST', '/api/v1/contents/{id}/publish', $published);
        self::assertSame('"1"', $published->getHeaderLine('ETag'));
        self::assertSame('published', ContentKit::at(self::data($published), 'item', 'state'));
        self::assertNotNull(ContentKit::at(self::data($published), 'item', 'publishedAt'));

        $revised = $this->sendJson('POST', "/api/v1/contents/$id/revisions", ['title' => 'Two', 'document' => self::document('Two')], ['If-Match' => '"1"']);
        self::assertSame(201, $revised->getStatusCode(), (string) $revised->getBody());
        self::assertSame('published_with_changes', ContentKit::at(self::data($this->send('GET', "/api/v1/contents/$id")), 'item', 'state'));

        $older = $this->sendJson('POST', "/api/v1/contents/$id/publish", ['revision' => 1], ['If-Match' => '"2"']);
        self::assertSame(200, $older->getStatusCode(), (string) $older->getBody());
        $this->contract->assertDocumented('POST', '/api/v1/contents/{id}/publish', $older);

        $preview = $this->send('GET', "/api/v1/contents/$id/preview?revision=1");
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $this->contract->assertDocumented('GET', '/api/v1/contents/{id}/preview', $preview);
        self::assertSame('private, no-store', $preview->getHeaderLine('Cache-Control'));
        self::assertSame('published', ContentKit::at(self::data($preview), 'revision', 'kind'));

        $unpublished = $this->send('POST', "/api/v1/contents/$id/unpublish", null, ['If-Match' => '"3"']);
        self::assertSame(200, $unpublished->getStatusCode(), (string) $unpublished->getBody());
        $this->contract->assertDocumented('POST', '/api/v1/contents/{id}/unpublish', $unpublished);
        self::assertSame('draft', ContentKit::at(self::data($unpublished), 'item', 'state'));
    }

    #[Test]
    public function publishNeedsAnIfMatchHeaderAndTheCurrentVersion(): void
    {
        $id = self::idOf($this->create());

        $this->assertProblem($this->send('POST', "/api/v1/contents/$id/publish"), 'POST', '/api/v1/contents/{id}/publish', 428, 'http.precondition_required');
        $this->assertProblem($this->send('POST', "/api/v1/contents/$id/publish", null, ['If-Match' => '"9"']), 'POST', '/api/v1/contents/{id}/publish', 412, 'content.item.stale');
        $this->assertProblem($this->send('POST', "/api/v1/contents/$id/unpublish"), 'POST', '/api/v1/contents/{id}/unpublish', 428, 'http.precondition_required');
    }

    #[Test]
    public function publishRefusesAnUnknownRevisionAndUnpublishRefusesADraft(): void
    {
        $id = self::idOf($this->create());

        $this->assertProblem($this->sendJson('POST', "/api/v1/contents/$id/publish", ['revision' => 5], ['If-Match' => '"0"']), 'POST', '/api/v1/contents/{id}/publish', 422, 'content.publish.invalid_revision');
        $this->assertProblem($this->send('POST', "/api/v1/contents/$id/unpublish", null, ['If-Match' => '"0"']), 'POST', '/api/v1/contents/{id}/unpublish', 409, 'content.publish.not_published');
    }
}
