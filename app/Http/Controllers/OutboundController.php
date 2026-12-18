<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use SmsApp\Database\AuditLog;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Messaging\AutoReplyRulesService;
use SmsApp\Messaging\MediaStorage;
use SmsApp\Messaging\MessageSyncService;
use SmsApp\Messaging\OutboundService;
use SmsApp\Messaging\OutboundWorker;
use SmsApp\Messaging\PhoneNumber;
use SmsApp\Messaging\ReplySenderSuggestion;
use SmsApp\NetSapiens\MessagingProviderInterface;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Support\Flash;
use SmsApp\Support\HttpException;
use Throwable;

final class OutboundController
{
    private readonly MediaStorage $media;
    private readonly OutboundService $outbound;
    private readonly OutboundWorker $outboundWorker;
    private readonly AutoReplyRulesService $autoReplyRules;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Auth $auth,
        private readonly View $view,
        private readonly string $appName,
        MessagingProviderInterface $provider,
        private readonly ?MessageSyncService $messageSync = null
    ) {
        $this->media = new MediaStorage($pdo);
        $this->outbound = new OutboundService($pdo, $this->media);
        $this->outboundWorker = new OutboundWorker($pdo, $provider, $this->media);
        $this->autoReplyRules = new AutoReplyRulesService($pdo, $this->outbound);
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $ownerId = (int) $user['id'];
        $activeView = $this->queryString($request, 'view', 24);
        $editRuleValue = $this->queryString($request, 'edit_rule', 12);
        if ($activeView === '' && $editRuleValue !== '') {
            $activeView = 'automation';
        }
        if (!in_array($activeView, ['compose', 'queue', 'consent', 'automation'], true)) {
            $activeView = 'compose';
        }
        $pageTitle = match ($activeView) {
            'queue' => 'Scheduled & queue',
            'consent' => 'Consent & compliance',
            'automation' => 'Automation & rules',
            default => 'Compose & campaigns',
        };
        $activeComposerMode = $this->queryString($request, 'mode', 16);
        if (!in_array($activeComposerMode, ['single', 'campaign'], true)) {
            $activeComposerMode = 'single';
        }
        $preferences = $this->outbound->preferences($ownerId);
        $autoReplyRules = $this->autoReplyRules->rules($ownerId);
        $editRuleId = filter_var($editRuleValue, FILTER_VALIDATE_INT);
        $editingRule = $editRuleId !== false && $editRuleId > 0
            ? $this->autoReplyRules->find($ownerId, (int) $editRuleId)
            : null;
        $sessionId = $this->queryString($request, 'session', 255);
        $composeContext = $sessionId !== '' ? $this->outbound->composeFromSession($ownerId, $sessionId) : null;
        $recipientText = '';
        if (is_array($composeContext)) {
            $recipientText = implode("\n", $composeContext['recipients']);
        } else {
            $recipientText = $this->queryString($request, 'to', 1000);
            $sessionId = '';
        }

        $senders = $this->outbound->senderNumbers($ownerId);
        $replySenderSuggestion = is_array($composeContext)
            ? ReplySenderSuggestion::forSession((string) $composeContext['cached_sms_number'], $senders)
            : null;
        $cachedReplyNumber = '';
        $rawReplyNumber = is_array($composeContext) ? (string) $composeContext['cached_sms_number'] : '';
        if ($rawReplyNumber !== '' && strlen($rawReplyNumber) <= 80) {
            try {
                $cachedReplyNumber = PhoneNumber::normalize($rawReplyNumber);
            } catch (HttpException) {
                // Do not present arbitrary provider data as a phone number.
            }
        }

        return $this->view->page('outbound', [
            'title' => $pageTitle,
            'activeView' => $activeView,
            'activeComposerMode' => $activeComposerMode,
            'appName' => $this->appName,
            'currentUser' => $user,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'senders' => $senders,
            'replySenderSuggestion' => $replySenderSuggestion,
            'cachedReplyNumber' => $cachedReplyNumber,
            'preferences' => $preferences,
            'scheduledMessages' => $this->outbound->scheduledMessages($ownerId),
            'campaigns' => $this->outbound->campaigns($ownerId),
            'recentConsents' => $this->outbound->recentConsents($ownerId),
            'autoReplyRules' => $autoReplyRules,
            'editingRule' => $editingRule,
            'timezones' => DateTimeZone::listIdentifiers(),
            'prefillSessionId' => $sessionId,
            'prefillRecipients' => $recipientText,
        ]);
    }

    public function queueMessage(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $ownerId = (int) $user['id'];
        $mediaRecord = null;
        try {
            $upload = $request->uploadedFile('attachment');
            if ($upload !== null) {
                $mediaRecord = $this->media->storeUploaded($ownerId, $upload);
            }
            $recipients = PhoneNumber::parseList($request->postString('recipients', '', 20_001), 100);
            $result = $this->outbound->createScheduledMessage(
                $ownerId,
                $request->postString('sms_number'),
                $recipients,
                $request->postString('body', '', 20_001),
                is_array($mediaRecord) ? (int) $mediaRecord['id'] : null,
                $request->postString('session_id') !== '' ? $request->postString('session_id') : null,
                $request->postString('scheduled_local'),
                $this->outbound->preferences($ownerId),
                $ownerId
            );
            $parts = is_array($result['parts'] ?? null) ? $result['parts'] : [$result];
            $partTypes = array_values(array_unique(array_map(
                static fn (array $part): string => strtoupper((string) ($part['message_type'] ?? 'sms')),
                $parts
            )));
            $messageDescription = count($parts) > 1 ? 'MMS image and text SMS' : (string) ($partTypes[0] ?? 'SMS');
            $scheduleTime = new DateTimeImmutable((string) $result['scheduled_at'], new DateTimeZone('UTC'));
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $sendImmediately = $scheduleTime <= $now;
            $outcomes = [];
            if ($sendImmediately) {
                foreach ($parts as $part) {
                    $outcomes[] = $this->outboundWorker->sendScheduledMessageImmediately(
                        $ownerId,
                        (int) $part['id']
                    );
                }
            }

            // A provider webhook can arrive after the redirect. Refresh only the
            // explicitly authorized reply session after an accepted send. A failed
            // pull must never turn an accepted send into a retry or failure.
            $replySession = $request->postString('session_id');
            if ($this->messageSync !== null && $request->postString('return_to_inbox', '', 8) === '1'
                && $replySession !== '' && count(array_filter($outcomes, static fn (array $outcome): bool => ($outcome['status'] ?? '') === 'sent')) > 0) {
                try {
                    $this->messageSync->loadOlderMessages($ownerId, $replySession, 1);
                } catch (Throwable) {
                    // The provider may not expose the new message yet; normal sync continues.
                }
            }

            $auditAction = $sendImmediately ? 'outbound.send_attempted' : 'outbound.scheduled';
            if ($sendImmediately && $outcomes !== []
                && count(array_filter($outcomes, static fn (array $outcome): bool => ($outcome['status'] ?? '') === 'sent')) === count($outcomes)) {
                $auditAction = 'outbound.sent';
            }
            $this->audit(
                $request,
                $user,
                $auditAction,
                'scheduled_message',
                (int) $result['id'],
                strtolower(implode('+', $partTypes))
            );

            if (!$sendImmediately) {
                Flash::put('success', sprintf(
                    '%s scheduled for %d recipient(s), at %s %s. Sender assignment, active opt-outs, and quiet hours are checked before delivery.',
                    $messageDescription,
                    (int) $result['recipient_count'],
                    $result['local_time'],
                    $result['timezone']
                ));
            } else {
                $sentCount = count(array_filter($outcomes, static fn (array $outcome): bool => ($outcome['status'] ?? '') === 'sent'));
                $uncertain = count(array_filter($outcomes, static fn (array $outcome): bool => ($outcome['error_code'] ?? null) === 'delivery_uncertain')) > 0;
                $failed = count(array_filter($outcomes, static fn (array $outcome): bool => in_array(($outcome['status'] ?? ''), ['failed', 'cancelled'], true)));
                $waiting = count($outcomes) - $sentCount - $failed;

                if ($sentCount === count($outcomes)) {
                    Flash::put('success', sprintf(
                        '%s sent immediately to %d recipient(s). Sender assignment and active opt-outs were checked before delivery.',
                        $messageDescription,
                        (int) $result['recipient_count']
                    ));
                } elseif ($uncertain) {
                    Flash::put('error', 'The provider response was uncertain for one or more message parts. Do not resend until you verify whether they were accepted; check the Outbound delivery list for each part.');
                } elseif ($failed > 0 && $sentCount > 0) {
                    Flash::put('error', 'Some message parts were accepted and others failed. Check the Outbound delivery list before retrying to avoid duplicates.');
                } elseif ($failed > 0) {
                    Flash::put('error', 'The message could not be sent. Review the Outbound delivery list for the delivery status before trying again.');
                } elseif ($waiting > 0) {
                    Flash::put('success', sprintf(
                        '%s is still scheduled or already being processed. Quiet hours and delivery safeguards remain in effect.',
                        $messageDescription
                    ));
                }
            }
        } catch (HttpException $exception) {
            if (is_array($mediaRecord)) {
                $this->media->removeIfUnattached($ownerId, (int) $mediaRecord['id']);
            }
            Flash::put('error', $exception->getMessage());
        } catch (Throwable $exception) {
            if (is_array($mediaRecord)) {
                $this->media->removeIfUnattached($ownerId, (int) $mediaRecord['id']);
            }
            throw $exception;
        }
        $returnUrl = $this->inboxReturnUrl($request, $ownerId);
        return Response::redirect($returnUrl ?? '/app/outbound?view=compose');
    }

    public function createCampaign(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $ownerId = (int) $user['id'];
        $mediaRecord = null;
        $created = false;
        try {
            $upload = $request->uploadedFile('attachment');
            if ($upload !== null) {
                $mediaRecord = $this->media->storeUploaded($ownerId, $upload);
            }
            $recipients = PhoneNumber::parseList($request->postString('recipients', '', 20_001), 500);
            $throttle = filter_var($request->postString('throttle_per_minute'), FILTER_VALIDATE_INT);
            if ($throttle === false) {
                throw new HttpException(422, 'invalid_campaign_throttle', 'Choose a per-minute throttle between 1 and 60 messages.');
            }
            $result = $this->outbound->createCampaign(
                $ownerId,
                $request->postString('name'),
                $request->postString('sms_number'),
                $recipients,
                $request->postString('body', '', 20_001),
                is_array($mediaRecord) ? (int) $mediaRecord['id'] : null,
                $request->postString('scheduled_local'),
                (int) $throttle,
                $request->postString('confirm_consent') === '1',
                $this->outbound->preferences($ownerId)
            );
            $this->audit($request, $user, 'campaign.created', 'campaign', (int) $result['id'], (string) $result['message_type']);
            Flash::put('success', sprintf(
                'Campaign queued for %d recipient(s), starting %s %s. Sender assignment and each recipient’s opt-out status are rechecked before sending.',
                (int) $result['recipient_count'],
                $result['local_time'],
                $result['timezone']
            ));
            $created = true;
        } catch (HttpException $exception) {
            if (is_array($mediaRecord)) {
                $this->media->removeIfUnattached($ownerId, (int) $mediaRecord['id']);
            }
            Flash::put('error', $exception->getMessage());
        } catch (Throwable $exception) {
            if (is_array($mediaRecord)) {
                $this->media->removeIfUnattached($ownerId, (int) $mediaRecord['id']);
            }
            throw $exception;
        }
        return Response::redirect($created
            ? '/app/outbound?view=queue'
            : '/app/outbound?view=compose&mode=campaign');
    }

    public function recordConsent(Request $request): Response
    {
        $user = $this->auth->requireUser();
        try {
            $this->outbound->recordConsent(
                (int) $user['id'],
                $request->postString('sms_number'),
                $request->postString('remote_number'),
                $request->postString('consent_status'),
                $request->postString('source'),
                $request->postString('consent_text'),
                $request->remoteAddress
            );
            $this->audit($request, $user, 'consent.recorded', 'consent', null, $request->postString('consent_status'));
            Flash::put('success', 'The recipient consent preference was recorded. Opt-out records block queued and future sends unless valid later opt-in evidence is recorded.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/outbound?view=consent');
    }

    public function savePreferences(Request $request): Response
    {
        $user = $this->auth->requireUser();
        try {
            $this->outbound->savePreferences(
                (int) $user['id'],
                $request->postString('quiet_hours_enabled') === '1',
                $request->postString('quiet_hours_start'),
                $request->postString('quiet_hours_end'),
                $request->postString('timezone')
            );
            $this->audit($request, $user, 'messaging.preferences_updated', 'messaging_preferences', null, 'quiet_hours');
            Flash::put('success', 'Quiet-hours preferences saved. Already queued messages will be deferred if they are due during quiet hours.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/outbound?view=automation');
    }

    public function saveAutoReply(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $windows = [];
        for ($day = 0; $day <= 6; $day++) {
            $windows[$day] = [
                'enabled' => $request->postString('day_' . $day . '_enabled') === '1',
                'start' => $request->postString('day_' . $day . '_start'),
                'end' => $request->postString('day_' . $day . '_end'),
            ];
        }
        try {
            $ruleId = $this->autoReplyRules->save((int) $user['id'], [
                'id' => $request->postString('id', '', 12),
                'name' => $request->postString('name', '', 512),
                'sms_number' => $request->postString('sms_number', '', 64),
                'priority' => $request->postString('priority', '', 12),
                'enabled' => $request->postString('enabled') === '1',
                'schedule_type' => $request->postString('schedule_type', '', 32),
                'starts_at' => $request->postString('starts_at', '', 32),
                'ends_at' => $request->postString('ends_at', '', 32),
                'timezone' => $request->postString('timezone', '', 128),
                'keywords' => $request->postString('keywords', '', 4_001),
                'message_text' => $request->postString('message_text', '', 20_001),
                'cooldown_hours' => $request->postString('cooldown_hours', '', 12),
                'windows' => $windows,
            ]);
            $this->audit($request, $user, 'auto_reply.saved', 'auto_reply', $ruleId, 'rule');
            Flash::put('success', 'Automatic reply rule saved. Matching inbound messages will be queued for the bounded worker; opted-out recipients remain blocked.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/outbound?view=automation#auto-replies');
    }

    public function deleteAutoReply(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $id = $this->localId($params);
        try {
            if ($id === null) {
                throw new HttpException(404, 'auto_reply_not_found', 'That automatic reply rule could not be found.');
            }
            $this->autoReplyRules->delete((int) $user['id'], $id);
            $this->audit($request, $user, 'auto_reply.deleted', 'auto_reply', $id, null);
            Flash::put('success', 'Automatic reply rule deleted and its queued replies cancelled.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/outbound?view=automation#auto-replies');
    }

    public function controlScheduled(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $id = $this->localId($params);
        try {
            if ($id === null) {
                throw new HttpException(404, 'scheduled_message_not_found', 'That queued message could not be found.');
            }
            $action = $request->postString('action');
            $this->outbound->controlScheduledMessage(
                (int) $user['id'],
                $id,
                $action,
                $request->postString('confirm_not_delivered') === '1'
            );
            $this->audit($request, $user, 'outbound.' . $action, 'scheduled_message', $id, null);
            Flash::put('success', $action === 'cancel'
                ? 'The queued message was cancelled.'
                : 'The explicitly confirmed uncertain message was returned to the queue.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/outbound?view=queue');
    }

    public function controlCampaign(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $id = $this->localId($params);
        try {
            if ($id === null) {
                throw new HttpException(404, 'campaign_not_found', 'That campaign could not be found.');
            }
            $action = $request->postString('action');
            $this->outbound->controlCampaign(
                (int) $user['id'],
                $id,
                $action,
                $request->postString('confirm_not_delivered') === '1'
            );
            $this->audit($request, $user, 'campaign.' . $action, 'campaign', $id, null);
            Flash::put('success', match ($action) {
                'pause' => 'Campaign sending was paused.',
                'resume' => 'Campaign sending was resumed.',
                'cancel' => 'The campaign and its unsent recipients were cancelled.',
                default => 'The explicitly confirmed uncertain campaign recipients were returned to the queue.',
            });
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/outbound?view=queue');
    }

    public function mediaPreview(array $params): Response
    {
        $user = $this->auth->requireUser();
        $id = $this->localId($params);
        $image = $id !== null ? $this->media->preview((int) $user['id'], $id) : null;
        if ($image === null) {
            throw new HttpException(404, 'media_not_found', 'That image preview could not be found.');
        }
        return new Response(200, $image['bytes'], [
            'Content-Type' => $image['mime_type'],
            'Content-Length' => (string) strlen($image['bytes']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function mediaDownload(array $params): Response
    {
        $user = $this->auth->requireUser();
        $id = $this->localId($params);
        $media = $id !== null ? $this->media->download((int) $user['id'], $id) : null;
        if ($media === null) {
            throw new HttpException(404, 'media_not_found', 'That secure attachment could not be found.');
        }
        $filename = str_replace(['\\\\', '"', "\\r", "\\n"], ['_', '', '', ''], $media['filename']);
        return new Response(200, $media['bytes'], [
            'Content-Type' => $media['mime_type'],
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length' => (string) strlen($media['bytes']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function audit(Request $request, array $user, string $action, string $entity, ?int $id, ?string $field): void
    {
        (new AuditLog($this->pdo))->record(
            (int) $user['id'],
            $action,
            $entity,
            $id !== null ? (string) $id : null,
            $field,
            $request->remoteAddress,
            $request->userAgent
        );
    }

    private function localId(array $params): ?int
    {
        $id = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        return $id !== false && $id > 0 ? (int) $id : null;
    }

    private function queryString(Request $request, string $key, int $maximum): string
    {
        $value = $request->query[$key] ?? '';
        return is_string($value) && strlen($value) <= $maximum ? $value : '';
    }

    private function inboxReturnUrl(Request $request, int $ownerId): ?string
    {
        if ($request->postString('return_to_inbox', '', 8) !== '1') {
            return null;
        }
        $sessionId = $request->postString('return_session', '', 255);
        $postedSessionId = $request->postString('session_id', '', 255);
        if ($sessionId === '' || $postedSessionId === '' || !hash_equals($sessionId, $postedSessionId)) {
            return null;
        }
        $context = $this->outbound->composeFromSession($ownerId, $sessionId);
        if (!is_array($context) || !hash_equals((string) $context['session_id'], $sessionId)) {
            return null;
        }

        $folder = $request->postString('return_folder', '', 16);
        if (!in_array($folder, ['inbox', 'spam', 'deleted'], true)) {
            $folder = 'inbox';
        }
        $parameters = ['folder' => $folder];
        $query = $request->postString('return_q', '', 128);
        if ($query !== '') {
            $parameters['q'] = $query;
        }
        $status = $request->postString('return_status', '', 16);
        if (in_array($status, ['unread', 'read'], true)) {
            $parameters['status'] = $status;
        }
        $type = $request->postString('return_type', '', 16);
        if (in_array($type, ['sms', 'mms'], true)) {
            $parameters['type'] = $type;
        }
        $number = $request->postString('return_number', '', 15);
        if (preg_match('/^[0-9]{7,15}$/D', $number) === 1) {
            $parameters['number'] = $number;
        }
        $cursor = $request->postString('return_cursor', '', 512);
        if ($cursor !== '' && preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) === 1) {
            $encoded = strtr($cursor, '-_', '+/');
            $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
            $decoded = base64_decode($encoded, true);
            $cursorData = is_string($decoded) ? json_decode($decoded, true) : null;
            if (is_array($cursorData)
                && is_string($cursorData['timestamp'] ?? null)
                && strlen($cursorData['timestamp']) <= 64
                && (is_string($cursorData['id'] ?? null) || is_int($cursorData['id'] ?? null))) {
                $parameters['cursor'] = $cursor;
            }
        }
        $parameters['session'] = $sessionId;
        return '/app/inbox?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }
}
