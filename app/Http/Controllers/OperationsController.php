<?php
declare(strict_types=1);

namespace SmsApp\Http\Controllers;

use SmsApp\Http\Request;
use SmsApp\Http\Response;
use SmsApp\Http\View;
use SmsApp\Reporting\OperationsReportService;
use SmsApp\Security\Auth;
use SmsApp\Security\Csrf;
use SmsApp\Support\Flash;
use SmsApp\Support\HttpException;

final class OperationsController
{
    public function __construct(
        private readonly OperationsReportService $reports,
        private readonly Auth $auth,
        private readonly View $view,
        private readonly string $appName
    ) {
    }

    public function ownerReports(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $days = $this->requestedDays($request);
        $detail = null;
        if (array_key_exists('type', $request->query) || array_key_exists('status', $request->query)) {
            $type = $request->query['type'] ?? null;
            $status = $request->query['status'] ?? null;
            $rawPage = $request->query['page'] ?? '1';
            if (!is_string($type) || !is_string($status) || (!is_string($rawPage) && !is_int($rawPage))
                || preg_match('/^[1-9][0-9]{0,5}$/D', (string) $rawPage) !== 1) {
                throw new HttpException(400, 'invalid_delivery_filter', 'Choose a valid delivery type, status, and page.');
            }
            $detail = $this->reports->ownerDeliveryDetails((int) $user['id'], $days, $type, $status, (int) $rawPage);
        }
        return $this->view->page('reports', [
            'title' => 'Delivery and usage reports',
            'appName' => $this->appName,
            'currentUser' => $user,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'report' => $this->reports->ownerReport((int) $user['id'], $days),
            'deliveryDetail' => $detail,
        ]);
    }

    public function ownerExport(Request $request): Response
    {
        $user = $this->auth->requireUser();
        $report = $this->reports->ownerReport((int) $user['id'], $this->requestedDays($request));
        return $this->csvResponse(
            $this->reports->reportCsv($report),
            'delivery-usage-' . (int) $user['id'] . '-' . (int) $report['days'] . 'd.csv'
        );
    }

    public function adminOperations(Request $request): Response
    {
        $user = $this->auth->requireRole('super_admin');
        $days = $this->requestedDays($request);
        return $this->view->page('admin-operations', [
            'title' => 'Operations and delivery reports',
            'appName' => $this->appName,
            'currentUser' => $user,
            'csrfToken' => (new Csrf())->token(),
            'flash' => Flash::take(),
            'overview' => $this->reports->globalOverview(),
            'report' => $this->reports->globalReport($days),
        ]);
    }

    public function adminExport(Request $request): Response
    {
        $this->auth->requireRole('super_admin');
        $report = $this->reports->globalReport($this->requestedDays($request));
        return $this->csvResponse(
            $this->reports->reportCsv($report, true),
            'global-delivery-usage-' . (int) $report['days'] . 'd.csv'
        );
    }

    private function requestedDays(Request $request): int
    {
        $value = $request->query['days'] ?? 30;
        if (is_string($value) && preg_match('/^\d{1,3}$/D', $value) === 1) {
            $value = (int) $value;
        }
        return $this->reports->normalizeDays(is_int($value) ? $value : 30);
    }

    private function csvResponse(string $csv, string $filename): Response
    {
        return new Response(200, $csv, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length' => (string) strlen($csv),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
