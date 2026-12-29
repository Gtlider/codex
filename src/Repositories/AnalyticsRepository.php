<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use PDO;

final class AnalyticsRepository
{
    public const ALLOWED_EVENTS = [
        'page_view',
        'session_start',
        'session_end',
        'scroll_depth',
        'click',
        'outbound_click',
        'comment_open',
        'comment_submit',
        'coding_preview_open',
        'blog_read',
        'gallery_media_open',
        'gallery_like',
        'gallery_dislike',
        'time_on_page',
        'visibility_change',
        'welcome_dialog_seen',
        'welcome_dialog_click',
        'animation_seen',
    ];

    private const MAX_EVENT_JSON = 2500;
    private const RATE_LIMIT_PER_MINUTE = 120;

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    public function rateLimited(string $sessionToken, array $server): bool
    {
        $cutoff = date('c', time() - 60);
        $ipHash = $this->ipHash($server);

        if ($sessionToken !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM analytics_events e
                 JOIN analytics_sessions s ON s.id = e.session_id
                 WHERE s.session_token = :token AND e.created_at >= :cutoff'
            );
            $stmt->execute(['token' => $sessionToken, 'cutoff' => $cutoff]);
            if ((int) $stmt->fetchColumn() >= self::RATE_LIMIT_PER_MINUTE) {
                return true;
            }
        }

