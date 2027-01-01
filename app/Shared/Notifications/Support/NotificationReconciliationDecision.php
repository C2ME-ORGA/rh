<?php

namespace App\Shared\Notifications\Support;

enum NotificationReconciliationDecision: string
{
    case Unresolved = 'unresolved';
    case ConfirmedSucceeded = 'confirmed_succeeded';
    case ConfirmedNotSentRetry = 'confirmed_not_sent_retry';
    case ConfirmedNotSentTerminal = 'confirmed_not_sent_terminal';
    case KeepUncertain = 'keep_uncertain';
}
