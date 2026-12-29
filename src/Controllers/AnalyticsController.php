<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\AnalyticsRepository;
use App\Support\ContentRenderer;
use App\Support\HtmlSanitizer;

final class AnalyticsController
{
    private const MAX_BODY_BYTES = 16384;

    private AnalyticsRepository $analytics;

    public function __construct()
    {
        $this->analytics = new AnalyticsRepository();
    }

    public function event(): void
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > self::MAX_BODY_BYTES) {
            $this->json(['ok' => false, 'error' => 'payload_too_large'], 413);
        }

        $raw = file_get_contents('php://input') ?: '';
        if ($raw === '' || strlen($raw) > self::MAX_BODY_BYTES) {
            $this->json(['ok' => false, 'error' => 'empty_or_large_payload'], 400);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            $this->json(['ok' => false, 'error' => 'invalid_json'], 400);
        }

        $errors = $this->validatePayload($payload);
        if ($errors !== []) {
            $this->json(['ok' => false, 'error' => implode(',', $errors)], 422);
        }

        $sessionToken = (string) $payload['session_token'];
        // Event processing may write several SQLite rows. Read the few session
        // fields it needs, then release PHP's session-file lock BEFORE DB work:
        // another page navigation must not wait for analytics.
        $campaignContext = [
            'campaign_id' => (int) ($_SESSION['campaign_id'] ?? 0),
            'campaign_code' => (string) ($_SESSION['campaign_code'] ?? ''),
        ];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if ($this->analytics->rateLimited($sessionToken, $_SERVER)) {
            $this->json(['ok' => false, 'error' => 'rate_limited'], 429);
        }

        $result = $this->analytics->recordEvent($payload, $_SERVER, $campaignContext);

        $this->json(['ok' => true] + $result);
    }

    public function redirect(string $code): void
    {
        $code = preg_replace('/[^a-z0-9-]+/', '', strtolower($code)) ?? '';
        if ($code === '') {
            \abort_response(404, 'Campaign topilmadi.');
        }

        $campaign = $this->analytics->findCampaignByCode($code, true);
        if (!$campaign || !$this->isInternalTarget((string) $campaign['target_url'])) {
            \abort_response(404, 'Campaign topilmadi.');
        }

        $visitorToken = isset($_GET['visitor_token']) ? (string) $_GET['visitor_token'] : null;
        $sessionToken = isset($_GET['session_token']) ? (string) $_GET['session_token'] : null;
        $this->analytics->recordCampaignClick($campaign, $_SERVER, $visitorToken, $sessionToken);

        $_SESSION['campaign_id'] = (int) $campaign['id'];
        $_SESSION['campaign_code'] = (string) $campaign['code'];
        $_SESSION['campaign_seen_at'] = date('c');

        \redirect($this->analytics->redirectUrl($campaign));
    }

    public function campaignContext(): void
    {
        $visitorToken = (string) ($_GET['visitor_token'] ?? '');
        $sessionToken = (string) ($_GET['session_token'] ?? '');
        if ($visitorToken !== '' && !$this->analytics->validToken($visitorToken)) {
            $visitorToken = '';
        }
        if ($sessionToken !== '' && !$this->analytics->validToken($sessionToken)) {
            $sessionToken = '';
        }

        // The background welcome-banner lookup is read-only regarding PHP
        // session state. Keep it from holding the lock against navigations.
        $campaignId = (int) ($_SESSION['campaign_id'] ?? 0) ?: null;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $campaign = $this->analytics->campaignContext(
            $visitorToken,
            $sessionToken,
            $campaignId
        );

        if (!$campaign) {
            $this->json(['ok' => true, 'campaign' => null]);
        }

        $format = in_array($campaign['welcome_format'] ?? '', ['plain', 'markdown', 'html'], true)
            ? (string) $campaign['welcome_format']
            : 'plain';
        $body = (string) ($campaign['welcome_body'] ?? '');

        $this->json([
            'ok' => true,
            'campaign' => [
                'id' => (int) $campaign['id'],
                'code' => (string) $campaign['code'],
                'name' => (string) $campaign['name'],
                'welcome_enabled' => (int) $campaign['welcome_enabled'] === 1,
                'welcome_title' => (string) ($campaign['welcome_title'] ?? ''),
                'welcome_body_html' => HtmlSanitizer::clean(ContentRenderer::render($body, $format)),
                'welcome_button_text' => (string) ($campaign['welcome_button_text'] ?? ''),
                'welcome_button_url' => $this->isInternalTarget((string) ($campaign['welcome_button_url'] ?? ''))
                    ? (string) $campaign['welcome_button_url']
                    : '',
                'welcome_show_once' => (int) ($campaign['welcome_show_once'] ?? 1) === 1,
                'welcome_delay_ms' => max(0, min(10000, (int) ($campaign['welcome_delay_ms'] ?? 600))),
            ],
        ]);
    }

    /** @param array<string,mixed> $payload */
    private function validatePayload(array &$payload): array
    {
        $errors = [];
        $allowed = ['visitor_token', 'session_token', 'event_type', 'path', 'target_type', 'target_id', 'event_data', 'context'];
        foreach (array_keys($payload) as $key) {
            if (!in_array($key, $allowed, true)) {
                $errors[] = 'unknown_field';
                break;
            }
        }

        $visitorToken = (string) ($payload['visitor_token'] ?? '');
        $sessionToken = (string) ($payload['session_token'] ?? '');
        if (!$this->analytics->validToken($visitorToken)) {
            $errors[] = 'invalid_visitor_token';
        }
        if (!$this->analytics->validToken($sessionToken)) {
            $errors[] = 'invalid_session_token';
        }

        $eventType = (string) ($payload['event_type'] ?? '');
        if (!in_array($eventType, AnalyticsRepository::ALLOWED_EVENTS, true)) {
            $errors[] = 'invalid_event_type';
        }

        $path = (string) ($payload['path'] ?? '/');
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || strlen($path) > 500) {
            $errors[] = 'invalid_path';
        }

        if (isset($payload['target_type']) && !is_string($payload['target_type'])) {
            $errors[] = 'invalid_target_type';
        }
        if (isset($payload['target_id']) && $payload['target_id'] !== '' && !is_numeric($payload['target_id'])) {
            $errors[] = 'invalid_target_id';
        }

        if (!isset($payload['event_data'])) {
            $payload['event_data'] = [];
        }
        if (!is_array($payload['event_data']) || count($payload['event_data']) > 25) {
            $errors[] = 'invalid_event_data';
        } else {
            foreach ($payload['event_data'] as $key => $value) {
                if (!is_string($key) || preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $key) !== 1 || !$this->safeScalar($value)) {
                    $errors[] = 'invalid_event_data';
                    break;
                }
                if (is_string($value) && $this->looksLikeHtml($value)) {
                    $errors[] = 'html_event_data_rejected';
                    break;
                }
            }
        }

        if (!isset($payload['context'])) {
            $payload['context'] = [];
        }
        if (!is_array($payload['context']) || count($payload['context']) > 20) {
            $errors[] = 'invalid_context';
        } else {
            $contextKeys = [
                'referrer', 'landing_page', 'language', 'timezone', 'screen_width', 'screen_height',
                'campaign_code', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
            ];
            foreach ($payload['context'] as $key => $value) {
                if (!in_array($key, $contextKeys, true) || !$this->safeScalar($value)) {
                    $errors[] = 'invalid_context';
                    break;
                }
                if (is_string($value) && $this->looksLikeHtml($value)) {
                    $errors[] = 'html_context_rejected';
                    break;
                }
            }
        }

        return array_values(array_unique($errors));
    }

    private function safeScalar(mixed $value): bool
    {
        if (is_string($value)) {
            return strlen($value) <= 1000;
        }
        return is_int($value) || is_float($value) || is_bool($value) || $value === null;
    }

    private function looksLikeHtml(string $value): bool
    {
        return preg_match('/<\s*\/?\s*[a-zA-Z!][^>]*>/', $value) === 1;
    }

    private function isInternalTarget(string $target): bool
    {
        $target = trim($target);
        return $target !== ''
            && $target[0] === '/'
            && !str_starts_with($target, '//')
            && preg_match('/[\x00-\x1F\x7F]/', $target) !== 1;
    }

    private function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}
