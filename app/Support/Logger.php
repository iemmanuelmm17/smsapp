<?php
declare(strict_types=1);

namespace SmsApp\Support;

final class Logger
{
    public function __construct(private readonly string $logFile)
    {
        $directory = dirname($logFile);
        if (!is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }
    }

    /**
     * Log only structured metadata. Callers must never include credentials,
     * message bodies, uploaded content, or unredacted provider responses.
     */
    public function write(string $level, string $event, array $context = []): void
    {
        $allowed = [];
        foreach ($context as $key => $value) {
            if (!is_string($key) || preg_match('/(?:token|secret|password|body|message|payload|authorization|cookie)/i', $key)) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $allowed[$key] = $value;
            }
        }

        $record = [
            'timestamp' => gmdate('c'),
            'level' => strtoupper($level),
            'event' => substr($event, 0, 160),
            'context' => $allowed,
        ];
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($line)) {
            return;
        }
        @file_put_contents($this->logFile, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        @chmod($this->logFile, 0600);
    }

    public function info(string $event, array $context = []): void
    {
        $this->write('info', $event, $context);
    }

    public function warning(string $event, array $context = []): void
    {
        $this->write('warning', $event, $context);
    }

    public function error(string $event, array $context = []): void
    {
        $this->write('error', $event, $context);
    }
}
