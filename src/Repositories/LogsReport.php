<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

/** Session cohort selected by start time. Temporary tables live only on this connection. */
final class LogsReport
{
    public function __construct(private PDO $db) {}

    private function rows(string $sql, array $params = []): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function build(array $query): array
    {
        $days = in_array($query['days'] ?? '', ['1','7','30','0'], true) ? (int) $query['days'] : 7;
        $mode = in_array($query['mode'] ?? '', ['active','brief'], true) ? $query['mode'] : 'all';
        $path = is_string($query['path'] ?? null) ? substr(trim($query['path']), 0, 500) : '';
        $visitor = is_scalar($query['visitor'] ?? null) ? max(0, (int) $query['visitor']) : 0;
        $page = is_scalar($query['page'] ?? null) ? max(1, (int) $query['page']) : 1;
        $now = time();
        $start = $days ? $now - $days * 86400 : 0;

        $this->db->exec('DROP TABLE IF EXISTS temp.ld_events; DROP TABLE IF EXISTS temp.ld_sessions');
        // Legacy logs: never bridge a hidden tab or a long gap with no evidence of activity.
        $this->rows("CREATE TEMP TABLE ld_events AS
            WITH base AS (
                SELECT e.*, CAST(strftime('%s', e.created_at) AS INTEGER) AS ts,
                    CASE WHEN json_valid(e.event_data_json) THEN e.event_data_json ELSE '{}' END AS payload
                FROM analytics_events e JOIN analytics_sessions s ON s.id=e.session_id
                WHERE CAST(strftime('%s', s.started_at) AS INTEGER) BETWEEN CAST(? AS INTEGER) AND CAST(? AS INTEGER)
                  AND (CAST(? AS INTEGER)=0 OR s.visitor_id=?)
            ), intervals AS (
                SELECT *, ts-LAG(ts) OVER seq AS gap,
                    LAG(CASE WHEN event_type='session_end' OR (event_type='visibility_change'
                      AND json_extract(payload,'$.state')='hidden') THEN 1 ELSE 0 END) OVER seq AS paused
                FROM base WINDOW seq AS (PARTITION BY session_id ORDER BY ts,id)
            )
            SELECT *, CASE WHEN event_type='time_on_page' THEN
                MIN(3600, MAX(0, COALESCE(CAST(json_extract(payload,'$.seconds') AS INTEGER),0))) ELSE 0 END AS seconds,
                CASE WHEN gap BETWEEN 1 AND 90 AND paused=0 THEN gap ELSE 0 END AS inferred
            FROM intervals", [$start,$now,$visitor,$visitor]);
        $this->db->exec('CREATE INDEX ld_event_session ON ld_events(session_id,id)');
        $this->rows("CREATE TEMP TABLE ld_sessions AS
            WITH totals AS (
                SELECT session_id, SUM(event_type='page_view') pages_count,
                    SUM(event_type IN ('click','outbound_click','scroll_depth','comment_submit','gallery_like')) interactions,
                    CASE WHEN SUM(event_type='time_on_page')>0 THEN SUM(seconds) ELSE SUM(inferred) END duration_seconds
                FROM ld_events GROUP BY session_id
                HAVING ?='' OR MAX(instr(lower(path),lower(?)))>0
            )
            SELECT s.id,s.visitor_id,s.started_at,s.last_seen_at,s.landing_page,s.current_path,
                s.device_type,s.browser,s.os,s.utm_source,s.referrer,c.code campaign_code,
                pages_count,duration_seconds,
                (pages_count<=1 AND duration_seconds<=2 AND interactions=0) brief
            FROM totals t JOIN analytics_sessions s ON s.id=t.session_id
            LEFT JOIN campaign_links c ON c.id=s.campaign_id", [$path,$path]);
        $this->db->exec('CREATE UNIQUE INDEX ld_session_id ON ld_sessions(id)');
        if ($mode !== 'all') {
            $this->db->exec('DELETE FROM ld_sessions WHERE brief=' . ($mode === 'brief' ? 0 : 1));
        }
        $this->db->exec('DELETE FROM ld_events WHERE session_id NOT IN (SELECT id FROM ld_sessions)');
        $overview = $this->rows("SELECT COUNT(*) sessions, COUNT(DISTINCT visitor_id) visitors,
            SUM(pages_count) views, ROUND(AVG(duration_seconds)) mean, SUM(brief) brief,
            SUM(duration_seconds>=10 OR pages_count>=2) engaged,
            (SELECT COUNT(*) FROM (SELECT visitor_id FROM ld_sessions WHERE visitor_id IS NOT NULL
              GROUP BY visitor_id HAVING COUNT(*)>1)) returning_count,
            (SELECT AVG(duration_seconds) FROM (SELECT duration_seconds FROM ld_sessions ORDER BY duration_seconds
              LIMIT (SELECT 2-COUNT(*)%2 FROM ld_sessions)
              OFFSET (SELECT MAX(0,(COUNT(*)-1)/2) FROM ld_sessions))) median,
            MIN(strftime('%s',started_at)) earliest FROM ld_sessions")[0];
        $total = (int) $overview['sessions'];
        $last = max(1, (int) ceil($total / 50));
        $page = min($last, $page);
        $offset = ($page-1)*50;
        $sessions = $this->rows("SELECT * FROM ld_sessions ORDER BY strftime('%s',started_at) DESC,id DESC LIMIT 50 OFFSET $offset");
        $sources = [];
        foreach ($this->rows('SELECT utm_source,referrer,campaign_code FROM ld_sessions') as $row) {
            $key = $row['utm_source'] ?: ($row['campaign_code'] ?: (parse_url((string) $row['referrer'], PHP_URL_HOST) ?: 'Manba noma’lum'));
            $sources[$key] = ($sources[$key] ?? 0)+1;
        }
        arsort($sources);
        $begin = $start ?: (int) ($overview['earliest'] ?? $now);
        $count = $days === 1 ? 24 : ($days ?: min(30, max(1, (int) ceil(($now-$begin)/86400))));
        $width = max(1, (int) ceil(($now-$begin)/$count));
        $trend = array_fill(0,$count,0);
        foreach ($this->rows("SELECT (CAST(strftime('%s',started_at) AS INTEGER)-$begin)/$width bucket,COUNT(*) n
            FROM ld_sessions GROUP BY bucket") as $row) {
            $trend[min($count-1,(int) $row['bucket'])] += (int) $row['n'];
        }
        $visitors = $this->rows("WITH ranked AS (
            SELECT *,ROW_NUMBER() OVER (PARTITION BY visitor_id ORDER BY strftime('%s',last_seen_at) DESC,id DESC) rn,
                COUNT(*) OVER (PARTITION BY visitor_id) sessions_count FROM ld_sessions
            ) SELECT v.id,v.first_seen_at,r.last_seen_at,r.sessions_count,r.campaign_code campaigns,r.device_type,r.browser,r.os
              FROM ranked r JOIN analytics_visitors v ON v.id=r.visitor_id WHERE rn=1
              ORDER BY strftime('%s',r.last_seen_at) DESC LIMIT 50");
        $events = $this->rows("SELECT e.*,s.campaign_code FROM ld_events e JOIN ld_sessions s ON e.session_id=s.id
            ORDER BY e.ts DESC,e.id DESC LIMIT 100");
        $pages = $this->rows("SELECT path,SUM(event_type='page_view') views_count,
            COUNT(DISTINCT CASE WHEN event_type='page_view' THEN visitor_id END) unique_count,
            SUM(seconds)*1.0/NULLIF(SUM(event_type='page_view'),0) avg_time_seconds,
            MAX(CASE WHEN event_type='scroll_depth' THEN MIN(100,MAX(0,CAST(json_extract(payload,'$.depth') AS INTEGER))) ELSE 0 END) max_scroll_depth,
            SUM(event_type='session_end') exits_count,SUM(event_type IN ('click','outbound_click')) clicks_count
            FROM ld_events GROUP BY path HAVING views_count>0 ORDER BY views_count DESC,path LIMIT 50");
        $content = $this->rows("WITH grouped AS (
            SELECT event_type,path,COUNT(*) n FROM ld_events
            WHERE event_type IN ('blog_read','gallery_media_open','coding_preview_open','comment_open','comment_submit')
            GROUP BY event_type,path
            ), ranked AS (SELECT *,SUM(n) OVER (PARTITION BY event_type) count,
              ROW_NUMBER() OVER (PARTITION BY event_type ORDER BY n DESC,path) rn FROM grouped)
            SELECT event_type,count,path top_target FROM ranked WHERE rn=1 ORDER BY count DESC");
        $journeys = array_slice($sessions,0,20);
        $steps = $this->db->prepare("SELECT path FROM ld_events WHERE session_id=? AND event_type='page_view' ORDER BY ts,id LIMIT 10");
        foreach ($journeys as &$journey) {
            $steps->execute([$journey['id']]);
            $journey['steps'] = $steps->fetchAll(PDO::FETCH_COLUMN);
        }
        unset($journey);
        $memory = $this->rows('SELECT * FROM visitor_memory WHERE visitor_id IN (SELECT visitor_id FROM ld_sessions)
            ORDER BY updated_at DESC,id DESC LIMIT 50');
        $devices = $this->rows('SELECT device_type,COUNT(*) n FROM ld_sessions GROUP BY device_type ORDER BY n DESC');
        $insights = $total ? [
            'Kamida 10 soniya yoki 2 sahifa ko‘rilgan sessiyalar ulushi ' . round(100*$overview['engaged']/$total,1) . '%.',
            'Har bir sessiyada o‘rtacha ' . round($overview['views']/$total,2) . ' ta sahifa ko‘rilgan.',
            'Tanlangan davrda bir necha marta kirgan tashrifchilar ulushi ' . round(100*$overview['returning_count']/max(1,$overview['visitors']),1) . '%.',
        ] : ['Bu filtrga mos sessiya topilmadi.'];
        return compact('devices','days','mode','path','visitor','page','last','overview','sessions','sources','trend','begin',
            'width','visitors','events','pages','content','journeys','memory','insights');
    }
}
