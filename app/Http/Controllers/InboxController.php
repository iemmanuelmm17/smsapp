<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Messaging\InboxService;
use SmsApp\Messaging\MessageSyncService;
use SmsApp\Messaging\OutboundService;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Support\Flash;
use SmsApp\Support\HttpException;

final class InboxController
{
    public function __construct(
        private readonly InboxService $inbox,
        private readonly OutboundService $outbound,
        private readonly MessageSyncService $messageSync,
        private readonly Auth $auth,
        private readonly View $view,
        private readonly string $appName
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $ownerId = (int) $user['id'];
        $folders = $this->inbox->foldersForOwner($ownerId);
        $filters = $this->inbox->normalizeFilters($request->query, $folders);
        $cursor = $this->queryString($request, 'cursor', 512);
        $page = $this->inbox->pageSessions($ownerId, $filters, $cursor !== '' ? $cursor : null);
        $selectedId = $this->queryString($request, 'session', 255);
        $messageCursor = $this->queryString($request, 'message_cursor', 512);
        $thread = $selectedId === ''
            ? ['session' => null, 'messages' => [], 'cached_count' => 0, 'has_older' => false, 'older_cursor' => null, 'is_latest' => true]
            : $this->inbox->thread($ownerId, $selectedId, $filters, $messageCursor !== '' ? $messageCursor : null);
        $replyContext = is_array($thread['session']) ? $this->outbound->composeFromSession($ownerId, $selectedId) : null;
        $replySenders = is_array($replyContext) ? $this->outbound->senderNumbers($ownerId) : [];
        $preferredReplySender = is_array($thread['session']) ? (string) ($thread['session']['smsani'] ?? '') : '';
        $replySmsNumber = in_array($preferredReplySender, array_column($replySenders, 'ns_number'), true)
            ? $preferredReplySender
            : (string) ($replySenders[0]['ns_number'] ?? '');
        $replyAvailable = is_array($replyContext) && $replySenders !== [];

        return $this->view->page('inbox', [
            'title' => 'Inbox',
            'appName' => $this->appName,
            'currentUser' => $user,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'folders' => $folders,
            'assignedNumbers' => $this->inbox->assignedNumbers($ownerId),
            'filters' => $filters,
            'sessions' => $page['sessions'],
            'hasMoreSessions' => $page['has_more'],
            'nextSessionCursor' => $page['next_cursor'],
            'sessionCursor' => $cursor,
            'selectedSession' => $thread['session'],
            'threadMessages' => $thread['messages'],
            'hasOlderMessages' => $thread['has_older'],
            'olderMessageCursor' => $thread['older_cursor'],
            'isLatestMessagePage' => $thread['is_latest'],
            'cachedMessageCount' => $thread['cached_count'],
            'canLoadProviderHistory' => $this->messageSync->hasLinkedIdentity($ownerId),
            'replyContext' => $replyContext,
            'replySenders' => $replySenders,
            'replySmsNumber' => $replySmsNumber,
            'replyAvailable' => $replyAvailable,
            'replyRecipients' => is_array($replyContext) ? implode("\n", $replyContext['recipients']) : '',
            'messageCursor' => $messageCursor,
        ]);
    }

    public function notificationState(Request $request): Response
    {
        $user = $this->auth->requireUser(false);
        $after = filter_var($request->query['after'] ?? 0, FILTER_VALIDATE_INT);
        return Response::json($this->inbox->notificationState((int) $user['id'], $after === false ? 0 : max(0, $after)));
    }

    public function loadOlderMessages(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $start = filter_var($request->postString('start', '', 12), FILTER_VALIDATE_INT);
        if ($start === false || $start < 1) {
            return Response::json([
                'ok' => false,
                'error' => ['code' => 'invalid_history_request', 'message' => 'The older-message page is invalid.'],
            ], 422);
        }
        try {
            $data = $this->messageSync->loadOlderMessages(
                (int) $user['id'],
                $request->postString('session_id', '', 255),
                (int) $start
            );
            return Response::json(['ok' => true, 'data' => $data]);
        } catch (HttpException $exception) {
            return Response::json([
                'ok' => false,
                'error' => ['code' => $exception->publicCode, 'message' => $exception->getMessage()],
            ], $exception->status);
        }
    }

