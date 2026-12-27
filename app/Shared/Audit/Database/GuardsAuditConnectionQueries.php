<?php

namespace App\Shared\Audit\Database;

use App\Shared\Audit\Support\AuditTransactionContext;
use Closure;
use Illuminate\Container\Container;

/**
 * Comportement commun aux connexions Laravel gardées :
 * - remplace le query builder de base par AuditGuardedQueryBuilder ;
 * - interdit toute requête ou transaction sur une autre connexion pendant
 *   qu'une transaction Audit contrôlée est active ;
 * - interdit à l'opération métier de clôturer la transaction racine gérée
 *   par AuditTransactionManager.
 */
trait GuardsAuditConnectionQueries
{
    public function query()
    {
        return new AuditGuardedQueryBuilder(
            $this,
            $this->getQueryGrammar(),
            $this->getPostProcessor(),
        );
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    protected function run($query, $bindings, Closure $callback)
    {
        $this->auditTransactionContext()?->assertConnectionAllowed($this);

        return parent::run($query, $bindings, $callback);
    }

    public function beginTransaction()
    {
        $this->auditTransactionContext()?->assertConnectionAllowed($this);

        parent::beginTransaction();
    }

    public function commit()
    {
        $context = $this->auditTransactionContext();

        if ($context !== null) {
            $context->assertConnectionAllowed($this);
            $context->assertMayCloseRootTransaction($this);
        }

        parent::commit();
    }

    public function rollBack($toLevel = null)
    {
        $context = $this->auditTransactionContext();

        if ($context !== null) {
            $context->assertConnectionAllowed($this);
            $context->assertMayCloseRootTransaction($this);
        }

        parent::rollBack($toLevel);
    }

    private function auditTransactionContext(): ?AuditTransactionContext
    {
        $container = Container::getInstance();

        if (! $container->bound(AuditTransactionContext::class)) {
            return null;
        }

        return $container->make(AuditTransactionContext::class);
    }
}
