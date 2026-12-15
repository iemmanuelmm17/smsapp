<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use PDO;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Messaging\WebhookEventProcessor;
use SmsApp\Support\HttpException;

final class WebhookController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly WebhookEventProcessor $processor
    ) {
    }

    public function receive(Request $request, array $params): Response
    {
        $secret = (string) ($params['secret'] ?? '');
        if (preg_match('/^[a-f0-9]{64}$/D', $secret) !== 1) {
            throw new HttpException(404, 'not_found', 'The requested endpoint was not found.');
        }
        $secretHash = hash('sha256', $secret);
        $statement = $this->pdo->prepare(
            'SELECT * FROM ns_subscriptions WHERE callback_secret_hash = :secret_hash LIMIT 1'
        );
        $statement->execute([':secret_hash' => $secretHash]);
        $subscription = $statement->fetch();
        $correlationId = $request->header('x-correlation-id');
        if (!is_array($subscription)
            || (int) ($subscription['owner_user_id'] ?? 0) < 1
            || !in_array((string) ($subscription['model'] ?? ''), ['message', 'messagesession'], true)
            || !is_string($correlationId)
            || strlen($correlationId) > 255
            || !hash_equals((string) $subscription['external_id'], $correlationId)) {
            throw new HttpException(404, 'not_found', 'The requested endpoint was not found.');
        }

        $expired = (string) ($subscription['status'] ?? '') === 'expired';
        $expiresAt = $subscription['expires_at'] ?? null;
        if (!$expired && is_string($expiresAt) && $expiresAt !== '') {
            try {
                $expired = (new DateTimeImmutable($expiresAt, new DateTimeZone('UTC')))->getTimestamp() < time();
            } catch (\Throwable) {
                $expired = true;
            }
        }
        if ($expired) {
            if ((string) ($subscription['status'] ?? '') !== 'expired') {
                $expire = $this->pdo->prepare(
                    'UPDATE ns_subscriptions SET status = \'expired\', remote_status = \'expired\', updated_at = :updated_at WHERE id = :id'
                );
                $expire->execute([':updated_at' => gmdate('Y-m-d\\TH:i:s\\Z'), ':id' => (int) $subscription['id']]);
            }
            throw new HttpException(404, 'not_found', 'The requested endpoint was not found.');
        }

        if ($request->bodyTooLarge || strlen($request->rawBody) > 1_048_576) {
            throw new HttpException(413, 'payload_too_large', 'The webhook payload is too large.');
        }
        $contentType = strtolower(trim(explode(';', (string) $request->header('content-type'), 2)[0]));
        if ($contentType !== 'application/json') {
            throw new HttpException(415, 'unsupported_media_type', 'A JSON webhook payload is required.');
        }
        try {
            $events = json_decode($request->rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(400, 'invalid_payload', 'The webhook payload could not be accepted.');
        }
        if (!is_array($events) || !array_is_list($events) || count($events) > 100) {
            throw new HttpException(400, 'invalid_payload', 'The webhook payload could not be accepted.');
        }
        foreach ($events as $event) {
            if (!is_array($event) || $event === [] || array_is_list($event)) {
                throw new HttpException(400, 'invalid_payload', 'The webhook payload could not be accepted.');
            }
        }

        $this->processor->enqueueBatch($subscription, $events);
        $this->processor->processPending((int) $subscription['owner_user_id'], 100);
        return Response::json(['ok' => true], 202);
    }
}