        if ($ipHash !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM analytics_events e
                 JOIN analytics_sessions s ON s.id = e.session_id
                 WHERE s.ip_hash = :hash AND e.created_at >= :cutoff'
            );
            $stmt->execute(['hash' => $ipHash, 'cutoff' => $cutoff]);
            return (int) $stmt->fetchColumn() >= self::RATE_LIMIT_PER_MINUTE;
        }

        return false;
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $server
     * @param array{campaign_id?:int,campaign_code?:string} $sessionContext
     * @return array{ok:bool,visitor_id:int,session_id:int,cluster_id:int|null,campaign_id:int|null}
     */
    public function recordEvent(array $payload, array $server, array $sessionContext = []): array
    {
        $now = date('c');
        $context = is_array($payload['context'] ?? null) ? $payload['context'] : [];
        $eventData = is_array($payload['event_data'] ?? null) ? $payload['event_data'] : [];

        $visitorToken = (string) $payload['visitor_token'];
        $sessionToken = (string) $payload['session_token'];
        $eventType = (string) $payload['event_type'];
        $path = $this->cleanPath((string) ($payload['path'] ?? '/'));
        $targetType = $this->cleanText((string) ($payload['target_type'] ?? ''), 60);
        $targetId = isset($payload['target_id']) && $payload['target_id'] !== '' ? (int) $payload['target_id'] : null;
        $campaignId = $this->campaignIdFromContext($context, $sessionContext);

        $visitorId = $this->upsertVisitor($visitorToken, $now);
        $ipHash = $this->ipHash($server);
        $ipPrefixHash = $this->ipPrefixHash($server);
        $ua = (string) ($server['HTTP_USER_AGENT'] ?? '');
        $userAgentHash = $ua !== '' ? $this->hashValue('ua:' . $ua) : '';

        $screenWidth = max(0, min(10000, (int) ($context['screen_width'] ?? 0)));
        $screenHeight = max(0, min(10000, (int) ($context['screen_height'] ?? 0)));
        $deviceType = $this->deviceType($ua, $screenWidth);
        $screenBucket = $this->screenBucket($screenWidth, $screenHeight);
        $language = $this->cleanText((string) ($context['language'] ?? ''), 32);
        $timezone = $this->cleanText((string) ($context['timezone'] ?? ''), 64);
        $browser = $this->browser($ua);
        $os = $this->os($ua);
        $landingPage = $this->cleanPath((string) ($context['landing_page'] ?? $path));

        $clusterId = $this->clusterFor(
            $visitorId,
            $campaignId,
            $landingPage,
            $deviceType,
            $browser,
            $language,
            $timezone,
            $screenBucket,
            $ipPrefixHash,
            $now
        );

        $sessionId = $this->upsertSession([
            'visitor_id' => $visitorId,
            'cluster_id' => $clusterId,
            'campaign_id' => $campaignId,
            'session_token' => $sessionToken,
            'ip_hash' => $ipHash,
            'ip_prefix_hash' => $ipPrefixHash,
            'user_agent_hash' => $userAgentHash,
            'device_type' => $deviceType,
            'browser' => $browser,
            'os' => $os,
            'language' => $language,
            'timezone' => $timezone,
            'screen_width' => $screenWidth,
            'screen_height' => $screenHeight,
            'screen_bucket' => $screenBucket,
            'referrer' => $this->cleanText((string) ($context['referrer'] ?? ''), 500),
            'landing_page' => $landingPage,
            'current_path' => $path,
            'utm_source' => $this->cleanText((string) ($context['utm_source'] ?? ''), 120),
            'utm_medium' => $this->cleanText((string) ($context['utm_medium'] ?? ''), 120),
            'utm_campaign' => $this->cleanText((string) ($context['utm_campaign'] ?? ''), 120),
            'utm_term' => $this->cleanText((string) ($context['utm_term'] ?? ''), 120),
            'utm_content' => $this->cleanText((string) ($context['utm_content'] ?? ''), 120),
            'started_at' => $now,
            'last_seen_at' => $now,
            'ended_at' => $eventType === 'session_end' ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $eventType === 'session_end');

        $eventJson = $this->eventDataJson($eventData);
        $stmt = $this->pdo->prepare(
            'INSERT INTO analytics_events
             (visitor_id, session_id, campaign_id, event_type, path, target_type, target_id, event_data_json, created_at)
             VALUES (:visitor_id, :session_id, :campaign_id, :event_type, :path, :target_type, :target_id, :event_data_json, :created_at)'
        );
        $stmt->execute([
            'visitor_id' => $visitorId,
            'session_id' => $sessionId,
            'campaign_id' => $campaignId,
            'event_type' => $eventType,
            'path' => $path,
            'target_type' => $targetType !== '' ? $targetType : null,
            'target_id' => $targetId,
            'event_data_json' => $eventJson,
            'created_at' => $now,
        ]);

        $this->updatePageStats($path, $visitorId, $eventType, $eventData, $now);
        $this->updateMemoryFromEvent($visitorId, $clusterId, $eventType, $eventData, $campaignId, $path, $now);

        return [
            'ok' => true,
            'visitor_id' => $visitorId,
            'session_id' => $sessionId,
            'cluster_id' => $clusterId,
            'campaign_id' => $campaignId,
        ];
    }

    public function findCampaignByCode(string $code, bool $activeOnly = false): ?array
    {
        $sql = 'SELECT * FROM campaign_links WHERE code = :code';
        if ($activeOnly) {
            $sql .= " AND status = 'active'";
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['code' => $code]);
        return $stmt->fetch() ?: null;
    }

    public function findCampaign(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM campaign_links WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function campaigns(): array
    {
        return $this->pdo
            ->query("SELECT * FROM campaign_links WHERE status != 'deleted' ORDER BY created_at DESC, id DESC")
            ->fetchAll();
    }

    public function campaignCodeExists(string $code, ?int $exceptId = null): bool
    {
        $sql = "SELECT COUNT(*) FROM campaign_links WHERE code = :code AND status != 'deleted'";
        $params = ['code' => $code];
        if ($exceptId !== null) {
            $sql .= ' AND id != :id';
            $params['id'] = $exceptId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn() > 0;
    }

    public function createCampaign(array $data): int
    {
        $now = date('c');
        $stmt = $this->pdo->prepare(
            'INSERT INTO campaign_links
             (code, name, target_url, utm_source, utm_medium, utm_campaign, utm_term, utm_content, status,
              welcome_enabled, welcome_format, welcome_title, welcome_body, welcome_button_text, welcome_button_url,
              welcome_show_once, welcome_delay_ms, clicks_count, unique_count, created_at, updated_at)
             VALUES
             (:code, :name, :target_url, :utm_source, :utm_medium, :utm_campaign, :utm_term, :utm_content, :status,
              :welcome_enabled, :welcome_format, :welcome_title, :welcome_body, :welcome_button_text, :welcome_button_url,
              :welcome_show_once, :welcome_delay_ms, 0, 0, :created_at, :updated_at)'
        );
        $stmt->execute($data + ['created_at' => $now, 'updated_at' => $now]);
        return (int) $this->pdo->lastInsertId();
    }

    public function updateCampaign(int $id, array $data): void
    {
        $data['id'] = $id;
        $data['updated_at'] = date('c');
        $stmt = $this->pdo->prepare(
            'UPDATE campaign_links SET
             code = :code, name = :name, target_url = :target_url,
             utm_source = :utm_source, utm_medium = :utm_medium, utm_campaign = :utm_campaign,
             utm_term = :utm_term, utm_content = :utm_content, status = :status,
             welcome_enabled = :welcome_enabled, welcome_format = :welcome_format,
             welcome_title = :welcome_title, welcome_body = :welcome_body,
             welcome_button_text = :welcome_button_text, welcome_button_url = :welcome_button_url,
             welcome_show_once = :welcome_show_once, welcome_delay_ms = :welcome_delay_ms,
             updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute($data);
    }

    public function deleteCampaign(int $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE campaign_links SET status = 'deleted', updated_at = :updated_at WHERE id = :id");
        $stmt->execute(['id' => $id, 'updated_at' => date('c')]);
    }

    public function recordCampaignClick(array $campaign, array $server, ?string $visitorToken = null, ?string $sessionToken = null): void
    {
        $now = date('c');
        $visitorId = null;
        $sessionId = null;
        $visitorToken = $this->validToken((string) $visitorToken) ? (string) $visitorToken : '';
        $sessionToken = $this->validToken((string) $sessionToken) ? (string) $sessionToken : '';
        if ($visitorToken !== '') {
            $visitorId = $this->upsertVisitor($visitorToken, $now);
        }
        if ($sessionToken !== '') {
            $stmt = $this->pdo->prepare('SELECT id FROM analytics_sessions WHERE session_token = :token LIMIT 1');
            $stmt->execute(['token' => $sessionToken]);
            $sessionId = $stmt->fetchColumn() ?: null;
        }

        $ipHash = $this->ipHash($server);
        $ua = (string) ($server['HTTP_USER_AGENT'] ?? '');
        $userAgentHash = $ua !== '' ? $this->hashValue('ua:' . $ua) : '';

        $uniqueStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM campaign_clicks
             WHERE campaign_id = :campaign_id
             AND ((visitor_id IS NOT NULL AND visitor_id = :visitor_id)
                  OR (visitor_id IS NULL AND ip_hash = :ip_hash AND user_agent_hash = :user_agent_hash))'
        );
        $uniqueStmt->execute([
            'campaign_id' => (int) $campaign['id'],
            'visitor_id' => $visitorId,
            'ip_hash' => $ipHash,
            'user_agent_hash' => $userAgentHash,
        ]);
        $isUnique = (int) $uniqueStmt->fetchColumn() === 0;

        $stmt = $this->pdo->prepare(
            'INSERT INTO campaign_clicks
             (campaign_id, visitor_id, session_id, ip_hash, user_agent_hash, referrer, clicked_at)
             VALUES (:campaign_id, :visitor_id, :session_id, :ip_hash, :user_agent_hash, :referrer, :clicked_at)'
        );
        $stmt->execute([
            'campaign_id' => (int) $campaign['id'],
            'visitor_id' => $visitorId,
            'session_id' => $sessionId,
            'ip_hash' => $ipHash,
            'user_agent_hash' => $userAgentHash,
            'referrer' => $this->cleanText((string) ($server['HTTP_REFERER'] ?? ''), 500),
            'clicked_at' => $now,
        ]);

        $stmt = $this->pdo->prepare(
            'UPDATE campaign_links
             SET clicks_count = clicks_count + 1,
                 unique_count = unique_count + :unique_inc,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            'unique_inc' => $isUnique ? 1 : 0,
            'updated_at' => $now,
            'id' => (int) $campaign['id'],
        ]);
    }

    public function redirectUrl(array $campaign): string
    {
        $target = (string) ($campaign['target_url'] ?? '/');
        $params = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'] as $key) {
            $value = trim((string) ($campaign[$key] ?? ''));
            if ($value !== '') {
                $params[$key] = $value;
            }
        }
        if ($params === []) {
            return $target;
        }

        $parts = parse_url($target);
        $query = [];
        if (!empty($parts['query'])) {
            parse_str((string) $parts['query'], $query);
        }
        $query = array_merge($query, $params);
        $path = ($parts['path'] ?? '/');
        $url = $path . '?' . http_build_query($query);
        if (!empty($parts['fragment'])) {
            $url .= '#' . rawurlencode((string) $parts['fragment']);
        }
        return $url;
    }

    public function campaignContext(string $visitorToken, string $sessionToken, ?int $activeCampaignId): ?array
    {
        if ($activeCampaignId !== null && $activeCampaignId > 0) {
            $campaign = $this->findCampaign($activeCampaignId);
            if ($campaign && (string) $campaign['status'] === 'active' && (int) $campaign['welcome_enabled'] === 1) {
                return $campaign;
            }
        }

        if ($this->validToken($sessionToken)) {
            $stmt = $this->pdo->prepare(
                "SELECT c.* FROM analytics_sessions s
                 JOIN campaign_links c ON c.id = s.campaign_id
                 WHERE s.session_token = :token AND c.status = 'active' AND c.welcome_enabled = 1
                 ORDER BY s.last_seen_at DESC LIMIT 1"
            );
            $stmt->execute(['token' => $sessionToken]);
            $campaign = $stmt->fetch();
            if ($campaign) {
                return $campaign;
            }
        }

        if ($this->validToken($visitorToken)) {
            $stmt = $this->pdo->prepare(
                "SELECT c.* FROM analytics_sessions s
                 JOIN analytics_visitors v ON v.id = s.visitor_id
                 JOIN campaign_links c ON c.id = s.campaign_id
                 WHERE v.visitor_token = :token AND c.status = 'active' AND c.welcome_enabled = 1
                 ORDER BY s.last_seen_at DESC LIMIT 1"
            );
            $stmt->execute(['token' => $visitorToken]);
            return $stmt->fetch() ?: null;
        }

        return null;
    }

    public function dashboardData(array $filters = []): array
    {
        return (new LogsReport($this->pdo))->build($filters) + [
            'campaigns' => $this->campaigns(),
            'pending' => $this->scalar("SELECT COUNT(*) FROM comments WHERE status='pending'"),
        ];
    }

    public function validToken(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9._-]{12,96}$/', $token) === 1;
    }

    private function upsertVisitor(string $token, string $now): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM analytics_visitors WHERE visitor_token = :token LIMIT 1');
        $stmt->execute(['token' => $token]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            $upd = $this->pdo->prepare('UPDATE analytics_visitors SET last_seen_at = :now, updated_at = :now WHERE id = :id');
            $upd->execute(['now' => $now, 'id' => (int) $id]);
            return (int) $id;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO analytics_visitors (visitor_token, first_seen_at, last_seen_at, created_at, updated_at)
             VALUES (:token, :now, :now, :now, :now)'
        );
        $stmt->execute(['token' => $token, 'now' => $now]);
        return (int) $this->pdo->lastInsertId();
    }

    private function clusterFor(
        int $visitorId,
        ?int $campaignId,
        string $landingPage,
        string $deviceType,
        string $browser,
        string $language,
        string $timezone,
        string $screenBucket,
        string $ipPrefixHash,
        string $now
    ): ?int {
        $stmt = $this->pdo->prepare(
            'SELECT cluster_id FROM analytics_sessions
             WHERE visitor_id = :visitor_id AND cluster_id IS NOT NULL
             ORDER BY last_seen_at DESC LIMIT 1'
        );
        $stmt->execute(['visitor_id' => $visitorId]);
        $clusterId = $stmt->fetchColumn();
        if ($clusterId !== false) {
            $this->touchCluster((int) $clusterId, $now, 'same browser visitor token');
            return (int) $clusterId;
        }

        $cutoff = date('c', time() - 36000);
        $stmt = $this->pdo->prepare(
            'SELECT cluster_id FROM analytics_sessions
             WHERE cluster_id IS NOT NULL
               AND last_seen_at >= :cutoff
               AND device_type = :device_type
               AND browser = :browser
               AND language = :language
               AND timezone = :timezone
               AND screen_bucket = :screen_bucket
               AND ip_prefix_hash = :ip_prefix_hash
               AND (:campaign_id IS NULL OR campaign_id = :campaign_id OR landing_page = :landing_page)
             ORDER BY last_seen_at DESC LIMIT 1'
        );
        $stmt->execute([
            'cutoff' => $cutoff,
            'device_type' => $deviceType,
            'browser' => $browser,
            'language' => $language,
            'timezone' => $timezone,
            'screen_bucket' => $screenBucket,
            'ip_prefix_hash' => $ipPrefixHash,
            'campaign_id' => $campaignId,
            'landing_page' => $landingPage,
        ]);
        $clusterId = $stmt->fetchColumn();
        if ($clusterId !== false) {
            $this->touchCluster((int) $clusterId, $now, 'probable same visitor based on campaign + device + time window');
            return (int) $clusterId;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO analytics_clusters (first_seen_at, last_seen_at, confidence_note, created_at, updated_at)
             VALUES (:now, :now, :note, :now, :now)'
        );
        $stmt->execute(['now' => $now, 'note' => 'new anonymous visitor cluster']);
        return (int) $this->pdo->lastInsertId();
    }

    private function touchCluster(int $clusterId, string $now, string $note): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE analytics_clusters SET last_seen_at = :now, confidence_note = :note, updated_at = :now WHERE id = :id'
        );
        $stmt->execute(['now' => $now, 'note' => $note, 'id' => $clusterId]);
    }

    private function upsertSession(array $data, bool $ended): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM analytics_sessions WHERE session_token = :token LIMIT 1');
        $stmt->execute(['token' => $data['session_token']]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            $update = $this->pdo->prepare(
                'UPDATE analytics_sessions SET
                 visitor_id = COALESCE(visitor_id, :visitor_id),
                 cluster_id = COALESCE(cluster_id, :cluster_id),
                 campaign_id = COALESCE(campaign_id, :campaign_id),
                 current_path = :current_path,
                 last_seen_at = :last_seen_at,
                 ended_at = CASE WHEN CAST(:ended AS INTEGER) = 1 THEN :ended_at ELSE NULL END,
                 updated_at = :updated_at
                 WHERE id = :id'
            );
            $update->execute([
                'visitor_id' => $data['visitor_id'],
                'cluster_id' => $data['cluster_id'],
                'campaign_id' => $data['campaign_id'],
                'current_path' => $data['current_path'],
                'last_seen_at' => $data['last_seen_at'],
                'ended' => $ended ? 1 : 0,
                'ended_at' => $data['ended_at'],
                'updated_at' => $data['updated_at'],
                'id' => (int) $id,
            ]);
            return (int) $id;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO analytics_sessions
             (visitor_id, cluster_id, campaign_id, session_token, ip_hash, ip_prefix_hash, user_agent_hash,
              device_type, browser, os, language, timezone, screen_width, screen_height, screen_bucket,
              referrer, landing_page, current_path, utm_source, utm_medium, utm_campaign, utm_term, utm_content,
              started_at, last_seen_at, ended_at, created_at, updated_at)
             VALUES
             (:visitor_id, :cluster_id, :campaign_id, :session_token, :ip_hash, :ip_prefix_hash, :user_agent_hash,
              :device_type, :browser, :os, :language, :timezone, :screen_width, :screen_height, :screen_bucket,
              :referrer, :landing_page, :current_path, :utm_source, :utm_medium, :utm_campaign, :utm_term, :utm_content,
              :started_at, :last_seen_at, :ended_at, :created_at, :updated_at)'
        );
        $stmt->execute($data);
        return (int) $this->pdo->lastInsertId();
    }

    private function campaignIdFromContext(array $context, array $sessionContext): ?int
    {
        $sessionCampaignId = (int) ($sessionContext['campaign_id'] ?? 0);
        if ($sessionCampaignId > 0) {
            $campaign = $this->findCampaign($sessionCampaignId);
            return $campaign && (string) $campaign['status'] === 'active' ? $sessionCampaignId : null;
        }

        $code = preg_replace('/[^a-z0-9-]+/', '', strtolower((string) ($context['campaign_code'] ?? ($sessionContext['campaign_code'] ?? '')))) ?? '';
        if ($code !== '') {
            $campaign = $this->findCampaignByCode($code, true);
            return $campaign ? (int) $campaign['id'] : null;
        }

        return null;
    }

    private function eventDataJson(array $data): string
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (!is_string($key) || !preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $key)) {
                continue;
            }
            if (is_string($value)) {
                $clean[$key] = $this->cleanText($value, 300);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $clean[$key] = $value;
            }
        }
        $json = json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return '{}';
        }
        while (strlen($json) > self::MAX_EVENT_JSON) {
            array_pop($clean);
            $json = json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        return $json;
    }

    private function updatePageStats(string $path, int $visitorId, string $eventType, array $eventData, string $now): void
    {
        if ($path === '') {
            return;
        }

        $this->pdo->prepare(
            'INSERT INTO analytics_page_stats
             (path, views_count, unique_count, avg_time_seconds, max_scroll_depth, exits_count, clicks_count, updated_at)
             VALUES (:path, 0, 0, 0, 0, 0, 0, :updated_at)
             ON CONFLICT(path) DO NOTHING'
        )->execute(['path' => $path, 'updated_at' => $now]);

        if ($eventType === 'page_view') {
            $unique = $this->scalar(
                "SELECT COUNT(*) FROM analytics_events WHERE visitor_id = :visitor_id AND path = :path AND event_type = 'page_view'",
                ['visitor_id' => $visitorId, 'path' => $path]
            ) <= 1 ? 1 : 0;
            $stmt = $this->pdo->prepare(
                'UPDATE analytics_page_stats
                 SET views_count = views_count + 1, avg_time_seconds = total_seconds * 1.0 / (views_count + 1),
                     unique_count = unique_count + :unique_inc,
                     updated_at = :updated_at
                 WHERE path = :path'
            );
            $stmt->execute(['unique_inc' => $unique, 'updated_at' => $now, 'path' => $path]);
        }

        if ($eventType === 'time_on_page') {
            $stmt = $this->pdo->prepare(
                'UPDATE analytics_page_stats
                 SET avg_time_seconds = (total_seconds + :seconds) * 1.0 / MAX(1, views_count),
                     total_seconds = total_seconds + :seconds, updated_at = :updated_at WHERE path = :path'
            );
            $stmt->execute(['seconds' => max(0, min(3600, (int) ($eventData['seconds'] ?? 0))), 'updated_at' => $now, 'path' => $path]);
        }

        if ($eventType === 'scroll_depth') {
            $depth = max(0, min(100, (int) ($eventData['depth'] ?? 0)));
            $stmt = $this->pdo->prepare(
                'UPDATE analytics_page_stats
                 SET max_scroll_depth = MAX(max_scroll_depth, :depth), updated_at = :updated_at
                 WHERE path = :path'
            );
            $stmt->execute(['depth' => $depth, 'updated_at' => $now, 'path' => $path]);
        }

        if (in_array($eventType, ['click', 'outbound_click'], true)) {
            $stmt = $this->pdo->prepare(
                'UPDATE analytics_page_stats SET clicks_count = clicks_count + 1, updated_at = :updated_at WHERE path = :path'
            );
            $stmt->execute(['updated_at' => $now, 'path' => $path]);
        }

        if ($eventType === 'session_end') {
            $stmt = $this->pdo->prepare(
                'UPDATE analytics_page_stats SET exits_count = exits_count + 1, updated_at = :updated_at WHERE path = :path'
            );
            $stmt->execute(['updated_at' => $now, 'path' => $path]);
        }
    }

    private function updateMemoryFromEvent(int $visitorId, ?int $clusterId, string $eventType, array $eventData, ?int $campaignId, string $path, string $now): void
    {
        if ($eventType === 'animation_seen') {
            $name = $this->cleanText((string) ($eventData['name'] ?? 'intro'), 80);
            $this->upsertMemory($visitorId, $clusterId, 'seen_animation:' . $name, '1', $now);
        }
        if ($eventType === 'welcome_dialog_seen' && $campaignId !== null) {
            $this->upsertMemory($visitorId, $clusterId, 'seen_dialog:campaign:' . $campaignId, '1', $now);
        }
        if ($eventType === 'page_view') {
            $this->upsertMemory($visitorId, $clusterId, 'last_path', $path, $now);
            $this->upsertMemory($visitorId, $clusterId, 'last_visit_at', $now, $now);
        }
    }

    private function upsertMemory(int $visitorId, ?int $clusterId, string $key, string $value, string $now): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM visitor_memory WHERE visitor_id = :visitor_id AND memory_key = :memory_key LIMIT 1'
        );
        $stmt->execute(['visitor_id' => $visitorId, 'memory_key' => $key]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            $upd = $this->pdo->prepare(
                'UPDATE visitor_memory SET cluster_id = :cluster_id, memory_value = :memory_value, updated_at = :updated_at WHERE id = :id'
            );
            $upd->execute(['cluster_id' => $clusterId, 'memory_value' => $value, 'updated_at' => $now, 'id' => (int) $id]);
            return;
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO visitor_memory (visitor_id, cluster_id, memory_key, memory_value, updated_at)
             VALUES (:visitor_id, :cluster_id, :memory_key, :memory_value, :updated_at)'
        );
        $stmt->execute([
            'visitor_id' => $visitorId,
            'cluster_id' => $clusterId,
            'memory_key' => $key,
            'memory_value' => $value,
            'updated_at' => $now,
        ]);
    }

    private function scalar(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    private function cleanPath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
            return '/';
        }
        $path = preg_replace('/[\x00-\x1F\x7F]/', '', $path) ?? '/';
        return substr($path, 0, 500);
    }

    private function cleanText(string $value, int $max): string
    {
        $value = trim(strip_tags($value));
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max);
        }
        return substr($value, 0, $max);
    }

    private function ipHash(array $server): string
    {
        $ip = (string) ($server['REMOTE_ADDR'] ?? '');
        return $ip !== '' ? $this->hashValue('ip:' . $ip) : '';
    }

    private function ipPrefixHash(array $server): string
    {
        $ip = (string) ($server['REMOTE_ADDR'] ?? '');
        if ($ip === '') {
            return '';
        }
        $prefix = $ip;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            $prefix = implode('.', array_slice($parts, 0, 3)) . '.0';
        } elseif (str_contains($ip, ':')) {
            $prefix = implode(':', array_slice(explode(':', $ip), 0, 4)) . '::';
        }
        return $this->hashValue('ip_prefix:' . $prefix);
    }

    private function hashValue(string $value): string
    {
        $salt = getenv('LOGSDASH_HASH_KEY');
        if (!is_string($salt) || strlen($salt) < 32) {
            throw new \RuntimeException('Set a dedicated LOGSDASH_HASH_KEY of at least 32 characters.');
        }
        return hash_hmac('sha256', $value, $salt);
    }

    private function deviceType(string $ua, int $screenWidth): string
    {
        $ua = strtolower($ua);
        if (str_contains($ua, 'tablet') || str_contains($ua, 'ipad')) {
            return 'tablet';
        }
        if (str_contains($ua, 'mobile') || str_contains($ua, 'android') || ($screenWidth > 0 && $screenWidth < 760)) {
            return 'mobile';
        }
        return 'desktop';
    }

    private function browser(string $ua): string
    {
        $ua = strtolower($ua);
        return match (true) {
            str_contains($ua, 'edg/') => 'edge',
            str_contains($ua, 'opr/') || str_contains($ua, 'opera') => 'opera',
            str_contains($ua, 'yabrowser') => 'yandex',
            str_contains($ua, 'firefox') => 'firefox',
            str_contains($ua, 'safari') && !str_contains($ua, 'chrome') => 'safari',
            str_contains($ua, 'chrome') || str_contains($ua, 'chromium') => 'chrome',
            default => 'unknown',
        };
    }

    private function os(string $ua): string
    {
        $ua = strtolower($ua);
        return match (true) {
            str_contains($ua, 'windows') => 'windows',
            str_contains($ua, 'android') => 'android',
            str_contains($ua, 'iphone') || str_contains($ua, 'ipad') || str_contains($ua, 'ios') => 'ios',
            str_contains($ua, 'mac os') || str_contains($ua, 'macintosh') => 'macos',
            str_contains($ua, 'linux') => 'linux',
            default => 'unknown',
        };
    }

    private function screenBucket(int $width, int $height): string
    {
        if ($width <= 0 || $height <= 0) {
            return 'unknown';
        }
        $w = (int) (round($width / 200) * 200);
        $h = (int) (round($height / 200) * 200);
        return $w . 'x' . $h;
    }
}
