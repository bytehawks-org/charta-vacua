<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\IcuArguments;
use ChartaVacua\I18n\MalformedIcuPattern;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(IcuArguments::class)]
#[CoversClass(MalformedIcuPattern::class)]
final class IcuArgumentsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function patterns(): iterable
    {
        yield 'no arguments' => ['Hello world.', []];
        yield 'empty' => ['', []];
        yield 'simple' => ['Component {id} enabled.', ['id']];
        yield 'multiple sorted' => ['{b} and {a} and {c}', ['a', 'b', 'c']];
        yield 'repeated' => ['{a} {a} {a}', ['a']];
        yield 'spaces' => ['{ id }', ['id']];
        yield 'unicode name' => ['{città}', ['città']];
        yield 'typed number' => ['{n, number}', ['n']];
        yield 'typed date style' => ['{d, date, short}', ['d']];
        yield 'custom number style' => ["{n, number, #,##0.00}", ['n']];
        yield 'quoted style' => ["{d, date, yyyy 'at' HH}", ['d']];
        yield 'plural' => ['{count, plural, one {# item} other {# items}}', ['count']];
        yield 'plural nested' => ['{count, plural, =0 {No items for {user}.} one {# item of {user}} other {# items of {user}}}', ['count', 'user']];
        yield 'plural offset' => ['{n, plural, offset:1 =0 {none} one {{who} and one other} other {{who} and # others}}', ['n', 'who']];
        yield 'select' => ['{gender, select, male {He} female {She} other {{name}}}', ['gender', 'name']];
        yield 'selectordinal' => ['{pos, selectordinal, one {#st} two {#nd} few {#rd} other {#th}}', ['pos']];
        yield 'select in plural' => ['{n, plural, one {{g, select, a {{x}} other {y}}} other {z}}', ['g', 'n', 'x']];
        yield 'quoted braces' => ["It''s '{literal}' and {real}", ['real']];
        yield 'quoted open brace only' => ["'{' {a}", ['a']];
        yield 'apostrophe in text' => ["l'utente {name}", ['name']];
        yield 'double apostrophe' => ["don''t {x}", ['x']];
        yield 'apostrophe before arg' => ["l'{name}", []];
        yield 'quote inside quote with doubled apostrophe' => ["'{a''b}' {c}", ['c']];
        yield 'hash outside plural' => ['# {a}', ['a']];
        yield 'hash in plural is not an argument' => ['{n, plural, other {# and {m}}}', ['m', 'n']];
        yield 'quoted hash in plural hides braces' => ["{n, plural, other {'#{x}' {y}}}", ['n', 'y']];
        yield 'numbered' => ['{0} {1} {0}', ['0', '1']];
        yield 'top level closing brace is literal' => ['a } b {x}', ['x']];
        yield 'unterminated quote runs to end' => ["'{ {a}", []];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('patterns')]
    public function extractsNames(string $pattern, array $expected): void
    {
        self::assertSame($expected, IcuArguments::names($pattern));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'unclosed' => ['{a'];
        yield 'unclosed after comma' => ['{a,'];
        yield 'empty name' => ['{}'];
        yield 'bad name' => ['{a-b}'];
        yield 'missing type' => ['{a, }'];
        yield 'unknown type' => ['{a, foo}'];
        yield 'choice unsupported' => ['{a, choice, 0#none|1#one}'];
        yield 'plural without list' => ['{a, plural}'];
        yield 'selector without message' => ['{a, plural, one}'];
        yield 'unclosed sub-message' => ['{a, plural, one {x'];
        yield 'unclosed selector list' => ['{a, select, other {x}'];
        yield 'brace in style' => ['{a, number, {x}}'];
        yield 'garbage after name' => ['{a b}'];
        yield 'invalid utf8' => ["{a}\xFF"];
    }

    #[Test]
    #[DataProvider('malformed')]
    public function rejectsMalformed(string $pattern): void
    {
        $this->expectException(MalformedIcuPattern::class);
        IcuArguments::names($pattern);
    }

    #[Test]
    public function errorDoesNotLeakThePattern(): void
    {
        try {
            IcuArguments::names('secret {a');
            self::fail('Expected an exception.');
        } catch (MalformedIcuPattern $e) {
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertSame('i18n.pattern.malformed', $e->errorCode()->value);
        }
    }

    #[Test]
    public function limitsNesting(): void
    {
        self::assertSame(['a', 'n'], IcuArguments::names(self::nested(15, '{a}')));
        $this->expectException(MalformedIcuPattern::class);
        IcuArguments::names(self::nested(40, '{a}'));
    }

    private static function nested(int $depth, string $leaf): string
    {
        return str_repeat('{n, plural, other {', $depth) . $leaf . str_repeat('}}', $depth);
    }
}
