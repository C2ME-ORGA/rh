<?php

namespace App\Shared\Audit\Http\Middleware;

use App\Shared\Audit\Support\AuditContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AssignAuditCorrelationId
{
    public const string REQUEST_ATTRIBUTE = 'audit_correlation_id';

    public function __construct(
        private readonly AuditContext $context,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Always generated server-side: client-supplied correlation identifiers
        // are never trusted.
        $correlationId = $this->context->startNew();

        $request->attributes->set(self::REQUEST_ATTRIBUTE, $correlationId);

        try {
            return $next($request);
        } finally {
            // The correlation context must never leak to the next request or
            // survive a request that ends with an exception.
            $this->context->clear();
        }
    }
}
