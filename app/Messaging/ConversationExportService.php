<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;

/** Owner-scoped conversation snapshots and bounded text/CSV/PDF/ZIP exports. */
final class ConversationExportService
{
    private const MAX_MESSAGES = 5000;
    private const MAX_TEXT_BYTES = 5_242_880;
    private const MAX_ZIP_CONVERSATIONS = 20;
    private const MAX_ZIP_INPUT_BYTES = 15_728_640;
    private const MAX_ZIP_OUTPUT_BYTES = 20_971_520;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{session:array<string,mixed>,participants:list<string>,title:string,messages:list<array<string,mixed>>} */
    public function conversation(int $ownerId, string $sessionId): array
    {
        if ($ownerId < 1 || $sessionId === '' || strlen($sessionId) > 255) {
            throw new HttpException(404, 'conversation_not_found', 'The conversation could not be found.');
        }
        // Read assignment, session and content in one snapshot. Existing
        // routes remain owner-scoped; this does not enable sharing. A snapshot
        // cannot be recalled after it has left the database.
        return $this->inReadSnapshot(function () use ($ownerId, $sessionId): array {
            $grant = (new SharedConversationAccess($this->pdo))->resolve($ownerId, $ownerId, $sessionId);
            $session = $grant === null ? null : $this->findSession($ownerId, $sessionId);
            if ($session === null) {
                throw new HttpException(404, 'conversation_not_found', 'The conversation could not be found.');
            }
            $messages = $this->messages($ownerId, $sessionId, null, self::MAX_MESSAGES + 1);
            if (count($messages) > self::MAX_MESSAGES) {
                throw new HttpException(413, 'conversation_export_too_large', 'This conversation is too large to export in one file. Use a smaller conversation or export fewer messages.');
            }
            $this->guardTextSize($messages);
            return $this->snapshot($session, $messages);
        });
    }

