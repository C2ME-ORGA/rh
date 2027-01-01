<?php

$specPath = $argv[1] ?? null;
$server = null;

try {
    if (! is_string($specPath) || ! is_file($specPath)) {
        throw new RuntimeException('Spécification SMTP absente.');
    }

    $spec = json_decode((string) file_get_contents($specPath), true, 32, JSON_THROW_ON_ERROR);

    if (
        ! is_array($spec)
        || ! is_string($spec['host'] ?? null)
        || ! is_int($spec['port'] ?? null)
        || ! is_string($spec['mode'] ?? null)
        || ! is_string($spec['log_path'] ?? null)
        || ! is_array($spec['options'] ?? null)
    ) {
        throw new RuntimeException('Spécification SMTP invalide.');
    }

    $host = $spec['host'];
    $port = $spec['port'];
    $mode = $spec['mode'];
    $options = $spec['options'];
    $logPath = $spec['log_path'];
    $server = stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);

    if (! is_resource($server)) {
        throw new RuntimeException('Écoute SMTP impossible.');
    }

    while (true) {
        $client = @stream_socket_accept($server, 30);

        if (! is_resource($client)) {
            continue;
        }

        stream_set_timeout($client, 10);
        @fwrite($client, "220 programmable-smtp.test ESMTP ready\r\n");

        $from = null;
        $recipients = [];
        $inData = false;
        $messageData = '';
        $closeConnection = false;

        while (! $closeConnection && is_resource($client)) {
            $line = fgets($client);

            if ($line === false) {
                break;
            }

            $trimmed = rtrim($line, "\r\n");

            if ($inData) {
                if ($trimmed === '.') {
                    $message = parseMessage($messageData, $from, $recipients);
                    $modeOptions = $options;

                    if ($mode === 'accept_then_disconnect') {
                        $relayHost = $modeOptions['relay_host'] ?? null;
                        $relayPort = $modeOptions['relay_port'] ?? null;

                        if (is_string($relayHost) && $relayHost !== '' && is_int($relayPort) && $relayPort > 0) {
                            relayMessage($relayHost, $relayPort, $messageData, $from, $recipients);
                            $message['relayed_to_mailpit'] = true;
                        }

                        appendMessage($logPath, $message);
                        $closeConnection = true;

                        break;
                    }

                    if ($mode === 'timeout_after_accept') {
                        appendMessage($logPath, $message);
                        $delay = max(0, (int) ($modeOptions['delay_ms'] ?? 500));
                        usleep($delay * 1000);
                        $closeConnection = true;

                        break;
                    }

                    $delay = max(0, (int) ($modeOptions['final_delay_ms'] ?? 0));

                    if ($mode === 'accept' || $mode === 'slow_accept') {
                        appendMessage($logPath, $message);

                        if ($delay > 0) {
                            usleep($delay * 1000);
                        }

                        @fwrite($client, "250 2.0.0 Ok: queued\r\n");
                        $inData = false;
                        $messageData = '';

                        continue;
                    }

                    @fwrite($client, "554 5.5.1 Unexpected mode\r\n");
                    $closeConnection = true;

                    break;
                }

                $messageData .= ($trimmed !== '' && $trimmed[0] === '.' ? substr($trimmed, 1) : $trimmed)."\r\n";

                continue;
            }

            $upper = strtoupper($trimmed);

            if (str_starts_with($upper, 'EHLO') || str_starts_with($upper, 'HELO')) {
                @fwrite($client, "250-programmable-smtp.test\r\n250 OK\r\n");

                continue;
            }

            if (str_starts_with($upper, 'MAIL FROM:')) {
                $from = $trimmed;
                @fwrite($client, "250 2.1.0 Ok\r\n");

                continue;
            }

            if (str_starts_with($upper, 'RCPT TO:')) {
                if (in_array($mode, ['temporary', 'permanent'], true) && ($options['fail_stage'] ?? 'rcpt') === 'rcpt') {
                    $code = max(400, min(599, (int) ($options['code'] ?? ($mode === 'temporary' ? 451 : 550))));
                    @fwrite($client, sprintf("%d %s Synthetic SMTP failure\r\n", $code, $code >= 500 ? '5.0.0' : '4.0.0'));

                    continue;
                }

                $recipients[] = $trimmed;
                @fwrite($client, "250 2.1.5 Ok\r\n");

                continue;
            }

            if ($upper === 'DATA') {
                if (in_array($mode, ['temporary', 'permanent'], true) && ($options['fail_stage'] ?? 'rcpt') === 'data') {
                    $code = max(400, min(599, (int) ($options['code'] ?? ($mode === 'temporary' ? 451 : 550))));
                    @fwrite($client, sprintf("%d %s Synthetic SMTP failure\r\n", $code, $code >= 500 ? '5.0.0' : '4.0.0'));

                    continue;
                }

                if ($mode === 'timeout') {
                    $delay = max(0, (int) ($options['delay_ms'] ?? 2000));
                    usleep($delay * 1000);
                    $closeConnection = true;

                    break;
                }

                if ($mode === 'disconnect_during_data') {
                    @fwrite($client, "354 End data with <CR><LF>.<CR><LF>\r\n");
                    stream_set_timeout($client, 1);
                    @fgets($client);
                    $closeConnection = true;

                    break;
                }

                @fwrite($client, "354 End data with <CR><LF>.<CR><LF>\r\n");
                $inData = true;
                $messageData = '';

                continue;
            }

            if ($upper === 'QUIT') {
                @fwrite($client, "221 2.0.0 Bye\r\n");
                $closeConnection = true;

                break;
            }

            if ($upper === 'RSET') {
                $from = null;
                $recipients = [];
                $inData = false;
                $messageData = '';
                @fwrite($client, "250 2.0.0 Ok\r\n");

                continue;
            }

            if ($upper === 'NOOP') {
                @fwrite($client, "250 2.0.0 Ok\r\n");

                continue;
            }

            @fwrite($client, "250 2.0.0 Ok\r\n");
        }

        @fclose($client);
    }
} catch (Throwable) {
    if (is_resource($server)) {
        @fclose($server);
    }

    exit(1);
}

