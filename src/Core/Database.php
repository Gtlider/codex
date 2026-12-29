<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;

/** Isolated LogsDash-only database adapter. No application or production database. */
final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo === null) {
            $path = getenv('LOGSDASH_DB');
            if ($path === false || $path === '') {
                throw new RuntimeException('Set LOGSDASH_DB to a dedicated SQLite path outside the web root.');
            }
            self::$pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::migrateAnalytics(self::$pdo);
        }
        return self::$pdo;
    }

    private static function migrateAnalytics(PDO $pdo): void
    {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS analytics_visitors (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                visitor_token TEXT UNIQUE NOT NULL,
                first_seen_at TEXT,
                last_seen_at TEXT,
                created_at TEXT,
                updated_at TEXT
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS analytics_clusters (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                first_seen_at TEXT,
                last_seen_at TEXT,
                confidence_note TEXT,
                created_at TEXT,
                updated_at TEXT
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS campaign_links (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT UNIQUE NOT NULL,
                name TEXT NOT NULL,
                target_url TEXT NOT NULL,
                utm_source TEXT,
                utm_medium TEXT,
                utm_campaign TEXT,
                utm_term TEXT,
                utm_content TEXT,
                status TEXT DEFAULT 'active',
                welcome_enabled INTEGER DEFAULT 0,
                welcome_format TEXT DEFAULT 'plain',
                welcome_title TEXT,
                welcome_body TEXT,
                welcome_button_text TEXT,
                welcome_button_url TEXT,
                welcome_show_once INTEGER DEFAULT 1,
                welcome_delay_ms INTEGER DEFAULT 600,
                clicks_count INTEGER DEFAULT 0,
                unique_count INTEGER DEFAULT 0,
                created_at TEXT,
                updated_at TEXT
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS analytics_sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                visitor_id INTEGER,
                cluster_id INTEGER,
                campaign_id INTEGER,
                session_token TEXT UNIQUE NOT NULL,
                ip_hash TEXT,
                ip_prefix_hash TEXT,
                user_agent_hash TEXT,
                device_type TEXT,
                browser TEXT,
                os TEXT,
                language TEXT,
                timezone TEXT,
                screen_width INTEGER,
                screen_height INTEGER,
                screen_bucket TEXT,
                referrer TEXT,
                landing_page TEXT,
                current_path TEXT,
                utm_source TEXT,
                utm_medium TEXT,
                utm_campaign TEXT,
                utm_term TEXT,
                utm_content TEXT,
                started_at TEXT,
                last_seen_at TEXT,
                ended_at TEXT,
                created_at TEXT,
                updated_at TEXT
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS analytics_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                visitor_id INTEGER,
                session_id INTEGER,
                campaign_id INTEGER,
                event_type TEXT NOT NULL,
                path TEXT,
                target_type TEXT,
                target_id INTEGER,
                event_data_json TEXT,
                created_at TEXT
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS campaign_clicks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                campaign_id INTEGER NOT NULL,
                visitor_id INTEGER,
                session_id INTEGER,
                ip_hash TEXT,
                user_agent_hash TEXT,
                referrer TEXT,
                clicked_at TEXT
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS visitor_memory (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                visitor_id INTEGER,
                cluster_id INTEGER,
                memory_key TEXT NOT NULL,
                memory_value TEXT,
                updated_at TEXT
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS analytics_page_stats (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                path TEXT UNIQUE NOT NULL,
                views_count INTEGER DEFAULT 0,
                unique_count INTEGER DEFAULT 0,
                avg_time_seconds REAL DEFAULT 0,
                max_scroll_depth INTEGER DEFAULT 0,
                exits_count INTEGER DEFAULT 0,
                clicks_count INTEGER DEFAULT 0,
                updated_at TEXT
            )"
        );

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_analytics_event_session ON analytics_events(session_id,id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_analytics_event_visitor_path ON analytics_events(visitor_id,path,event_type)');
        if (!in_array('total_seconds', $pdo->query('PRAGMA table_info(analytics_page_stats)')->fetchAll(PDO::FETCH_COLUMN, 1), true)) {
            $pdo->exec('ALTER TABLE analytics_page_stats ADD COLUMN total_seconds INTEGER NOT NULL DEFAULT 0');
            $pdo->exec("UPDATE analytics_page_stats SET total_seconds = COALESCE((
                SELECT SUM(CASE WHEN json_valid(event_data_json)
                    THEN MIN(3600,MAX(0,CAST(json_extract(event_data_json,'$.seconds') AS INTEGER))) ELSE 0 END)
                FROM analytics_events e WHERE e.path=analytics_page_stats.path AND event_type='time_on_page'
            ),0)");
            $pdo->exec('UPDATE analytics_page_stats SET avg_time_seconds=total_seconds*1.0/MAX(1,views_count)');
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_analytics_sessions_visitor ON analytics_sessions(visitor_id, last_seen_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_analytics_sessions_campaign ON analytics_sessions(campaign_id, started_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_analytics_sessions_cluster ON analytics_sessions(cluster_id, last_seen_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_analytics_events_type_time ON analytics_events(event_type, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_analytics_events_path ON analytics_events(path, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_campaign_clicks_campaign ON campaign_clicks(campaign_id, clicked_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_visitor_memory_visitor ON visitor_memory(visitor_id, memory_key)');
    }
}
