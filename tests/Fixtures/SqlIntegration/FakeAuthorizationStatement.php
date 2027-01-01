<?php

namespace Tests\Fixtures\SqlIntegration;

use PDO;
use PDOStatement;

final class FakeAuthorizationStatement extends PDOStatement
{
    public function __construct(
        private readonly mixed $result,
    ) {}

    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0,
    ): mixed {
        return $this->result;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->result;
    }
}