/**
 * @param  list<string>  $recipients
 * @return array<string, mixed>
 */
function parseMessage(string $raw, ?string $from, array $recipients): array
{
    $headerBlock = strstr($raw, "\r\n\r\n", true);
    $headers = [];

    if (is_string($headerBlock)) {
        $unfolded = preg_replace('/\r\n[ \t]+/', ' ', $headerBlock) ?? $headerBlock;

        foreach (explode("\r\n", $unfolded) as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $key = strtolower(trim($name));
            $value = trim($value);

            if ($key !== '' && $value !== '') {
                $headers[$key] = $value;
            }
        }
    }

    $subject = $headers['subject'] ?? null;

    if (is_string($subject) && function_exists('iconv_mime_decode')) {
        $decoded = @iconv_mime_decode($subject, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        if (is_string($decoded)) {
            $subject = $decoded;
        }
    }

    return [
        'from' => $from,
        'recipients' => $recipients,
        'message_id' => $headers['message-id'] ?? null,
        'subject' => $subject,
        'size' => strlen($raw),
        'received_at' => gmdate('c'),
    ];
}

/**
 * @param  list<string>  $recipients
 */
function relayMessage(string $host, int $port, string $messageData, ?string $from, array $recipients): void
{
    if (! is_string($from) || $from === '' || $recipients === []) {
        throw new RuntimeException('Message SMTP incomplet pour le relais Mailpit.');
    }

    $remote = stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5);

    if (! is_resource($remote)) {
        throw new RuntimeException('Relais SMTP Mailpit impossible.');
    }

    stream_set_timeout($remote, 5);

    try {
        readSmtpReply($remote, 220);
        writeSmtpCommand($remote, "EHLO relay.test\r\n", 250);
        writeSmtpCommand($remote, $from."\r\n", 250);

        foreach ($recipients as $recipient) {
            writeSmtpCommand($remote, $recipient."\r\n", 250);
        }

        writeSmtpCommand($remote, "DATA\r\n", 354);
        $normalized = rtrim(str_replace("\r\n", "\n", $messageData), "\n");
        $lines = explode("\n", $normalized);
        $payload = '';

        foreach ($lines as $line) {
            $payload .= ($line !== '' && $line[0] === '.' ? '.'.$line : $line)."\r\n";
        }

        @fwrite($remote, $payload.".\r\n");
        readSmtpReply($remote, 250);
        @fwrite($remote, "QUIT\r\n");
    } finally {
        @fclose($remote);
    }
}

/**
 * @param  resource  $stream
 */
function readSmtpReply($stream, int $expectedCode): void
{
    while (true) {
        $line = fgets($stream);

        if ($line === false) {
            throw new RuntimeException('Réponse SMTP distante absente.');
        }

        $code = (int) substr($line, 0, 3);
        $continues = strlen($line) > 3 && $line[3] === '-';

        if ($code !== $expectedCode) {
            throw new RuntimeException('Réponse SMTP distante inattendue.');
        }

        if (! $continues) {
            return;
        }
    }
}

/**
 * @param  resource  $stream
 */
function writeSmtpCommand($stream, string $command, int $expectedCode): void
{
    if (@fwrite($stream, $command) === false) {
        throw new RuntimeException('Écriture SMTP distante impossible.');
    }

    readSmtpReply($stream, $expectedCode);
}

/**
 * @param  array<string, mixed>  $message
 */
function appendMessage(string $logPath, array $message): void
{
    $encoded = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if (file_put_contents($logPath, $encoded.PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Écriture du journal SMTP impossible.');
    }
}
