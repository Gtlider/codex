<?php
declare(strict_types=1);

use App\Core\Database;
use App\Repositories\AnalyticsRepository;
use App\Repositories\LogsReport;

require __DIR__.'/../src/Core/Database.php';
require __DIR__.'/../src/Repositories/AnalyticsRepository.php';
require __DIR__.'/../src/Repositories/LogsReport.php';

putenv('LOGSDASH_HASH_KEY=local-synthetic-test-key-not-for-production');
function check(bool $valid, string $message): void {
    if (!$valid) throw new RuntimeException($message);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $db);
$db->exec('CREATE TABLE comments(status TEXT)');
$migrate = new ReflectionMethod(Database::class, 'migrateAnalytics');
$migrate->invoke(null,$db);
$migrate->invoke(null,$db);
$repo = new AnalyticsRepository();
check(!$repo->dashboardData()['overview']['sessions'], 'empty report');
function record(int $v,int $s,string $type='page_view',int $time=0,string $path='/blog/example'): void {
    global $repo;
    $repo->recordEvent(['visitor_token'=>'test-visitor-'.$v,'session_token'=>'test-session-'.$s,
        'event_type'=>$type,'path'=>$path,'event_data'=>['seconds'=>$time],
        'context'=>['utm_source'=>'telegram','screen_width'=>390]], ['HTTP_USER_AGENT'=>'Chrome/121 Android']);
}
record(1,1);
record(1,1,'time_on_page',15);
record(1,1,'time_on_page',10);
record(1,1,'session_end');
record(1,2);
record(2,3);
record(2,3,'time_on_page',10);
$db->exec("UPDATE analytics_sessions SET last_seen_at='2030-01-01T10:00:00Z' WHERE id=2");
$logs=$repo->dashboardData();
$ov=$logs['overview'];
check($ov['visitors']===2 && $ov['returning_count']===1 && $ov['views']===3,'cohort');
check($ov['median']==10 && $ov['mean']==12 && $ov['brief']===1,'duration');
check($repo->dashboardData(['mode'=>'active'])['overview']['median']==17.5,'even median');
check($repo->dashboardData(['visitor'=>'1','path'=>'example'])['overview']['sessions']===2,'visitor filter');
check(!$repo->dashboardData(['path'=>"' OR 1=1 --"])['overview']['sessions'],'literal path');
$db->exec("UPDATE analytics_sessions SET started_at='2020-01-01T00:00:00Z' WHERE id=3");
check($repo->dashboardData()['overview']['sessions']===2,'date filter');
check($repo->dashboardData(['days'=>'0'])['overview']['sessions']===3,'all time');
for ($i=4;$i<=60;$i++) record($i,$i,'page_view',0,'/');
check(count($repo->dashboardData(['page'=>'2'])['sessions'])===9,'pagination');
echo "LogsDash OK\n";
