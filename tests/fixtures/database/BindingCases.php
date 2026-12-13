<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Database;

use ChartaVacua\Database\DatabaseErrorCode;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\Uuid;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TestDatabase.php';

/**
 * Typed named binding and round trips on a real engine. Concrete classes name the engine.
 */
abstract class BindingCases extends TestCase
{
    private static ?TestDatabase $db = null;

    private static ?PdoConnection $c = null;

    abstract protected static function dsnVariable(): string;

    public static function setUpBeforeClass(): void
    {
        self::$db = TestDatabase::create(static::dsnVariable());
        self::$c = new PdoConnection(self::$db->settings());
        self::$c->execute('CREATE TABLE bind_all (id bigint PRIMARY KEY, flag boolean, label text, ratio double precision, ref uuid, amount numeric(12,2), note text)');
    }

    public static function tearDownAfterClass(): void
    {
        self::$c = null;
        self::$db?->drop();
        self::$db = null;
    }

    private static function c(): PdoConnection
    {
        return self::$c ?? throw new \LogicException('No connection.');
    }

    #[Test]
    public function everyParameterTypeRoundTrips(): void
    {
        $uuid = Uuid::generate();
        $c = self::c();

        $affected = $c->execute(
            'INSERT INTO bind_all (id, flag, label, ratio, ref, amount, note) VALUES (:id, :flag, :label, :ratio, :ref, :amount, :note)',
            ['id' => 9007199254740993, 'flag' => true, 'label' => "Zażółć gęślą jaźń \u{1F600} 'quoted' \"dq\"; DROP TABLE bind_all; --", 'ratio' => 0.1, 'ref' => $uuid, 'amount' => '12345.67', 'note' => null],
        );
        $row = $c->fetchOne('SELECT * FROM bind_all WHERE id = :id', [':id' => 9007199254740993]);

        self::assertSame(1, $affected);
        self::assertNotNull($row);
        self::assertSame(9007199254740993, $row['id']);
        self::assertTrue($row['flag']);
        self::assertSame("Zażółć gęślą jaźń \u{1F600} 'quoted' \"dq\"; DROP TABLE bind_all; --", $row['label']);
        self::assertSame(0.1, $row['ratio']);
        self::assertSame($uuid->toString(), $row['ref']);
        self::assertSame('12345.67', $row['amount']);
        self::assertNull($row['note']);
    }

    #[Test]
    public function falseAndZeroAreNotNull(): void
    {
        $c = self::c();
        $c->execute('INSERT INTO bind_all (id, flag, label, ratio) VALUES (:id, :flag, :label, :ratio)', ['id' => 2, 'flag' => false, 'label' => '', 'ratio' => 0.0]);

        $row = $c->fetchOne('SELECT flag, label, ratio FROM bind_all WHERE id = :id', ['id' => 2]);

        self::assertSame(['flag' => false, 'label' => '', 'ratio' => 0.0], $row);
    }

    #[Test]
    public function nullBindsToAnUuidColumnAndAUuidFindsItsRow(): void
    {
        $c = self::c();
        $uuid = Uuid::generate();
        $c->execute('INSERT INTO bind_all (id, ref) VALUES (:id, :ref)', ['id' => 3, 'ref' => $uuid]);
        $c->execute('INSERT INTO bind_all (id, ref) VALUES (:id, :ref)', ['id' => 4, 'ref' => null]);

        $found = $c->fetchAll('SELECT id FROM bind_all WHERE ref = :ref', ['ref' => $uuid]);
        $nulls = $c->fetchAll('SELECT id FROM bind_all WHERE id = 4 AND ref IS NULL');

        self::assertSame([['id' => 3]], $found);
        self::assertSame([['id' => 4]], $nulls);
    }

    #[Test]
    public function nonFiniteFloatsAreBoundAsText(): void
    {
        $row = self::c()->fetchOne('SELECT CAST(:n AS double precision) AS n, CAST(:i AS double precision) AS i', ['n' => NAN, 'i' => -INF]);

        self::assertNotNull($row);
        self::assertIsFloat($row['n']);
        self::assertNan($row['n']);
        self::assertSame(-INF, $row['i']);
    }

    #[Test]
    public function integersComeBackAsIntegersNotStrings(): void
    {
        $row = self::c()->fetchOne('SELECT 7 AS a, 7::bigint AS b, true AS c, 1.5::double precision AS d');

        self::assertSame(['a' => 7, 'b' => 7, 'c' => true, 'd' => 1.5], $row);
    }

    #[Test]
    public function fetchAllReturnsAListAndFetchOneNullForNoRow(): void
    {
        $c = self::c();

        self::assertSame([], $c->fetchAll('SELECT id FROM bind_all WHERE id = :id', ['id' => -1]));
        self::assertNull($c->fetchOne('SELECT id FROM bind_all WHERE id = :id', ['id' => -1]));
        self::assertSame([['n' => 1], ['n' => 2]], $c->fetchAll('SELECT n FROM generate_series(1, 2) AS n ORDER BY n'));
    }

    #[Test]
    public function executeReturnsTheAffectedRowCount(): void
    {
        $c = self::c();
        $c->execute('INSERT INTO bind_all (id, label) VALUES (10, :l), (11, :l), (12, :l)', ['l' => 'bulk']);

        self::assertSame(3, $c->execute('UPDATE bind_all SET note = :n WHERE label = :l', ['n' => 'x', 'l' => 'bulk']));
        self::assertSame(0, $c->execute('UPDATE bind_all SET note = :n WHERE label = :l', ['n' => 'x', 'l' => 'no such label']));
    }

    #[Test]
    public function aStringNeverActsAsSql(): void
    {
        $c = self::c();
        $c->execute('INSERT INTO bind_all (id, label) VALUES (20, :l)', ['l' => 'a']);

        $rows = $c->fetchAll('SELECT id FROM bind_all WHERE label = :l', ['l' => "a' OR '1'='1"]);

        self::assertSame([], $rows);
    }

    #[Test]
    public function anUnsupportedParameterTypeIsRejectedBeforeAnyQuery(): void
    {
        try {
            /** @var array<string, scalar|null> $params a runtime type error that the signature cannot express */
            $params = unserialize(serialize(['p' => new \stdClass()]));
            self::c()->fetchOne('SELECT :p::text', $params);
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::InvalidParameter, $e->errorCode);
        }
    }

    #[Test]
    public function aBadParameterNameIsRejected(): void
    {
        try {
            self::c()->fetchOne('SELECT 1', ['bad name' => 1]);
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::InvalidParameter, $e->errorCode);
        }
    }
}