    /** Notification snapshot anchored to the inbound message plus at most six earlier messages. */
    public function notificationSnapshot(int $ownerId, int $messageId): ?array
    {
        if ($ownerId < 1 || $messageId < 1) {
            return null;
        }
        $anchorQuery = $this->pdo->prepare(
            "SELECT id, owner_user_id, session_id, occurred_at
             FROM messages WHERE id = :message_id AND owner_user_id = :owner_id
               AND direction = 'inbound' AND deleted_at IS NULL LIMIT 1"
        );
        $anchorQuery->execute([':message_id' => $messageId, ':owner_id' => $ownerId]);
        $anchor = $anchorQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($anchor)) {
            return null;
        }
        $sessionId = (string) $anchor['session_id'];
        $session = $this->findSession($ownerId, $sessionId);
        if ($session === null) {
            return null;
        }
        $messages = $this->messages($ownerId, $sessionId, [
            'occurred_at' => (string) $anchor['occurred_at'],
            'id' => (int) $anchor['id'],
        ], 7);
        return $this->snapshot($session, $messages);
    }

    /** @param array<string,mixed> $snapshot */
    public function text(array $snapshot, string $publicUrl = ''): string
    {
        $session = $snapshot['session'];
        $title = (string) $snapshot['title'];
        $lines = [
            $title,
            'Conversation: ' . (int) $session['id'],
            'Domain: ' . (string) $session['ns_domain'],
            'Participants: ' . (($snapshot['participants'] ?? []) === [] ? 'Not recorded' : implode(', ', $snapshot['participants'])),
            'Exported at (UTC): ' . gmdate('Y-m-d\\TH:i:s\\Z'),
            str_repeat('-', 72),
        ];
        foreach ($snapshot['messages'] as $message) {
            $lines[] = (string) $message['occurred_at'] . ' · ' . strtoupper((string) $message['direction'])
                . ' · ' . strtoupper((string) $message['type']) . ' · ' . (string) $message['status'];
            $lines[] = 'From: ' . $this->safeText((string) $message['from_num']) . '    To: ' . $this->safeText((string) $message['to_num']);
            $lines[] = (string) ($message['text'] !== '' ? $message['text'] : '[No text content]');
            if ((string) $message['media_type'] !== '') {
                $lines[] = 'Media: ' . (string) $message['media_type'] . ' (' . (int) $message['media_size'] . ' bytes)';
            }
            foreach ($message['media_files'] as $media) {
                $lines[] = 'Secure attachment: ' . $this->mediaUrl($publicUrl, (int) $media['id']);
            }
            $lines[] = '';
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    /** @param array<string,mixed> $snapshot */
    public function csv(array $snapshot, string $publicUrl = ''): string
    {
        $stream = fopen('php://temp', 'w+b');
        if (!is_resource($stream)) {
            throw new HttpException(500, 'conversation_export_failed', 'The conversation export could not be generated.');
        }
        fputcsv($stream, ['conversation', 'participants', 'timestamp_utc', 'direction', 'type', 'status', 'from', 'to', 'text', 'media_type', 'media_size_bytes', 'secure_media_links'], ',', '"', '\\');
        $sessionName = (string) $snapshot['title'];
        $participants = implode('; ', $snapshot['participants']);
        foreach ($snapshot['messages'] as $message) {
            $links = [];
            foreach ($message['media_files'] as $media) {
                $links[] = $this->mediaUrl($publicUrl, (int) $media['id']);
            }
            $row = [
                $sessionName,
                $participants,
                (string) $message['occurred_at'],
                (string) $message['direction'],
                (string) $message['type'],
                (string) $message['status'],
                (string) $message['from_num'],
                (string) $message['to_num'],
                (string) $message['text'],
                (string) $message['media_type'],
                (string) $message['media_size'],
                implode(' ', $links),
            ];
            fputcsv($stream, array_map(fn (string $value): string => $this->safeCsvCell($value), $row), ',', '"', '\\');
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        if (!is_string($content)) {
            throw new HttpException(500, 'conversation_export_failed', 'The conversation export could not be generated.');
        }
        return $content;
    }

    /** @param array<string,mixed> $snapshot */
    public function pdf(array $snapshot, string $publicUrl = ''): string
    {
        $lines = [
            (string) $snapshot['title'],
            'Conversation ' . (int) $snapshot['session']['id'] . ' · ' . (string) $snapshot['session']['ns_domain'],
            'Participants: ' . (($snapshot['participants'] ?? []) === [] ? 'Not recorded' : implode(', ', $snapshot['participants'])),
            'Exported at (UTC): ' . gmdate('Y-m-d\\TH:i:s\\Z'),
            str_repeat('-', 74),
        ];
        foreach ($snapshot['messages'] as $message) {
            $lines[] = (string) $message['occurred_at'] . ' | ' . strtoupper((string) $message['direction'])
                . ' | ' . strtoupper((string) $message['type']) . ' | ' . (string) $message['status'];
            $lines[] = 'From: ' . (string) $message['from_num'] . '    To: ' . (string) $message['to_num'];
            $lines[] = (string) ($message['text'] !== '' ? $message['text'] : '[No text content]');
            if ((string) $message['media_type'] !== '') {
                $lines[] = 'Media: ' . (string) $message['media_type'] . ' (' . (int) $message['media_size'] . ' bytes)';
            }
            foreach ($message['media_files'] as $media) {
                $lines[] = 'Secure attachment: ' . $this->mediaUrl($publicUrl, (int) $media['id']);
            }
            $lines[] = '';
        }
        return $this->buildPdf($lines);
    }

    /** @param list<string> $sessionIds @return array{bytes:string,filename:string} */
    public function zip(int $ownerId, array $sessionIds, string $format, string $publicUrl = ''): array
    {
        if (!in_array($format, ['text', 'csv', 'pdf'], true)) {
            throw new HttpException(422, 'invalid_export_format', 'Choose text, CSV, or PDF for the bulk download.');
        }
        $normalized = [];
        foreach ($sessionIds as $sessionId) {
            if (!is_string($sessionId) || $sessionId === '' || strlen($sessionId) > 255) {
                throw new HttpException(422, 'invalid_conversation_selection', 'Choose valid conversations to export.');
            }
            $normalized[$sessionId] = true;
        }
        $ids = array_keys($normalized);
        if ($ids === [] || count($ids) > self::MAX_ZIP_CONVERSATIONS) {
            throw new HttpException(422, 'conversation_export_selection_limit', 'Select between 1 and 20 conversations for one ZIP download.');
        }

        return $this->inReadSnapshot(function () use ($ownerId, $ids, $format, $publicUrl): array {
            $entries = [];
            $inputBytes = 0;
            $extension = $format === 'text' ? 'txt' : $format;
            foreach ($ids as $sessionId) {
                $snapshot = $this->conversation($ownerId, $sessionId);
                $bytes = match ($format) {
                    'text' => $this->text($snapshot, $publicUrl),
                    'csv' => $this->csv($snapshot, $publicUrl),
                    'pdf' => $this->pdf($snapshot, $publicUrl),
                };
                $inputBytes += strlen($bytes);
                if ($inputBytes > self::MAX_ZIP_INPUT_BYTES) {
                    throw new HttpException(413, 'conversation_zip_too_large', 'The selected conversations exceed the bulk export size limit. Download fewer conversations.');
                }
                $entryName = 'conversation-' . (int) $snapshot['session']['id'] . '.' . $extension;
                $entries[] = ['name' => $entryName, 'bytes' => $bytes];
            }
            $zip = $this->buildZip($entries);
            if (strlen($zip) > self::MAX_ZIP_OUTPUT_BYTES) {
                throw new HttpException(413, 'conversation_zip_too_large', 'The bulk export exceeds the download size limit. Download fewer conversations.');
            }
            return ['bytes' => $zip, 'filename' => 'conversations-' . gmdate('Ymd-His') . '.zip'];
        });
    }

    /** Keep authorization and all selected data on the caller's snapshot. */
    private function inReadSnapshot(callable $action): mixed
    {
        $owns = !$this->pdo->inTransaction();
        if ($owns) $this->pdo->beginTransaction();
        try {
            $result = $action();
            if ($owns) $this->pdo->commit();
            return $result;
        } catch (\Throwable $exception) {
            if ($owns && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @return array<string,mixed>|null */
    private function findSession(int $ownerId, string $sessionId): ?array
    {
        $query = $this->pdo->prepare(
            'SELECT id, owner_user_id, ns_domain, session_id, remote, smsani, session_name, participants
             FROM sessions_cache WHERE owner_user_id = :owner_id AND session_id = :session_id
               AND local_deleted_at IS NULL AND remote_deleted_at IS NULL LIMIT 1'
        );
        $query->execute([':owner_id' => $ownerId, ':session_id' => $sessionId]);
        $session = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($session) ? $session : null;
    }

    /** @param array{occurred_at:string,id:int}|null $anchor @return list<array<string,mixed>> */
    private function messages(int $ownerId, string $sessionId, ?array $anchor, int $limit): array
    {
        $sql = "SELECT m.id, m.ns_message_id, m.direction, m.type, m.status, m.source, m.text,
                       m.from_num, m.to_num, m.media_type, m.media_size, m.occurred_at
                FROM messages m
                WHERE m.owner_user_id = :owner_id AND m.session_id = :session_id AND m.deleted_at IS NULL";
        $parameters = [':owner_id' => $ownerId, ':session_id' => $sessionId];
        if ($anchor !== null) {
            $sql .= ' AND (COALESCE(julianday(m.occurred_at), 0) < COALESCE(julianday(:anchor_time), 0) OR (COALESCE(julianday(m.occurred_at), 0) = COALESCE(julianday(:anchor_time_equal), 0) AND m.id <= :anchor_id))';
            $parameters[':anchor_time'] = $anchor['occurred_at'];
            $parameters[':anchor_time_equal'] = $anchor['occurred_at'];
            $parameters[':anchor_id'] = $anchor['id'];
        }
        $sql .= ' ORDER BY COALESCE(julianday(m.occurred_at), 0) DESC, m.id DESC LIMIT :limit';
        $query = $this->pdo->prepare($sql);
        foreach ($parameters as $key => $value) {
            $query->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->execute();
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $messages = [];
        $messageIndexes = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $messageId = (int) $row['id'];
            $messageIndexes[$messageId] = count($messages);
            $messages[] = [
                'id' => $messageId,
                'ns_message_id' => (string) $row['ns_message_id'],
                'direction' => (string) $row['direction'],
                'type' => (string) $row['type'],
                'status' => (string) $row['direction'] === 'inbound' ? 'received'
                    : ((string) $row['source'] === 'reconcile' && in_array(strtolower((string) $row['status']), ['unknown', 'queued', 'sending'], true) ? 'sent' : (string) $row['status']),
                'text' => (string) $row['text'],
                'from_num' => (string) $row['from_num'],
                'to_num' => (string) $row['to_num'],
                'media_type' => (string) $row['media_type'],
                'media_size' => (int) $row['media_size'],
                'occurred_at' => (string) $row['occurred_at'],
                'media_files' => [],
            ];
        }
        if ($messageIndexes !== []) {
            // The owner-scoped UNION binds each message ID twice; stay below SQLite's classic 999-parameter limit.
            foreach (array_chunk(array_keys($messageIndexes), 450) as $batch) {
                $placeholders = implode(',', array_fill(0, count($batch), '?'));
                $mediaQuery = $this->pdo->prepare(
                    'SELECT id, message_id, original_name, mime_type, compressed_size FROM (
                        SELECT media.id AS id, mm.message_id AS message_id, media.original_name AS original_name,
                               media.mime_type AS mime_type, media.compressed_size AS compressed_size
                        FROM message_media mm
                        JOIN messages linked_message ON linked_message.id = mm.message_id
                            AND linked_message.owner_user_id = mm.owner_user_id
                        JOIN media ON media.id = mm.media_id AND media.owner_user_id = mm.owner_user_id
                        WHERE mm.owner_user_id = ? AND mm.message_id IN (' . $placeholders . ')
                        UNION
                        SELECT media.id AS id, media.message_id AS message_id, media.original_name AS original_name,
                               media.mime_type AS mime_type, media.compressed_size AS compressed_size
                        FROM media
                        JOIN messages legacy_message ON legacy_message.id = media.message_id
                            AND legacy_message.owner_user_id = media.owner_user_id
                        WHERE media.owner_user_id = ? AND media.message_id IN (' . $placeholders . ')
                     ) ORDER BY message_id, id'
                );
                $mediaQuery->execute(array_merge([$ownerId], $batch, [$ownerId], $batch));
                foreach ($mediaQuery->fetchAll(PDO::FETCH_ASSOC) as $media) {
                    $index = $messageIndexes[(int) $media['message_id']] ?? null;
                    if ($index === null) {
                        continue;
                    }
                    $messages[$index]['media_files'][] = [
                        'id' => (int) $media['id'],
                        'original_name' => (string) $media['original_name'],
                        'mime_type' => (string) $media['mime_type'],
                        'size' => (int) ($media['compressed_size'] ?? 0),
                    ];
                }
            }
        }
        return array_reverse($messages);
    }

    /** @param list<array<string,mixed>> $messages */
    private function guardTextSize(array $messages): void
    {
        $bytes = 0;
        foreach ($messages as $message) {
            $bytes += strlen((string) $message['text']);
            if ($bytes > self::MAX_TEXT_BYTES) {
                throw new HttpException(413, 'conversation_export_too_large', 'This conversation exceeds the export size limit.');
            }
        }
    }

    /** @param array<string,mixed> $session @param list<array<string,mixed>> $messages @return array{session:array<string,mixed>,participants:list<string>,title:string,messages:list<array<string,mixed>>} */
    private function snapshot(array $session, array $messages): array
    {
        $title = trim((string) ($session['session_name'] ?? ''));
        if ($title === '') {
            $title = trim((string) ($session['remote'] ?? '')) ?: trim((string) ($session['smsani'] ?? ''));
        }
        if ($title === '') {
            $title = 'Conversation ' . (int) $session['id'];
        }
        return [
            'session' => $session,
            'participants' => $this->participants((string) ($session['participants'] ?? '')),
            'title' => substr($title, 0, 255),
            'messages' => $messages,
        ];
    }

    /** @return list<string> */
    private function participants(string $raw): array
    {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && array_is_list($decoded)) {
            $values = array_values(array_filter($decoded, static fn (mixed $value): bool => is_scalar($value)));
        } else {
            $values = preg_split('/[,;\r\n]+/', $raw) ?: [];
        }
        $participants = [];
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '' && strlen($value) <= 255 && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1) {
                $participants[$value] = true;
            }
            if (count($participants) >= 100) {
                break;
            }
        }
        return array_keys($participants);
    }

    private function mediaUrl(string $publicUrl, int $mediaId): string
    {
        if ($mediaId < 1 || $publicUrl === '') {
            return '[No secure link configured]';
        }
        return rtrim($publicUrl, '/') . '/app/media/' . $mediaId . '/download';
    }

    private function safeText(string $value): string
    {
        return str_replace(["\r", "\0"], ['', ''], $value);
    }

    private function safeCsvCell(string $value): string
    {
        if (preg_match('/^[\x00-\x20]*[=+\-@]/u', $value) === 1) {
            return "'" . $value;
        }
        return $value;
    }

    /** @param list<string> $lines */
    private function buildPdf(array $lines): string
    {
        $wrapped = [];
        foreach ($lines as $line) {
            $line = str_replace(["\r", "\0"], ['', ''], (string) $line);
            $converted = function_exists('iconv') ? @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $line) : false;
            if (!is_string($converted)) {
                $converted = preg_replace('/[^\x20-\x7E]/', '?', $line) ?? '';
            }
            foreach (explode("\n", wordwrap($converted, 100, "\n", true)) as $piece) {
                $wrapped[] = $piece;
            }
        }
        $pages = array_chunk($wrapped, 52);
        if ($pages === []) {
            $pages = [['']];
        }
        $objectCount = 3 + count($pages) * 2;
        $fontId = $objectCount;
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $pageIds = [];
        foreach ($pages as $index => $pageLines) {
            $pageId = 3 + $index * 2;
            $contentId = $pageId + 1;
            $pageIds[] = $pageId . ' 0 R';
            $stream = "BT\n/F1 9 Tf\n48 744 Td\n13 TL\n";
            foreach ($pageLines as $line) {
                $stream .= '(' . $this->pdfEscape($line) . ") Tj\nT*\n";
            }
            $stream .= "ET\n";
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792]'
                . ' /Resources << /Font << /F1 ' . $fontId . ' 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageIds) . '] /Count ' . count($pages) . ' >>';
        $objects[$fontId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n%SMSApp\n";
        $offsets = [0];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($id = 1; $id <= count($objects); $id++) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$id]) . "\n";
        }
        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF\n";
        return $pdf;
    }

    private function pdfEscape(string $value): string
    {
        $value = str_replace('\\', '\\\\', $value);
        return str_replace(['(', ')'], ['\\(', '\\)'], $value);
    }

    /** @param list<array{name:string,bytes:string}> $entries */
    private function buildZip(array $entries): string
    {
        $localRecords = '';
        $centralDirectory = '';
        $offset = 0;
        [$dosTime, $dosDate] = $this->dosTimestamp();
        foreach ($entries as $entry) {
            $name = $entry['name'];
            $bytes = $entry['bytes'];
            $compressed = function_exists('gzdeflate') ? @gzdeflate($bytes, 6) : false;
            $method = is_string($compressed) ? 8 : 0;
            if (!is_string($compressed)) {
                $compressed = $bytes;
            }
            $crc = crc32($bytes);
            $nameLength = strlen($name);
            $compressedLength = strlen($compressed);
            $uncompressedLength = strlen($bytes);
            $localOffset = $offset;
            $localHeader = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, $dosTime, $dosDate, $crc,
                $compressedLength, $uncompressedLength, $nameLength, 0) . $name;
            $localRecords .= $localHeader . $compressed;
            $offset += strlen($localHeader) + $compressedLength;
            $centralDirectory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, $dosTime, $dosDate, $crc,
                $compressedLength, $uncompressedLength, $nameLength, 0, 0, 0, 0, 0, $localOffset) . $name;
        }
        $entriesCount = count($entries);
        $centralOffset = strlen($localRecords);
        $end = pack('VvvvvVVv', 0x06054b50, 0, 0, $entriesCount, $entriesCount,
            strlen($centralDirectory), $centralOffset, 0);
        return $localRecords . $centralDirectory . $end;
    }

    /** @return array{0:int,1:int} */
    private function dosTimestamp(): array
    {
        $parts = getdate();
        $year = max(1980, min(2107, (int) $parts['year']));
        $time = (((int) $parts['hours']) << 11) | (((int) $parts['minutes']) << 5) | (int) floor(((int) $parts['seconds']) / 2);
        $date = (($year - 1980) << 9) | (((int) $parts['mon']) << 5) | (int) $parts['mday'];
        return [$time, $date];
    }
}
