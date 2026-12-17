<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Models\sRedirect;

/**
 * Check redirect sorting with real query builders and no database connection.
 *
 * Each connection throws if SQL is executed. The DB facade is restored after
 * every scope invocation so other unit tests keep their original dependency state.
 *
 * @since 1.4.0
 */
class RedirectSortingTest extends TestCase
{
    private const DRIVERS = ['pgsql', 'mysql', 'mariadb', 'sqlite', 'sqlsrv'];

    /**
     * Preserve every supported table field and case-insensitive sort direction.
     *
     * @param string $driver Database branch to compile without opening a connection.
     * @param string $column Allowed manager sort key.
     * @param string $direction Direction received from the caller.
     * @param string $expectedDirection Expected normalized SQL keyword.
     * @since 1.4.0
     */
    #[DataProvider('allowedSorts')]
    public function testAllowedFieldsKeepTheirNaturalOrdering(
        string $driver,
        string $column,
        string $direction,
        string $expectedDirection
    ): void {
        $query = $this->sortedQuery($driver, $column, $direction);
        $order = $query->getQuery()->orders[0];

        $this->assertSame([], $query->getBindings());
        if ($driver === 'sqlsrv') {
            $this->assertSame(['column' => $column, 'direction' => strtolower($expectedDirection)], $order);
            return;
        }

        $this->assertSame('Raw', $order['type']);
        $this->assertStringContainsString('CAST(' . $column . ' AS ', $order['sql']);
        $this->assertSame(2, substr_count($order['sql'], ' ' . $expectedDirection));
        $function = match ($driver) {
            'pgsql' => 'regexp_match(',
            'mysql', 'mariadb' => 'REGEXP_SUBSTR(',
            'sqlite' => 'regexp_instr(',
        };
        $this->assertStringContainsString($function, $order['sql']);
    }

    /**
     * Supply the manager's fields across all raw SQL branches and the fallback.
     *
     * @return iterable<string, array{string, string, string, string}>
     * @since 1.4.0
     */
    public static function allowedSorts(): iterable
    {
        foreach (self::DRIVERS as $driver) {
            foreach (['old_url', 'new_url', 'type', 'site_key'] as $column) {
                foreach (['asc' => 'ASC', 'desc' => 'DESC', 'DeSc' => 'DESC'] as $input => $expected) {
                    yield "$driver/$column/$input" => [$driver, $column, $input, $expected];
                }
            }
        }
    }

    /**
     * Unknown identifiers and malformed request values must compile as old_url.
     *
     * @param string $driver Database branch to compile.
     * @param mixed $column Untrusted field that must never enter the SQL expression.
     * @since 1.4.0
     */
    #[DataProvider('rejectedFields')]
    public function testUnlistedFieldsUseTheDefaultColumn(string $driver, mixed $column): void
    {
        $expected = $this->sortedQuery($driver, 'old_url', 'desc');
        $actual = $this->sortedQuery($driver, $column, 'desc');

        $this->assertSame($expected->toSql(), $actual->toSql());
        $this->assertSame([], $actual->getBindings());
    }

    /**
     * Include real but unlisted columns, SQL-like text, and non-string b inputs.
     *
     * @return iterable<string, array{string, mixed}>
     * @since 1.4.0
     */
    public static function rejectedFields(): iterable
    {
        $fields = [
            'unlisted id' => 'id',
            'unlisted timestamp' => 'created_at',
            'qualified column' => 's_redirects.old_url',
            'uppercase' => 'OLD_URL',
            'leading space' => ' old_url',
            'trailing space' => 'old_url ',
            'quoted identifier' => '"old_url"',
            'direction suffix' => 'old_url DESC',
            'column list' => 'old_url, new_url',
            'expression' => 'length(old_url)',
            'comment syntax' => 'old_url) /* marker */',
            'null byte' => "old_url\0",
            'empty string' => '',
            'array' => ['old_url'],
            'nested array' => [['old_url']],
            'null' => null,
            'integer' => 0,
            'float' => 1.5,
            'boolean' => true,
            'object' => new \stdClass(),
        ];

        foreach (self::DRIVERS as $driver) {
            foreach ($fields as $name => $column) {
                yield "$driver/$name" => [$driver, $column];
            }
        }
    }

    /**
     * Malformed d inputs must never add another SQL keyword or raise a type error.
     *
     * @param string $driver Database branch to compile.
     * @param mixed $direction Untrusted direction to normalize to ASC.
     * @since 1.4.0
     */
    #[DataProvider('rejectedDirections')]
    public function testUnknownDirectionsUseAscendingOrder(string $driver, mixed $direction): void
    {
        $expected = $this->sortedQuery($driver, 'new_url', 'asc');
        $actual = $this->sortedQuery($driver, 'new_url', $direction);

        $this->assertSame($expected->toSql(), $actual->toSql());
        $this->assertSame([], $actual->getBindings());
    }

    /**
     * Exercise empty, SQL-like, and non-string direction values on every branch.
     *
     * @return iterable<string, array{string, mixed}>
     * @since 1.4.0
     */
    public static function rejectedDirections(): iterable
    {
        $directions = [
            'empty string' => '',
            'unknown direction' => 'sideways',
            'space suffix' => 'desc ',
            'column suffix' => 'desc, old_url',
            'comment syntax' => 'desc /* marker */',
            'array' => ['desc'],
            'null' => null,
            'integer' => 1,
            'boolean' => false,
            'object' => new \stdClass(),
        ];

        foreach (self::DRIVERS as $driver) {
            foreach ($directions as $name => $direction) {
                yield "$driver/$name" => [$driver, $direction];
            }
        }
    }

    /**
     * Invoke the model scope without a CMS application, PDO, or query execution.
     *
     * @param string $driver Driver reported by the test connection.
     * @param mixed $column Sort field supplied to the production scope.
     * @param mixed $direction Sort direction supplied to the production scope.
     * @return Builder<sRedirect> Query whose SQL may be inspected but never executed.
     * @since 1.4.0
     */
    private function sortedQuery(string $driver, mixed $column, mixed $direction): Builder
    {
        $connection = new Connection(
            static fn () => throw new LogicException('Sorting unit tests must not open a database connection.'),
            '',
            '',
            ['driver' => $driver]
        );
        $query = new Builder($connection->query()->from('s_redirects'));
        $previous = DB::getFacadeRoot();
        DB::swap($connection);

        try {
            $result = (new sRedirect())->scopeOrderByNatural($query, $column, $direction);
            $this->assertSame($query, $result);

            return $query;
        } finally {
            DB::swap($previous);
        }
    }
}
