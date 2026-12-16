<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use SmsApp\Config\SettingsRepository;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Messaging\NotificationService;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Support\Flash;
use SmsApp\Support\HttpException;

final class NotificationController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly NotificationService $notifications,
        private readonly SettingsRepository $settings,
        private readonly View $view,
        private readonly string $appName
    ) {
    }

    public function settings(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $preferences = $this->notifications->preferences((int) $user['id']);
        $smtpAvailable = !empty($this->settings->all()['smtp']['enabled']);
        return $this->view->page('notifications', [
            'title' => 'Email notifications',
            'appName' => $this->appName,
            'currentUser' => $user,
            'csrfToken' => $this->csrf->token(),
            'flash' => Flash::take(),
            'preferences' => $preferences,
            'smtpAvailable' => $smtpAvailable,
            'notifications' => $this->notifications->recent((int) $user['id']),
        ]);
    }

    public function save(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $input = $request->form;
        $value = (string) ($input['email_enabled'] ?? '');
        if (!in_array($value, ['0', '1'], true)) {
            throw new HttpException(422, 'invalid_notification_preference', 'Choose whether email notifications are enabled.');
        }
        if ($value === '1' && empty($this->settings->all()['smtp']['enabled'])) {
            throw new HttpException(409, 'smtp_notifications_unavailable', 'Ask an administrator to configure and enable SMTP notifications before opting in.');
        }
        $this->notifications->savePreferences((int) $user['id'], $value === '1');
        Flash::put('success', $value === '1' ? 'Email notifications enabled. New inbound messages will be queued for delivery.' : 'Email notifications disabled. Unclaimed messages have been cancelled.');
        return Response::redirect('/app/notifications');
    }

    public function retry(Request $request, string $id): Response
    {
        $user = $this->auth->requireUser();
        $notificationId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($notificationId)) {
            throw new HttpException(404, 'notification_not_found', 'That notification could not be found.');
        }
        $input = $request->form;
        $confirm = (string) ($input['confirm_uncertain'] ?? '0');
        if (!in_array($confirm, ['0', '1'], true)) {
            throw new HttpException(422, 'invalid_retry_confirmation', 'Choose whether to accept a possible duplicate email.');
        }
        if (empty($this->settings->all()['smtp']['enabled'])) {
            throw new HttpException(409, 'smtp_notifications_unavailable', 'Ask an administrator to configure and enable SMTP notifications before retrying delivery.');
        }
        $this->notifications->retry((int) $user['id'], $notificationId, $confirm === '1');
        Flash::put('success', 'The notification was added to the delivery queue.');
        return Response::redirect('/app/notifications');
    }
}
