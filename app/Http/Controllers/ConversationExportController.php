<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use SmsApp\Config\SettingsRepository;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Messaging\ConversationExportService;
use SmsApp\Security\Auth;
use SmsApp\Support\HttpException;

final class ConversationExportController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly ConversationExportService $exports,
        private readonly SettingsRepository $settings
    ) {
    }

    public function one(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $sessionId = $request->query['session_id'] ?? '';
        $formatValue = $request->query['format'] ?? '';
        if (!is_string($sessionId) || strlen($sessionId) > 255 || !is_string($formatValue)) {
            throw new HttpException(404, 'conversation_not_found', 'The conversation could not be found.');
        }
        $format = $this->format($formatValue);
        $snapshot = $this->exports->conversation((int) $user['id'], $sessionId);
        return $this->download($this->render($snapshot, $format), $this->filename((int) $snapshot['session']['id'], $format), $format);
    }

    public function bulk(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $input = $request->form;
        $format = $this->format((string) ($input['format'] ?? ''));
        $sessionIds = $request->postList('session_ids', 20, 255);
        if ($sessionIds === []) {
            throw new HttpException(422, 'invalid_conversation_selection', 'Choose at least one conversation to export.');
        }
        $settings = $this->settings->all();
        $baseUrl = (string) ($settings['app']['public_url'] ?? '');
        $zip = $this->exports->zip((int) $user['id'], $sessionIds, $format, $baseUrl);
        return new Response(200, $zip['bytes'], [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="' . $zip['filename'] . '"',
            'Content-Length' => (string) strlen($zip['bytes']),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function format(string $format): string
    {
        if (!in_array($format, ['text', 'csv', 'pdf'], true)) {
            throw new HttpException(404, 'export_format_not_found', 'That conversation export format is not available.');
        }
        return $format;
    }

    /** @param array<string,mixed> $snapshot */
    private function render(array $snapshot, string $format): string
    {
        $settings = $this->settings->all();
        $publicUrl = (string) ($settings['app']['public_url'] ?? '');
        return match ($format) {
            'text' => $this->exports->text($snapshot, $publicUrl),
            'csv' => $this->exports->csv($snapshot, $publicUrl),
            'pdf' => $this->exports->pdf($snapshot, $publicUrl),
        };
    }

    private function filename(int $sessionId, string $format): string
    {
        $extension = $format === 'text' ? 'txt' : $format;
        return 'conversation-' . $sessionId . '.' . $extension;
    }

    private function download(string $bytes, string $filename, string $format): Response
    {
        $contentType = match ($format) {
            'text' => 'text/plain; charset=UTF-8',
            'csv' => 'text/csv; charset=UTF-8',
            'pdf' => 'application/pdf',
        };
        return new Response(200, $bytes, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
