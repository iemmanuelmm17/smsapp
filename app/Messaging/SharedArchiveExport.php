<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;

/** Fixture-only export experiment. Not routed, not an authorization for future downloads. */
final class SharedArchiveExport
{
    private const MAX_OUTPUT_BYTES = 12_582_912;
    private readonly SharedArchiveReader $reader;

    public function __construct(PDO $pdo)
    {
        $this->reader = new SharedArchiveReader($pdo);
    }

    /**
     * Access is checked when the snapshot is taken. No attachment bytes or links
     * are emitted. Timestamps are stored values, not necessarily UTC or provider
     * chronology. No file is written to the application or system temp folder.
     * @return array{bytes:string,filename:string,content_type:string}
     */
    public function export(int $actorId, int $conversationId, string $format): array
    {
        if (!in_array($format, ['text', 'csv'], true)) {
            throw new HttpException(422, 'invalid_export_format', 'Choose text or CSV for the conversation export.');
        }
        $snapshot = $this->reader->conversationSnapshot($actorId, $conversationId);
        $bytes = $format === 'text' ? $this->text($snapshot) : $this->csv($snapshot);
        return [
            'bytes' => $bytes,
            'filename' => 'shared-conversation-' . $conversationId . ($format === 'text' ? '.txt' : '.csv'),
            'content_type' => $format === 'text' ? 'text/plain; charset=utf-8' : 'text/csv; charset=utf-8',
        ];
    }

    /** @param array<string,mixed> $snapshot */
    private function text(array $snapshot): string
    {
        $conversation = $snapshot['conversation'];
        $output = '';
        $this->append($output, "Shared conversation snapshot\r\nStored timestamps; timezone and provider ordering are not established.\r\n");
        $this->append($output, 'Conversation ID: ' . (int) $conversation['conversation_id'] . "\r\n");
        foreach (['provider_session_id', 'ns_domain', 'remote', 'smsani', 'session_name', 'participants'] as $field) {
            // JSON quoting keeps control characters in metadata from forging headers.
            $value = json_encode((string) $conversation[$field], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $this->append($output, $field . ': ' . $value . "\r\n");
        }
        $this->append($output, "Attachments and attachment links are not included.\r\n\r\n");
        foreach ($snapshot['messages'] as $message) {
            foreach (['occurred_at', 'direction', 'type', 'status', 'from_num', 'to_num', 'media_type'] as $field) {
                $value = json_encode((string) $message[$field], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                $this->append($output, $field . ': ' . $value . "\r\n");
            }
            $this->append($output, 'media_size: ' . (int) $message['media_size'] . "\r\n");
            // JSON framing also preserves embedded newlines and arbitrary bytes safely.
            $text = json_encode((string) $message['text'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $this->append($output, 'text: ' . $text . "\r\n\r\n");
        }
        return $output;
    }

    /** @param array<string,mixed> $snapshot */
    private function csv(array $snapshot): string
    {
        $stream = fopen('php://memory', 'w+b');
        if (!is_resource($stream)) {
            throw new HttpException(500, 'conversation_export_failed', 'The conversation export could not be generated.');
        }
        try {
            $this->csvRow($stream, ['stored_timestamp', 'direction', 'type', 'status', 'from', 'to', 'text', 'media_type', 'media_size_bytes']);
            foreach ($snapshot['messages'] as $message) {
                $this->csvRow($stream, [
                    (string) $message['occurred_at'], (string) $message['direction'], (string) $message['type'],
                    (string) $message['status'], (string) $message['from_num'], (string) $message['to_num'],
                    (string) $message['text'], (string) $message['media_type'], (string) $message['media_size'],
                ]);
            }
            rewind($stream);
            $bytes = stream_get_contents($stream);
            if (!is_string($bytes)) {
                throw new HttpException(500, 'conversation_export_failed', 'The conversation export could not be generated.');
            }
            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream @param list<string> $values */
    private function csvRow($stream, array $values): void
    {
        // Defuse common spreadsheet formulas, including leading controls and BOMs.
        foreach ($values as &$value) {
            if (preg_match('//u', $value) !== 1) {
                throw new HttpException(422, 'conversation_export_invalid_text', 'This conversation contains text that cannot be exported as UTF-8 CSV.');
            }
            if (preg_match('/^(?:[\x00-\x20]|\x{FEFF}|\x{200B})*[=+\-@]|^[\x00-\x1F]/u', $value) === 1) {
                $value = "'" . $value;
            }
        }
        unset($value);
        if (fputcsv($stream, $values, ',', '"', '', "\r\n") === false) {
            throw new HttpException(500, 'conversation_export_failed', 'The conversation export could not be generated.');
        }
        $size = ftell($stream);
        if (!is_int($size) || $size > self::MAX_OUTPUT_BYTES) {
            throw new HttpException(413, 'conversation_export_too_large', 'This conversation exceeds the export size limit.');
        }
    }

    private function append(string &$output, string $part): void
    {
        if (strlen($output) + strlen($part) > self::MAX_OUTPUT_BYTES) {
            throw new HttpException(413, 'conversation_export_too_large', 'This conversation exceeds the export size limit.');
        }
        $output .= $part;
    }
}
