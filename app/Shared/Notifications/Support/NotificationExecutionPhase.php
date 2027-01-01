<?php

namespace App\Shared\Notifications\Support;

enum NotificationExecutionPhase: string
{
    case BeforeExecution = 'before_execution';
    case DuringChannelExecution = 'during_channel_execution';
    case AfterExecutionPersistence = 'after_execution_persistence';
}
