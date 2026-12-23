<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /**
     * Certains producteurs Audit exigent une transaction racine sans
     * transaction externe. RefreshDatabase ouvre une transaction de test :
     * ce helper la referme avant de préparer les données du test.
     */
    protected function rollBackOpenDatabaseTransactions(): void
    {
        $connection = DB::connection();

        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }
}
