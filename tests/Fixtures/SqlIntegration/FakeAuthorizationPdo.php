<?php

namespace Tests\Fixtures\SqlIntegration;

use Closure;
use PDO;
use PDOStatement;

final class FakeAuthorizationPdo extends PDO
{
    /**
     * @var list<string>
     */
    public array $executed = [];

    /**
     * @param  Closure(string): mixed  $queryHandler
     * @param  (Closure(string): (int|false))|null  $execHandler
     */
    public function __construct(
        private readonly Closure $queryHandler,
        private readonly ?Closure $execHandler = null,
    ) {}

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : null;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return new FakeAuthorizationStatement(($this->queryHandler)($query));
    }

    public function exec(string $statement): int|false
    {
        $this->executed[] = $statement;

        return $this->execHandler !== null ? ($this->execHandler)($statement) : 0;
    }
}
