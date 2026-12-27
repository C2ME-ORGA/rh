<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Http\Middleware\AssignAuditCorrelationId;
use App\Shared\Audit\Support\AuditContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AuditCorrelationHttpTest extends TestCase
{
    public function test_two_successive_http_requests_never_share_correlation_context(): void
    {
        Route::get('/_audit/correlation', function (Request $request) {
            return response()->json([
                'attribute' => $request->attributes->get(AssignAuditCorrelationId::REQUEST_ATTRIBUTE),
                'context' => app(AuditContext::class)->current(),
            ]);
        });

        $context = $this->app->make(AuditContext::class);
        $context->clear();

        $first = $this->get('/_audit/correlation')->assertOk()->json();
        $this->assertIsString($first['attribute']);
        $this->assertTrue(Str::isUuid($first['attribute']));
        $this->assertSame($first['attribute'], $first['context']);
        $this->assertNull($context->current());

        $second = $this->get('/_audit/correlation')->assertOk()->json();
        $this->assertIsString($second['attribute']);
        $this->assertTrue(Str::isUuid($second['attribute']));
        $this->assertSame($second['attribute'], $second['context']);
        $this->assertNotSame($first['attribute'], $second['attribute']);
        $this->assertNull($context->current());
    }

    public function test_correlation_context_is_cleared_when_request_throws_an_exception(): void
    {
        $captured = null;

        Route::get('/_audit/correlation-exception', function (Request $request) use (&$captured): never {
            $captured = [
                'attribute' => $request->attributes->get(AssignAuditCorrelationId::REQUEST_ATTRIBUTE),
                'context' => app(AuditContext::class)->current(),
            ];

            throw new RuntimeException('Simulated request failure');
        });

        Route::get('/_audit/correlation-after-exception', function (Request $request) {
            return response()->json([
                'attribute' => $request->attributes->get(AssignAuditCorrelationId::REQUEST_ATTRIBUTE),
                'context' => app(AuditContext::class)->current(),
            ]);
        });

        $context = $this->app->make(AuditContext::class);
        $context->clear();

        $response = $this->get('/_audit/correlation-exception');
        $this->assertSame(500, $response->getStatusCode());

        $this->assertIsArray($captured);
        $this->assertIsString($captured['attribute']);
        $this->assertTrue(Str::isUuid($captured['attribute']));
        $this->assertSame($captured['attribute'], $captured['context']);
        $this->assertNull($context->current());

        $next = $this->get('/_audit/correlation-after-exception')->assertOk()->json();
        $this->assertIsString($next['attribute']);
        $this->assertTrue(Str::isUuid($next['attribute']));
        $this->assertSame($next['attribute'], $next['context']);
        $this->assertNotSame($captured['attribute'], $next['attribute']);
        $this->assertNull($context->current());
    }
}
