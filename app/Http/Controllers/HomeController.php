<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use PDO;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Reporting\OperationsReportService;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Support\Flash;

final class HomeController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Auth $auth,
        private readonly OperationsReportService $reports,
        private readonly View $view,
        private readonly string $appName
    ) {
    }

    public function show(): Response
    {
        $user = $this->auth->requireUser();
        $statement = $this->pdo->prepare('SELECT ns_user, ns_domain, timezone FROM user_ns_links WHERE user_id = :user_id LIMIT 1');
        $statement->execute([':user_id' => (int) $user['id']]);
        $link = $statement->fetch();
        $response = $this->view->page('home', [
            'title' => 'Account overview',
            'appName' => $this->appName,
            'currentUser' => $user,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'nsLink' => is_array($link) ? $link : null,
            'dashboard' => $this->reports->ownerDashboard((int) $user['id']),
        ]);
        return $response;
    }
}