    public function retryProviderMedia(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $ownerId = (int) $user['id'];
        $messageId = filter_var($request->postString('message_id', '', 12), FILTER_VALIDATE_INT);
        if ($messageId === false || $messageId < 1) {
            Flash::put('error', 'Choose a valid message to refresh.');
            return Response::redirect($this->returnUrl($request, $ownerId));
        }

        try {
            $result = $this->messageSync->retryProviderMediaForMessage($ownerId, (int) $messageId);
            switch ($result) {
                case 'imported':
                    Flash::put('success', 'The private image is available in the conversation.');
                    break;
                case 'missing_url':
                    Flash::put('error', 'The provider history did not include a downloadable media URL for this message.');
                    break;
                case 'rejected':
                    Flash::put('error', 'The provider media was rejected by image or size validation.');
                    break;
                case 'not_found':
                    Flash::put('error', 'The provider message was not found in the bounded history scan for this conversation.');
                    break;
                default:
                    Flash::put('error', 'The provider media URL was found, but no private image was imported. Review the media-import diagnostics before trying again.');
                    break;
            }
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect($this->returnUrl($request, $ownerId));
    }

    public function action(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $ownerId = (int) $user['id'];
        $sessionId = $request->postString('session_id');
        $action = $request->postString('action');
        try {
            switch ($action) {
                case 'delete':
                    $this->inbox->moveToFolder($ownerId, $sessionId, 'deleted');
                    Flash::put('success', 'The conversation was moved to Deleted.');
                    break;
                case 'spam':
                    $this->inbox->moveToFolder($ownerId, $sessionId, 'spam');
                    Flash::put('success', 'The conversation was moved to Spam.');
                    break;
                case 'restore':
                    $this->inbox->moveToFolder($ownerId, $sessionId, 'inbox');
                    Flash::put('success', 'The conversation was restored to Inbox.');
                    break;
                case 'read':
                    $this->inbox->setReadStatus($ownerId, $sessionId, false);
                    Flash::put('success', 'The conversation was marked read.');
                    break;
                case 'unread':
                    $this->inbox->setReadStatus($ownerId, $sessionId, true);
                    Flash::put('success', 'The conversation was marked unread.');
                    break;
                default:
                    throw new HttpException(422, 'invalid_inbox_action', 'Choose a valid conversation action.');
            }
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect($this->returnUrl($request, $ownerId));
    }

    private function queryString(Request $request, string $key, int $maximum): string
    {
        $value = $request->query[$key] ?? '';
        if (!is_string($value) || strlen($value) > $maximum) {
            return '';
        }
        return $value;
    }

    private function returnUrl(Request $request, int $ownerId): string
    {
        $folders = $this->inbox->foldersForOwner($ownerId);
        $filters = $this->inbox->normalizeFilters($request->form, $folders);
        $returnFolder = $request->postString('action') === 'restore' ? 'inbox' : $filters['folder'];
        $parameters = ['folder' => $returnFolder];
        if ($filters['q'] !== '') {
            $parameters['q'] = $filters['q'];
        }
        if ($filters['status'] !== 'all') {
            $parameters['status'] = $filters['status'];
        }
        if ($filters['type'] !== 'all') {
            $parameters['type'] = $filters['type'];
        }
        if ($filters['number'] !== '') {
            $parameters['number'] = $filters['number'];
        }
        $sessionCursor = $returnFolder === $filters['folder'] ? $request->postString('cursor') : '';
        if ($sessionCursor !== '' && strlen($sessionCursor) <= 512) {
            $parameters['cursor'] = $sessionCursor;
        }
        $selectedId = $request->postString('return_session');
        if ($selectedId !== '' && strlen($selectedId) <= 255) {
            $parameters['session'] = $selectedId;
            $messageCursor = $request->postString('message_cursor');
            if ($messageCursor !== '' && strlen($messageCursor) <= 512) {
                $parameters['message_cursor'] = $messageCursor;
            }
        }
        return '/app/inbox?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }
}
