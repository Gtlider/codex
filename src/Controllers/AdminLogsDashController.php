<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Request;
use App\Core\View;
use App\Repositories\AnalyticsRepository;

final class AdminLogsDashController
{
    private AnalyticsRepository $analytics;

    public function __construct()
    {
        Auth::require();
        $this->analytics = new AnalyticsRepository();
    }

    public function index(): void
    {
        View::render('admin/logsdash/index', [
            'title' => 'LogsDash',
            'logs' => $this->analytics->dashboardData($_GET),
        ], 'admin');
    }

    public function createCampaign(): void
    {
        View::render('admin/logsdash/campaign_form', [
            'title' => 'Campaign yaratish',
            'campaign' => null,
            'errors' => [],
        ], 'admin');
    }

    public function storeCampaign(): void
    {
        Csrf::verify();
        [$data, $errors] = $this->campaignData();
        if ($errors) {
            View::render('admin/logsdash/campaign_form', [
                'title' => 'Campaign yaratish',
                'campaign' => $data,
                'errors' => $errors,
            ], 'admin');
            return;
        }

        $this->analytics->createCampaign($data);
        \admin_redirect('/admin/logsdash');
    }

    public function editCampaign(): void
    {
        $campaign = $this->analytics->findCampaign(Request::int('id'));
        if (!$campaign || (string) ($campaign['status'] ?? '') === 'deleted') {
            \abort_response(404, 'Campaign topilmadi.');
        }

        View::render('admin/logsdash/campaign_form', [
            'title' => 'Campaign tahrirlash',
            'campaign' => $campaign,
            'errors' => [],
        ], 'admin');
    }

    public function updateCampaign(): void
    {
        Csrf::verify();
        $id = Request::int('id');
        $campaign = $this->analytics->findCampaign($id);
        if (!$campaign || (string) ($campaign['status'] ?? '') === 'deleted') {
            \abort_response(404, 'Campaign topilmadi.');
        }

        [$data, $errors] = $this->campaignData($id);
        if ($errors) {
            $data['id'] = $id;
            $data['clicks_count'] = $campaign['clicks_count'] ?? 0;
            $data['unique_count'] = $campaign['unique_count'] ?? 0;
            View::render('admin/logsdash/campaign_form', [
                'title' => 'Campaign tahrirlash',
                'campaign' => $data,
                'errors' => $errors,
            ], 'admin');
            return;
        }

        $this->analytics->updateCampaign($id, $data);
        \admin_redirect('/admin/logsdash');
    }

    public function deleteCampaign(): void
    {
        Csrf::verify();
        $this->analytics->deleteCampaign(Request::int('id'));
        \admin_redirect('/admin/logsdash');
    }

    private function campaignData(?int $id = null): array
    {
        $name = trim((string) ($_POST['name'] ?? ''));
        $codeSource = trim((string) ($_POST['code'] ?? ''));
        $code = \slugify($codeSource !== '' ? $codeSource : $name);
        $targetUrl = trim((string) ($_POST['target_url'] ?? '/'));
        $buttonUrl = trim((string) ($_POST['welcome_button_url'] ?? ''));
        $status = in_array($_POST['status'] ?? '', ['active', 'paused'], true) ? (string) $_POST['status'] : 'active';
        $format = in_array($_POST['welcome_format'] ?? '', ['plain', 'markdown', 'html'], true)
            ? (string) $_POST['welcome_format']
            : 'plain';

        $data = [
            'code' => $code,
            'name' => $this->limit($name, 160),
            'target_url' => $targetUrl,
            'utm_source' => $this->limit((string) ($_POST['utm_source'] ?? ''), 120),
            'utm_medium' => $this->limit((string) ($_POST['utm_medium'] ?? ''), 120),
            'utm_campaign' => $this->limit((string) ($_POST['utm_campaign'] ?? ''), 120),
            'utm_term' => $this->limit((string) ($_POST['utm_term'] ?? ''), 120),
            'utm_content' => $this->limit((string) ($_POST['utm_content'] ?? ''), 120),
            'status' => $status,
            'welcome_enabled' => isset($_POST['welcome_enabled']) ? 1 : 0,
            'welcome_format' => $format,
            'welcome_title' => $this->limit((string) ($_POST['welcome_title'] ?? ''), 160),
            'welcome_body' => $this->limit((string) ($_POST['welcome_body'] ?? ''), 10000),
            'welcome_button_text' => $this->limit((string) ($_POST['welcome_button_text'] ?? ''), 120),
            'welcome_button_url' => $buttonUrl,
            'welcome_show_once' => isset($_POST['welcome_show_once']) ? 1 : 0,
            'welcome_delay_ms' => max(0, min(10000, (int) ($_POST['welcome_delay_ms'] ?? 600))),
        ];

        $errors = [];
        if ($data['name'] === '') {
            $errors[] = 'Campaign nomi majburiy.';
        }
        if ($this->analytics->campaignCodeExists($code, $id)) {
            $errors[] = 'Campaign code band.';
        }
        if (!$this->isInternalTarget($targetUrl)) {
            $errors[] = 'Target URL faqat ichki path bo‘lishi kerak. Masalan: /example';
        }
        if ($buttonUrl !== '' && !$this->isInternalTarget($buttonUrl)) {
            $errors[] = 'Welcome button URL faqat ichki path bo‘lishi kerak.';
        }

        return [$data, $errors];
    }

    private function isInternalTarget(string $target): bool
    {
        $target = trim($target);
        return $target !== ''
            && $target[0] === '/'
            && !str_starts_with($target, '//')
            && preg_match('/[\x00-\x1F\x7F]/', $target) !== 1;
    }

    private function limit(string $value, int $max): string
    {
        $value = trim($value);
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max);
        }
        return substr($value, 0, $max);
    }
}
