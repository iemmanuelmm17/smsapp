<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Security\Csrf;
use SmsApp\Security\InstallerService;
use SmsApp\Support\Logger;
use SmsApp\Support\Paths;
use SmsApp\Support\RequestContext;
use Throwable;

final class InstallerController
{
    public function __construct(
        private readonly InstallerService $installer,
        private readonly View $view,
        private readonly Logger $logger
    ) {
    }

    public function show(): Response
    {
        if (Paths::installed()) {
            return Response::redirect('/login');
        }
        if (is_file(Paths::path('config', 'install.lock'))) {
            $referenceId = RequestContext::referenceId();
            $this->logger->warning('installer_incomplete_state', ['reference_id' => $referenceId]);
            $response = $this->view->page('error', [
                'title' => 'Installation unavailable',
                'appName' => 'SMSApp',
                'currentUser' => null,
                'csrfToken' => (new Csrf())->token(),
                'flash' => null,
                'errorStatus' => 409,
                'errorMessage' => 'The installation state is incomplete. Restore the private application files from a known-good backup before continuing.',
                'referenceId' => $referenceId,
            ]);
            return new Response(409, $response->body, $response->headers);
        }
        return $this->installerPage([], []);
    }

    public function install(Request $request): Response
    {
        if (Paths::installed()) {
            return Response::redirect('/login');
        }
        $errors = $this->installer->validate($request->form);
        if ($errors !== []) {
            return $this->installerPage($errors, $request->form, 422);
        }
        try {
            $this->installer->install($request->form, $request->remoteAddress, $request->userAgent);
            return Response::redirect('/login?installed=1');
        } catch (Throwable $exception) {
            $referenceId = RequestContext::referenceId();
            $this->logger->error('installer_failed', ['reference_id' => $referenceId, 'exception' => get_class($exception)]);
            return $this->installerPage(
                ['Installation could not be completed. Check private-directory permissions and the server error log, then try again.'],
                $request->form,
                500,
                $referenceId
            );
        }
    }

    private function installerPage(array $errors, array $input, int $status = 200, ?string $referenceId = null): Response
    {
        $response = $this->view->page('installer', [
            'title' => 'First-run setup',
            'appName' => 'SMSApp',
            'currentUser' => null,
            'csrfToken' => (new Csrf())->token(),
            'flash' => null,
            'installerErrors' => $errors,
            'installerReferenceId' => $referenceId,
            'installerInput' => [
                'username' => isset($input['username']) && is_string($input['username']) ? $input['username'] : '',
                'email' => isset($input['email']) && is_string($input['email']) ? $input['email'] : '',
                'app_name' => isset($input['app_name']) && is_string($input['app_name']) ? $input['app_name'] : 'SMSApp',
                'timezone' => isset($input['timezone']) && is_string($input['timezone']) ? $input['timezone'] : 'UTC',
            ],
            'timezones' => \DateTimeZone::listIdentifiers(),
        ]);
        return new Response($status, $response->body, $response->headers);
    }
}
