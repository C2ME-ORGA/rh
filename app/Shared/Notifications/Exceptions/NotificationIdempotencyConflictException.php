<?php

namespace App\Shared\Notifications\Exceptions;

use RuntimeException;

final class NotificationIdempotencyConflictException extends RuntimeException {}
