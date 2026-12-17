<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use PDO;
use SmsApp\Database\AuditLog;
use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Messaging\ContactsService;
use SmsApp\NetSapiens\NetSapiensException;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Support\Flash;
use SmsApp\Support\HttpException;
use SmsApp\Support\Logger;
use Throwable;

final class ContactsController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ContactsService $contacts,
        private readonly Auth $auth,
        private readonly View $view,
        private readonly Logger $logger,
        private readonly string $appName
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $ownerId = (int) $user['id'];
        $activeView = $this->queryString($request, 'view', 24);
        if (!in_array($activeView, ['directory', 'groups', 'import'], true)) {
            $activeView = 'directory';
        }
        $search = $this->queryString($request, 'q', 128);
        $contacts = $this->contacts->contacts($ownerId, $search);
        foreach ($contacts as &$contact) {
            $contact['shares'] = (bool) ($contact['is_owner'] ?? false)
                ? $this->contacts->sharesForContact($ownerId, (int) $contact['id'])
                : [];
        }
        unset($contact);
        $openContactId = filter_var($this->queryString($request, 'edit', 12), FILTER_VALIDATE_INT);
        $openContactId = $openContactId !== false && $openContactId > 0 ? (int) $openContactId : null;
        if ($openContactId !== null && ($activeView !== 'directory' || !array_filter(
            $contacts,
            static fn (array $contact): bool => (int) ($contact['id'] ?? 0) === $openContactId
                && (string) ($contact['permission'] ?? 'read') === 'edit'
        ))) {
            $openContactId = null;
        }
        $openAddContact = $activeView === 'directory' && $this->queryString($request, 'add', 1) === '1';

        return $this->view->page('contacts', [
            'activeView' => $activeView,
            'openContactId' => $openContactId,
            'openAddContact' => $openAddContact,
            'title' => 'Contacts',
            'appName' => $this->appName,
            'currentUser' => $user,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'contacts' => $contacts,
            'groups' => $this->contacts->groups($ownerId),
            'duplicates' => $this->contacts->duplicates($ownerId),
            'shareUsers' => $this->contacts->shareUsers($ownerId),
            'identity' => $this->contacts->identityFor($ownerId),
            'search' => $search,
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $reopen = false;
        try {
            $scope = $request->postString('scope', 'app_shared', 32);
            $contact = $this->contacts->createContact((int) $user['id'], $this->formFields($request), $scope);
            $this->audit($request, $user, 'contact.created', 'contact', (int) $contact['id'], (string) $contact['scope']);
            Flash::put('success', $this->providerWriteMessage((string) $contact['scope'], 'created'));
        } catch (HttpException $exception) {
            $reopen = true;
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $reopen = true;
            $this->logProviderFailure('contact_create_failed', $exception);
            Flash::put('error', 'The provider contact write could not be confirmed. Synchronize contacts before retrying to avoid creating a duplicate.');
        }
        return Response::redirect('/app/contacts?view=directory' . ($reopen ? '&add=1' : ''));
    }

    public function update(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $contactId = $this->localId($params);
        $reopen = false;
        try {
            if ($contactId === null) {
                throw new HttpException(404, 'contact_not_found', 'The contact could not be found.');
            }
            $contact = $this->contacts->updateContact((int) $user['id'], $contactId, $this->formFields($request));
            $this->audit($request, $user, 'contact.updated', 'contact', $contactId, (string) $contact['scope']);
            Flash::put('success', $this->providerWriteMessage((string) $contact['scope'], 'updated'));
        } catch (HttpException $exception) {
            $reopen = true;
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $reopen = true;
            $this->logProviderFailure('contact_update_failed', $exception);
            Flash::put('error', 'The provider rejected or could not confirm this contact update. The cached contact was not changed.');
        }
        $return = '/app/contacts?view=directory';
        if ($reopen && $contactId !== null) {
            $return .= '&edit=' . $contactId;
        }
        return Response::redirect($return);
    }

    public function delete(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $contactId = $this->localId($params);
        try {
            if ($contactId === null) {
                throw new HttpException(404, 'contact_not_found', 'The contact could not be found.');
            }
            $scope = $this->contacts->deleteContact((int) $user['id'], $contactId);
            $this->audit($request, $user, 'contact.deleted', 'contact', $contactId, $scope);
            Flash::put('success', $this->providerWriteMessage($scope, 'deleted'));
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $this->logProviderFailure('contact_delete_failed', $exception);
            Flash::put('error', 'The provider did not confirm deletion. The cached contact was retained.');
        }
        return Response::redirect('/app/contacts?view=directory');
    }

    public function sync(Request $request): Response
    {
        $user = $this->auth->requireUser();
        try {
            $result = $this->contacts->sync((int) $user['id']);
            $this->audit($request, $user, 'contacts.synced', 'contacts', null, 'provider_cache');
            Flash::put('success', sprintf(
                'Contact sync finished: %d personal and %d shared provider contacts cached; %d stale entries removed.',
                $result['personal'],
                $result['shared'],
                $result['removed']
            ));
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $this->logProviderFailure('contact_sync_failed', $exception);
            Flash::put('error', $this->contactSyncFailureMessage($exception));
        }
        return Response::redirect('/app/contacts?view=directory');
    }

    public function import(Request $request): Response
    {
        $user = $this->auth->requireUser();
        try {
            $upload = $request->uploadedFile('contacts_csv');
            if ($upload === null || $upload['error'] === UPLOAD_ERR_NO_FILE) {
                throw new HttpException(422, 'contact_import_required', 'Choose a CSV file to import.');
            }
            if ($upload['error'] !== UPLOAD_ERR_OK || $upload['tmp_name'] === '') {
                throw new HttpException(422, 'contact_import_upload_failed', 'The CSV upload did not complete. Choose the file again and retry.');
            }
            if (strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'csv') {
                throw new HttpException(422, 'contact_import_type', 'Choose a .csv file.');
            }
            if (PHP_SAPI !== 'cli' && !is_uploaded_file($upload['tmp_name'])) {
                throw new HttpException(422, 'contact_import_upload_failed', 'The uploaded file could not be verified. Choose it again and retry.');
            }
            $result = $this->contacts->importCsv(
                (int) $user['id'],
                $upload['tmp_name'],
                $request->postString('scope', 'app_shared', 32)
            );
            $this->audit($request, $user, 'contacts.imported', 'contacts', null, $request->postString('scope', 'app_shared', 32));
            if ($result['failed'] === 0) {
                Flash::put('success', sprintf('%d contact(s) imported.', $result['imported']));
            } else {
                $codes = array_values(array_unique(array_column($result['errors'], 'code')));
                Flash::put('error', sprintf(
                    '%d contact(s) imported; %d row(s) failed%s. Review the CSV and synchronize provider contacts before retrying provider imports.',
                    $result['imported'],
                    $result['failed'],
                    $codes === [] ? '' : ' (' . implode(', ', array_slice($codes, 0, 4)) . ')'
                ));
            }
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $this->logProviderFailure('contact_import_failed', $exception);
            Flash::put('error', 'The provider import stopped after an unconfirmed contact write. Synchronize the address book before retrying.');
        }
        return Response::redirect('/app/contacts?view=import');
    }

    public function export(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $search = $this->queryString($request, 'q', 128);
        $export = $this->contacts->exportCsv((int) $user['id'], $search);
        $this->audit($request, $user, 'contacts.exported', 'contacts', null, 'csv');
        return new Response(200, $export['content'], [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $export['filename'] . '"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function merge(Request $request): Response
    {
        $user = $this->auth->requireUser();
        try {
            $keepId = filter_var($request->postString('keep_id', '', 12), FILTER_VALIDATE_INT);
            $mergeId = filter_var($request->postString('merge_id', '', 12), FILTER_VALIDATE_INT);
            if ($keepId === false || $mergeId === false || $keepId < 1 || $mergeId < 1) {
                throw new HttpException(422, 'invalid_contact_merge', 'Choose two valid contacts to merge.');
            }
            $contact = $this->contacts->mergeContacts((int) $user['id'], (int) $keepId, (int) $mergeId);
            $this->audit($request, $user, 'contact.merged', 'contact', (int) $keepId, (string) $contact['scope']);
            Flash::put('success', $this->providerWriteMessage((string) $contact['scope'], 'merged'));
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        } catch (NetSapiensException $exception) {
            $this->logProviderFailure('contact_merge_failed', $exception);
            Flash::put('error', 'The provider merge could not be confirmed. The local contacts were retained; synchronize before retrying.');
        }
        return Response::redirect('/app/contacts?view=directory');
    }

    public function createGroup(Request $request): Response
    {
        $user = $this->auth->requireUser();
        try {
            $groupId = $this->contacts->createGroup((int) $user['id'], $request->postString('name', '', 81));
            $this->audit($request, $user, 'contact_group.created', 'contact_group', $groupId, 'name');
            Flash::put('success', 'Contact group created.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/contacts?view=groups');
    }

    public function deleteGroup(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $groupId = $this->localId($params);
        try {
            if ($groupId === null) {
                throw new HttpException(404, 'contact_group_not_found', 'The contact group could not be found.');
            }
            $this->contacts->deleteGroup((int) $user['id'], $groupId);
            $this->audit($request, $user, 'contact_group.deleted', 'contact_group', $groupId, null);
            Flash::put('success', 'Contact group deleted. Contact records were not removed.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/contacts?view=groups');
    }

    public function groupMember(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $groupId = $this->localId($params);
        $contactId = filter_var($request->postString('contact_id', '', 12), FILTER_VALIDATE_INT);
        try {
            if ($groupId === null || $contactId === false || $contactId < 1) {
                throw new HttpException(422, 'invalid_contact_group_member', 'Choose a valid group and contact.');
            }
            $action = $request->postString('action', '', 16);
            if (!in_array($action, ['add', 'remove'], true)) {
                throw new HttpException(422, 'invalid_contact_group_member', 'Choose add or remove for this group.');
            }
            $this->contacts->setGroupMember((int) $user['id'], $groupId, (int) $contactId, $action === 'add');
            $this->audit($request, $user, 'contact_group.member_updated', 'contact_group', $groupId, $action);
            Flash::put('success', $action === 'add' ? 'Contact added to the group.' : 'Contact removed from the group.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/contacts?view=directory');
    }

    public function share(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser();
        $contactId = $this->localId($params);
        $targetId = filter_var($request->postString('target_user_id', '', 12), FILTER_VALIDATE_INT);
        try {
            if ($contactId === null || $targetId === false || $targetId < 1) {
                throw new HttpException(422, 'contact_share_target_invalid', 'Choose a valid contact and recipient.');
            }
            $permission = $request->postString('permission', '', 16);
            $this->contacts->setShare((int) $user['id'], $contactId, (int) $targetId, $permission);
            $this->audit($request, $user, 'contact.share_updated', 'contact', $contactId, $permission);
            Flash::put('success', $permission === 'none' ? 'Contact access removed.' : 'Contact access updated.');
        } catch (HttpException $exception) {
            Flash::put('error', $exception->getMessage());
        }
        return Response::redirect('/app/contacts?view=directory');
    }

    /** @return array<string, string> */
    private function formFields(Request $request): array
    {
        $limits = [
            'first_name' => 129,
            'middle_name' => 129,
            'last_name' => 129,
            'email' => 255,
            'company' => 201,
            'work_phone' => 65,
            'cell_phone' => 65,
            'fax_phone' => 65,
            'home_phone' => 65,
            'notes' => 2001,
            'tags' => 501,
        ];
        $fields = [];
        foreach ($limits as $field => $maximum) {
            if (in_array($field, ['notes', 'tags'], true) && !array_key_exists($field, $request->form)) {
                continue;
            }
            $fields[$field] = $request->postString($field, '', $maximum);
        }
        return $fields;
    }

    private function providerWriteMessage(string $scope, string $operation): string
    {
        if ($scope === 'app_shared') {
            return 'App-only contact ' . $operation . '.';
        }
        return 'NetSapiens contact ' . $operation . '. The provider may apply changes asynchronously; synchronize again if its address book still shows the previous value.';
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

    private function contactSyncFailureMessage(NetSapiensException $exception): string
    {
        $code = $exception->errorCode;
        $status = $exception->httpStatus;
        $invalidIdDetails = [];
        $hasInvalidIdDetails = preg_match('/^invalid_contact_identifier_(user|personal|shared)_row_([1-9][0-9]*)$/D', $code, $invalidIdDetails) === 1;
        $guidance = match (true) {
            $hasInvalidIdDetails => sprintf(
                'The %s contacts response row %s has no supported contact ID (unique-id, unique_id, or id), or its ID exceeds 255 characters. Inspect that provider record.',
                match ($invalidIdDetails[1]) {
                    'shared' => 'domain-shared',
                    'user' => 'user address-book',
                    default => 'personal',
                },
                $invalidIdDetails[2]
            ),
            $status === 401 || in_array($code, ['unauthorized', 'missing_api_key', 'missing_oauth_credentials', 'oauth_not_enabled'], true)
                => 'Check the saved NetSapiens credentials and contact-read authorization.',
            $status === 403
                => 'NetSapiens denied the linked user’s contacts request. Confirm the configured credentials can read that user’s address book.',
            $status === 404
                => 'NetSapiens could not find the linked domain/user or contact-list endpoint. Verify the linked identity and API version.',
            $status === 429 || $code === 'rate_limited'
                => 'NetSapiens rate limited the sync; wait briefly, then retry.',
            $code === 'transport_error'
                => 'The app could not reach NetSapiens. Check the service URL, TLS settings, and network connectivity.',
            in_array($code, ['invalid_json_response', 'invalid_contact_list_response', 'invalid_contact_identifier'], true)
                => 'NetSapiens returned an unexpected contacts response. Check provider API compatibility.',
            in_array($code, ['service_settings_invalid', 'service_url_invalid', 'service_url_not_configured', 'invalid_resource_identifier'], true)
                => 'Check the saved NetSapiens service URL and linked domain/user settings.',
            default => 'Check provider contact-read access and retry.',
        };
        $diagnostic = preg_match('/^[a-z0-9_]{1,80}$/D', $code) === 1 ? $code : 'provider_request_failed';
        if ($status !== null && $status >= 100 && $status <= 599) {
            $diagnostic .= ' (HTTP ' . $status . ')';
        }
        $message = 'Contact synchronization failed. ' . $guidance
            . ' The existing cache was left unchanged. Diagnostic: ' . $diagnostic . '.';
        if ($hasInvalidIdDetails && $exception->safeDiagnostic !== null) {
            $message .= ' Provider record shape (values omitted): ' . $exception->safeDiagnostic . '.';
        }
        return $message;
    }

    private function logProviderFailure(string $event, NetSapiensException $exception): void
    {
        $this->logger->warning($event, [
            'error_code' => $exception->errorCode,
            'http_status' => $exception->httpStatus,
            'retryable' => $exception->retryable,
            'safe_diagnostic' => $exception->safeDiagnostic,
        ]);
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
}
