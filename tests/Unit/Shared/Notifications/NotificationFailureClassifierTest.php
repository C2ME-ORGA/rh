<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Exceptions\NotificationRecipientUnavailableException;
use App\Shared\Notifications\Services\NotificationFailureClassifier;
use App\Shared\Notifications\Support\NotificationExecutionPhase;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use App\Shared\Notifications\Support\NotificationProcessingException;
use Illuminate\Database\DeadlockException;
use Illuminate\Queue\TimeoutExceededException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

class NotificationFailureClassifierTest extends TestCase
{
    private function classifier(): NotificationFailureClassifier
    {
        return new NotificationFailureClassifier;
    }

    public function test_structured_smtp_4xx_is_temporary_without_leaking_raw_message(): void
    {
        $classification = $this->classifier()->classify(
            new UnexpectedResponseException('smtp-secret-421', 421),
            NotificationExecutionPhase::DuringChannelExecution,
        );

        $this->assertSame(NotificationFailureCategory::Temporary, $classification->category);
        $this->assertSame('smtp_temporary_421', $classification->code);
        $this->assertTrue($classification->retryable);
        $this->assertStringNotContainsString('smtp-secret', $classification->message);
    }

    public function test_structured_smtp_5xx_is_definitive(): void
    {
        $classification = $this->classifier()->classify(
            new UnexpectedResponseException('smtp-secret-550', 550),
            NotificationExecutionPhase::DuringChannelExecution,
        );

        $this->assertSame(NotificationFailureCategory::Definitive, $classification->category);
        $this->assertSame('smtp_permanent_550', $classification->code);
        $this->assertFalse($classification->retryable);
        $this->assertStringNotContainsString('smtp-secret', $classification->message);
    }

    public function test_ambiguous_smtp_response_and_generic_transport_are_uncertain(): void
    {
        foreach ([
            new UnexpectedResponseException('ambig-secret', 0),
            new TransportException('transport-secret timeout'),
        ] as $exception) {
            $classification = $this->classifier()->classify(
                $exception,
                NotificationExecutionPhase::DuringChannelExecution,
            );

            $this->assertSame(NotificationFailureCategory::Uncertain, $classification->category);
            $this->assertFalse($classification->retryable);
            $this->assertStringNotContainsString('secret', $classification->message);
        }
    }

    public function test_internal_exceptions_keep_safe_retryability_by_phase(): void
    {
        $processing = NotificationProcessingException::persistenceUnavailable();
        $before = $this->classifier()->classify($processing, NotificationExecutionPhase::BeforeExecution);

        $this->assertSame(NotificationFailureCategory::Internal, $before->category);
        $this->assertTrue($before->retryable);
        $this->assertSame('persistence_unavailable', $before->code);

        $invalid = $this->classifier()->classify(
            NotificationProcessingException::payloadInvalid(),
            NotificationExecutionPhase::BeforeExecution,
        );
        $this->assertFalse($invalid->retryable);
        $this->assertSame('payload_invalid', $invalid->code);

        $deadlockBefore = $this->classifier()->classify(
            new DeadlockException('deadlock-secret'),
            NotificationExecutionPhase::BeforeExecution,
        );
        $deadlockDuring = $this->classifier()->classify(
            new DeadlockException('deadlock-secret'),
            NotificationExecutionPhase::DuringChannelExecution,
        );

        $this->assertSame(NotificationFailureCategory::Internal, $deadlockBefore->category);
        $this->assertTrue($deadlockBefore->retryable);
        $this->assertSame(NotificationFailureCategory::Internal, $deadlockDuring->category);
        $this->assertFalse($deadlockDuring->retryable);
        $this->assertStringNotContainsString('deadlock-secret', $deadlockBefore->message);
    }

    public function test_definitive_recipient_and_unknown_errors_are_safely_classified(): void
    {
        $recipient = $this->classifier()->classify(
            new NotificationRecipientUnavailableException('recipient-secret@example.test'),
            NotificationExecutionPhase::BeforeExecution,
        );
        $this->assertSame(NotificationFailureCategory::Definitive, $recipient->category);
        $this->assertSame('recipient_unavailable', $recipient->code);
        $this->assertStringNotContainsString('recipient-secret', $recipient->message);

        $timeout = $this->classifier()->classify(
            new TimeoutExceededException('timeout-secret'),
            NotificationExecutionPhase::DuringChannelExecution,
        );
        $this->assertSame(NotificationFailureCategory::Uncertain, $timeout->category);
        $this->assertSame('worker_timeout', $timeout->code);
        $this->assertStringNotContainsString('timeout-secret', $timeout->message);

        $unknown = $this->classifier()->classify(
            new RuntimeException('unknown-secret'),
            NotificationExecutionPhase::DuringChannelExecution,
        );
        $this->assertSame(NotificationFailureCategory::Uncertain, $unknown->category);
        $this->assertSame('unknown_delivery_error', $unknown->code);
        $this->assertStringNotContainsString('unknown-secret', $unknown->message);
    }
}
