<?php
/** @var array $logs */
use App\Core\Csrf;

// View::render parametri ham '$data' nomli — kalit to'qnashuvidan qochish uchun '$logs'.
$data = $logs;
$ov = $data['overview'] ?? [];

$fmtDur = static function (int $seconds): string {
    if ($seconds <= 0) {
        return '0s';
    }
    if ($seconds < 60) {
        return $seconds . 's';
    }
    $m = intdiv($seconds, 60);
    $s = $seconds % 60;
    return $m . 'm ' . $s . 's';
};

$eventLabels = [
    'page_view' => 'Sahifani ko‘rdi',
    'session_start' => 'Sessiya boshlandi',
    'session_end' => 'Sahifa yopildi',
    'scroll_depth' => 'Sahifa aylantirildi',
    'click' => 'Bosish',
    'outbound_click' => 'Tashqi havola bosildi',
    'comment_open' => 'Izoh ochildi',
    'comment_submit' => 'Izoh yuborildi',
    'coding_preview_open' => 'Kod namunasi ochildi',
    'blog_read' => 'Maqola ochildi',
    'gallery_media_open' => 'Galereya ochildi',
    'gallery_like' => 'Yoqtirildi',
    'gallery_dislike' => 'Yoqtirilmadi',
    'time_on_page' => 'Sahifada vaqt o‘tkazdi',
    'visibility_change' => 'Sahifa holati o‘zgardi',
    'welcome_dialog_seen' => 'Xush kelibsiz oynasi ko‘rildi',
    'welcome_dialog_click' => 'Xush kelibsiz oynasi bosildi',
    'animation_seen' => 'Animatsiya ko‘rildi',
];

// visitor_memory qiymatida ham aniq vaqt (ISO 8601 + offset) saqlanishi mumkin.
// Oddiy qiymatlarni (URL, 1, boshqa matn) sana deb talqin qilmaymiz.
$isIsoInstant = static function (string $value): bool {
    return preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d+)?(?:Z|[+-]\\d{2}:\\d{2})$/D', $value) === 1;
};

$filters = array_intersect_key($logs, array_flip(['days','mode','visitor','path']));
$link = static fn(array $changes): string => '?' . http_build_query(array_replace($filters,$changes));
$periods = [1=>'24 soat',7=>'7 kun',30=>'30 kun',0=>'Barcha vaqt'];
$metrics = [
  'Noyob tashrifchilar' => (int) $ov['visitors'],
  'Sessiyalar' => (int) $ov['sessions'],
  'Ko‘rishlar' => (int) $ov['views'],
  'Qaytganlar' => (int) $ov['returning_count'],
  'O‘rtacha vaqt' => $fmtDur((int) $ov['mean']),
  'Mediana' => $fmtDur((int) round((float) $ov['median'])),
  'Faol sessiyalar' => (int) $ov['engaged'],
  'Qisqa sessiyalar' => (int) $ov['brief'],
];
?>
<div class="ld-dashboard">
<header class="ld-hero">
  <div><span class="ld-eyebrow">Dualizm / Sayt tahlili</span><h1>LogsDash</h1>
    <small data-ld-zone>Mahalliy vaqt</small></div>
  <a class="ld-new" href="/admin/logsdash/campaigns/create">+ Kampaniya</a>
</header>
<form class="ld-filters" method="get" action="/admin/logsdash">
  <label>Davr<select name="days">
    <?php foreach ($periods as $n=>$label): ?><option value="<?= $n ?>" <?= $logs['days']===$n?'selected':'' ?>><?= $label ?></option><?php endforeach ?>
  </select></label>
  <label>Sessiyalar<select name="mode">
    <?php foreach (['all'=>'Barchasi','active'=>'Qisqalarisiz','brief'=>'Faqat qisqa'] as $key=>$label): ?><option value="<?= $key ?>" <?= $logs['mode']===$key?'selected':'' ?>><?= $label ?></option><?php endforeach ?>
  </select></label>
  <label class="ld-path">Sahifa manzili<input type="search" name="path" placeholder="/blog/…" maxlength="500" value="<?= e($logs['path']) ?>"></label>
  <label>ID<input name="visitor" type="number" min="1" placeholder="597" value="<?= $logs['visitor'] ?: '' ?>"></label>
  <button class="btn">Ko‘rsatish</button><a href="/admin/logsdash">Tozalash</a>
</form>
<nav class="ld-jump-nav" aria-label="Hisobotlar">
<?php foreach (['overview'=>'Umumiy','sessions'=>'Sessiyalar','pages'=>'Sahifalar','visitors'=>'Tashrifchilar','events'=>'Hodisalar','journeys'=>'Yo‘nalishlar','content'=>'Kontent','insights'=>'Tahlil','campaigns'=>'Kampaniyalar','memory'=>'Xotira'] as $id=>$name): ?>
  <a href="#<?= $id ?>"><?= $name ?></a>
<?php endforeach ?>
</nav>
<section class="ld-section" id="overview">
  <div class="ld-section-head"><h2>Umumiy ko‘rsatkichlar</h2><strong><?= $periods[$logs['days']] ?></strong></div>
  <div class="ld-cards">
  <?php foreach ($metrics as $name=>$value): ?>
    <div class="ld-card"><div class="k"><?= $name ?></div><div class="v"><?= e((string) $value) ?></div></div>
  <?php endforeach ?>
  </div>
  <div class="ld-split">
    <article><h3>Sessiyalar dinamikasi</h3>
    <?php if ($ov['sessions']): ?>
      <div class="ld-plot">
        <?php $peak=max($logs['trend']); foreach ($logs['trend'] as $i=>$n):
          $stamp = date('c',$logs['begin']+$i*$logs['width']); ?>
          <button type="button" data-stamp="<?= e($stamp) ?>" data-count="<?= $n ?>" aria-label="<?= e($stamp) ?> · <?= $n ?> ta" style="--height:<?= round(100*$n/$peak,2) ?>%"><span><?= $n ?></span></button>
        <?php endforeach ?>
      </div>
      <output id="ld-point">Har ustun <?= (int) ceil($logs['width']/3600) ?> soat · Eng ko‘p <?= $peak ?> ta</output>
    <?php else: ?><p>Bu davrda mos sessiya yo‘q.</p><?php endif ?>
    </article>
    <article><h3>Manbalar <small> · sessiyalar</small></h3>
    <?php foreach (array_slice($logs['sources'],0,5,true) as $name=>$n): ?>
      <div class="ld-rank"><span><?= e((string) $name) ?></span><strong><?= $n ?></strong></div>
    <?php endforeach ?>
    <?php if (!$logs['sources']): ?>Ma’lumot yo‘q<?php endif ?>
    </article>
  </div>
  <div class="ld-split"><article class="ld-leaders"><h3>Eng ko‘p ko‘rilgan sahifalar</h3>
    <?php foreach (array_slice($logs['pages'],0,5) as $row): ?>
      <a class="ld-rank" href="<?= e($link(['path'=>$row['path']])) ?>#sessions"><span><?= e((string)$row['path']) ?></span><strong><?= (int)$row['views_count'] ?></strong></a>
    <?php endforeach ?>
    <?php if (!$logs['pages']): ?>Hali ko‘rishlar yo‘q.<?php endif ?>
  </article>
  <article><h3>Qurilmalar <small> · sessiyalar</small></h3>
    <?php foreach ($logs['devices'] as $row): ?>
      <div class="ld-rank"><span><?= e(['mobile'=>'Telefon','desktop'=>'Kompyuter','tablet'=>'Planshet'][$row['device_type']] ?? 'Boshqa') ?></span><strong><?= (int)$row['n'] ?></strong></div>
    <?php endforeach ?>
    <div class="ld-rank"><span>Kutilayotgan izohlar · jami</span><strong><?= (int)$logs['pending'] ?></strong></div>
  </article></div>
  <details><summary>Raqamlar qanday hisoblanadi?</summary>
  <p>Davr sessiya boshlangan vaqtga tegishli. Manzil bo‘yicha qidiruv shu matn uchragan sessiyalarni barcha sahifalari bilan ko‘rsatadi. Qaytganlar tanlovda bir necha sessiyasi bor IDlar. Manba UTM, kampaniya kodi yoki havola yuborgan domen orqali aniqlanadi.</p>
  <p>Faol sessiyada kamida 10 soniya yoki 2 ta sahifa qayd etilgan. Qisqa sessiyada 0–2 soniya, ko‘pi bilan bitta sahifa va qayd etilgan bosish yoki aylantirish yo‘q. Bu bot ekanini isbotlamaydi.</p>
  <p>Vaqt ochiq va ko‘rinadigan sahifada o‘lchanadi. Harakatsiz 90 soniyadan keyin hisob to‘xtaydi. 30 daqiqalik tanaffus yangi sessiya boshlaydi. Eski yozuvlarda vaqt bo‘lmasa, 90 soniyagacha bo‘lgan hodisalar oralig‘i olinadi. Nol vaqt o‘lchov yetishmaganini ham anglatishi mumkin. Mediana eng yaqin soniyaga yaxlitlanadi.</p>
  </details>
</section>
<!-- 2. VISITORS -->
<section class="ld-section" id="visitors">
  <div class="ld-section-head">
  <h2>Tashrifchilar <span class="pill">oxirgi 50</span></h2>
  </div>
  <?php if (empty($data['visitors'])): ?>
    <p class="ld-empty">Hali tashrifchi yo‘q.</p>
  <?php else: ?>
    <div class="ld-table-wrap" tabindex="0" role="region" aria-label="Gorizontal aylantiriladigan jadval">
      <table class="ld">
        <thead><tr><th>Anonim ID</th><th>Birinchi tashrif</th><th>So‘nggi tashrif</th><th>Sessiyalar</th><th>Oxirgi kampaniya</th><th>Qurilma</th><th>Brauzer</th><th>OS</th></tr></thead>
        <tbody>
        <?php foreach ($data['visitors'] as $v): ?>
          <tr>
            <td><a href="<?= e($link(['visitor'=>(int)$v['id']])) ?>#sessions">V<?= (int)$v['id'] ?></a></td>
            <td class="muted"><time class="ld-local-time" datetime="<?= e((string) $v['first_seen_at']) ?>" data-local-time><?= e((string) $v['first_seen_at']) ?></time></td>
            <td class="muted"><time class="ld-local-time" datetime="<?= e((string) $v['last_seen_at']) ?>" data-local-time><?= e((string) $v['last_seen_at']) ?></time></td>
            <td><?= e((string) $v['sessions_count']) ?></td>
            <td class="muted"><?= e((string) ($v['campaigns'] ?? '') ?: '—') ?></td>
            <td><?= e((string) ($v['device_type'] ?? '—')) ?></td>
            <td><?= e((string) ($v['browser'] ?? '—')) ?></td>
            <td><?= e((string) ($v['os'] ?? '—')) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- 3. SESSIONS -->
<section class="ld-section" id="sessions">
  <div class="ld-section-head">
  <h2>Sessiyalar <span class="pill"><?= $logs['page'] ?> / <?= $logs['last'] ?></span></h2>
  </div>
  <?php if (empty($data['sessions'])): ?>
    <p class="ld-empty">Hali sessiya yo‘q.</p>
  <?php else: ?>
    <div class="ld-table-wrap" tabindex="0" role="region" aria-label="Gorizontal aylantiriladigan jadval">
      <table class="ld">
        <thead><tr><th>ID</th><th>Tashrifchi</th><th>Kampaniya</th><th>Kirish</th><th>Oxirgi sahifa</th><th>Davom.</th><th>Sahifalar</th><th>Qurilma</th><th>Boshlangan vaqt</th></tr></thead>
        <tbody>
        <?php foreach ($data['sessions'] as $s): ?>
          <tr>
            <td>#<?= e((string) $s['id']) ?></td>
            <td><?php if ($s['visitor_id']): ?><a href="<?= e($link(['visitor'=>(int)$s['visitor_id']])) ?>#sessions">V<?= (int)$s['visitor_id'] ?></a><?php else: ?>—<?php endif ?></td>
            <td><?= e((string) ($s['campaign_code'] ?? '') ?: '—') ?></td>
            <td><?= e((string) $s['landing_page']) ?></td>
            <td><?= e((string) $s['current_path']) ?></td>
            <td><?= e($fmtDur((int) $s['duration_seconds'])) ?><?= $s['brief'] ? ' · qisqa' : '' ?></td>
            <td><?= e((string) $s['pages_count']) ?></td>
            <td><?= e((string) ($s['device_type'] ?? '—')) ?></td>
            <td class="muted"><time class="ld-local-time" datetime="<?= e((string) $s['started_at']) ?>" data-local-time><?= e((string) $s['started_at']) ?></time></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
  <nav class="ld-pager" aria-label="Sessiya sahifalari">
    <?php if ($logs['page']>1): ?><a href="<?= e($link(['page'=>$logs['page']-1])) ?>#sessions">← Yangiroq</a><?php endif ?>
    <?php if ($logs['page']<$logs['last']): ?><a href="<?= e($link(['page'=>$logs['page']+1])) ?>#sessions">Avvalgi 50 →</a><?php endif ?>
  </nav>
</section>

<!-- 4. EVENTS -->
<section class="ld-section" id="events">
  <div class="ld-section-head">
  <h2>Hodisalar jurnali <span class="pill">oxirgi 100</span></h2>
  </div>
  <?php if (empty($data['events'])): ?>
    <p class="ld-empty">Hali hodisa yo‘q.</p>
  <?php else: ?>
    <div class="ld-table-wrap" tabindex="0" role="region" aria-label="Gorizontal aylantiriladigan jadval">
      <table class="ld">
        <thead><tr><th>Hodisa</th><th>Sessiya</th><th>Manzil</th><th>Maqsad</th><th>Kampaniya</th><th>Tafsilot</th><th>Vaqt</th></tr></thead>
        <tbody>
        <?php foreach ($data['events'] as $ev): ?>
          <tr>
            <td><span class="ld-tag event" title="<?= e((string) $ev['event_type']) ?>"><?= e($eventLabels[(string) $ev['event_type']] ?? (string) $ev['event_type']) ?></span></td>
            <td>#<?= (int)$ev['session_id'] ?></td><td><?= e((string) $ev['path']) ?></td>
            <td><?= e((string) ($ev['target_type'] ?? '') ?: '—') ?><?= $ev['target_id'] ? ('#' . e((string) $ev['target_id'])) : '' ?></td>
            <td><?= e((string) ($ev['campaign_code'] ?? '') ?: '—') ?></td>
            <td class="muted"><?= e((string) ($ev['event_data_json'] ?? '')) ?></td>
            <td class="muted"><time class="ld-local-time" datetime="<?= e((string) $ev['created_at']) ?>" data-local-time><?= e((string) $ev['created_at']) ?></time></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- 8. VISITOR JOURNEYS -->
<section class="ld-section" id="journeys">
  <div class="ld-section-head">
  <h2>Tashrif yo‘nalishlari <span class="pill">joriy sahifadan 20 tagacha</span></h2>
  </div>
  <?php if (empty($data['journeys'])): ?>
    <p class="ld-empty">Hali journey yo‘q.</p>
  <?php else: ?>
    <div class="ld-table-wrap" tabindex="0" role="region" aria-label="Gorizontal aylantiriladigan jadval">
      <table class="ld">
        <thead><tr><th>Sessiya</th><th>Kirish</th><th>Yo‘l</th><th>Vaqt</th></tr></thead>
        <tbody>
        <?php foreach ($data['journeys'] as $j): ?>
          <tr>
            <td>#<?= e((string) $j['id']) ?></td>
            <td><?= e((string) $j['landing_page']) ?></td>
            <td class="ld-journey" data-wrap>
              <?php $steps = $j['steps'] ?? []; ?>
              <?php if (empty($steps)): ?>
                <span class="muted">—</span>
              <?php else: ?>
                <?php foreach ($steps as $i => $step): ?><?= $i ? ' → ' : '' ?><b><?= e((string) $step) ?></b><?php endforeach; ?>
              <?php endif; ?>
            </td>
            <td class="muted"><time class="ld-local-time" datetime="<?= e((string) $j['started_at']) ?>" data-local-time><?= e((string) $j['started_at']) ?></time></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- 5. CAMPAIGN LINKS -->
<section class="ld-section" id="campaigns">
  <div class="ld-section-head">
  <h2>Kampaniyalar · jami <span class="pill"><?= count($data['campaigns'] ?? []) ?></span></h2>
  </div>
  <?php if (empty($data['campaigns'])): ?>
    <p class="ld-empty">Hali campaign link yo‘q. <a href="/admin/logsdash/campaigns/create">Birinchisini yarating →</a></p>
  <?php else: ?>
    <div class="ld-table-wrap" tabindex="0" role="region" aria-label="Gorizontal aylantiriladigan jadval">
      <table class="ld">
        <thead><tr><th>Qisqa havola</th><th>Nom</th><th>Maqsad</th><th>UTM</th><th>Status</th><th>Welcome</th><th>Bosishlar</th><th>Noyob</th><th>Amallar</th></tr></thead>
        <tbody>
        <?php foreach ($data['campaigns'] as $c): ?>
          <tr>
            <td>
              <span class="ld-short">
                <code>/r/<?= e((string) $c['code']) ?></code>
                <button type="button" class="ld-copy" data-copy="/r/<?= e((string) $c['code']) ?>">Nusxalash</button>
              </span>
            </td>
            <td><?= e((string) $c['name']) ?></td>
            <td><?= e((string) $c['target_url']) ?></td>
            <td class="muted"><?= e(trim(((string) $c['utm_source']) . ' / ' . ((string) $c['utm_medium']), ' /')) ?: '—' ?></td>
            <td><span class="ld-tag <?= e((string) $c['status']) ?>"><?= e((string) $c['status']) ?></span></td>
            <td><?= (int) $c['welcome_enabled'] === 1 ? '<span class="ld-tag active">ON</span>' : '<span class="ld-tag">off</span>' ?></td>
            <td><?= e((string) $c['clicks_count']) ?></td>
            <td><?= e((string) $c['unique_count']) ?></td>
            <td>
              <a class="ld-copy" href="/admin/logsdash/campaigns/edit?id=<?= e((string) $c['id']) ?>">Tahrirlash</a>
              <form class="inline" method="post" action="/admin/logsdash/campaigns/delete?id=<?= e((string) $c['id']) ?>" onsubmit="return confirm('Campaignni o‘chirib (disable) qo‘yamizmi?');">
                <?= Csrf::field() ?>
                <button type="submit" class="ld-copy danger">O‘chirish</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- 6. PAGE PERFORMANCE -->
<section class="ld-section" id="pages">
  <div class="ld-section-head">
  <h2>Sahifalar faoliyati <span class="pill">50 tagacha</span></h2>
  </div>
  <?php if (empty($data['pages'])): ?>
    <p class="ld-empty">Hali sahifa statistikasi yo‘q.</p>
  <?php else: ?>
    <?php $maxViews = max(1, (int) ($data['pages'][0]['views_count'] ?? 1)); ?>
    <div class="ld-table-wrap" tabindex="0" role="region" aria-label="Gorizontal aylantiriladigan jadval">
      <table class="ld">
        <thead><tr><th>Manzil</th><th>Ko‘rishlar</th><th></th><th>Noyob</th><th>O‘rtacha vaqt</th><th>Eng chuqur scroll</th><th>Yopilishlar</th><th>Bosishlar</th></tr></thead>
        <tbody>
        <?php foreach ($data['pages'] as $p): ?>
          <tr>
            <td><?= e((string) $p['path']) ?></td>
            <td><?= e((string) $p['views_count']) ?></td>
            <td><div class="ld-bar"><span style="width:<?= (int) round(((int) $p['views_count'] / $maxViews) * 100) ?>%"></span></div></td>
            <td><?= e((string) $p['unique_count']) ?></td>
            <td><?= e((string) round((float) $p['avg_time_seconds'])) ?>s</td>
            <td><?= e((string) $p['max_scroll_depth']) ?>%</td>
            <td><?= e((string) $p['exits_count']) ?></td>
            <td><?= e((string) $p['clicks_count']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- 7. CONTENT PERFORMANCE -->
<section class="ld-section" id="content">
  <div class="ld-section-head">
  <h2>Kontent faolligi</h2>
  </div>
  <div class="ld-table-wrap" tabindex="0" role="region" aria-label="Gorizontal aylantiriladigan jadval">
    <table class="ld">
      <thead><tr><th>Hodisa</th><th>Soni</th><th>Yetakchi sahifa</th></tr></thead>
      <tbody>
      <?php foreach (($data['content'] ?? []) as $row): ?>
        <tr>
          <td><?= e($eventLabels[$row['event_type']] ?? $row['event_type']) ?></td>
          <td><?= e((string) $row['count']) ?></td>
          <td><?= e((string) $row['top_target']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- 11. UX INSIGHTS -->
<section class="ld-section" id="insights">
  <div class="ld-section-head">
  <h2>Tahliliy kuzatuvlar <span class="pill">tanlangan davr</span></h2>
  </div>
  <ul class="ld-insights">
    <?php foreach (($data['insights'] ?? []) as $insight): ?>
      <li><?= e((string) $insight) ?></li>
    <?php endforeach; ?>
  </ul>
</section>

<!-- 10. VISITOR MEMORY -->
<section class="ld-section" id="memory">
  <div class="ld-section-head">
  <h2>Tashrifchi xotirasi <span class="pill">so‘nggi holat</span></h2>
  </div>
  <?php if (empty($data['memory'])): ?>
    <p class="ld-empty">Hali memory yozuvi yo‘q.</p>
  <?php else: ?>
    <div class="ld-table-wrap" tabindex="0" role="region" aria-label="Gorizontal aylantiriladigan jadval">
      <table class="ld">
        <thead><tr><th>Anonim ID</th><th>Kalit</th><th>Qiymat</th><th>Yangilangan vaqt</th></tr></thead>
        <tbody>
        <?php foreach ($data['memory'] as $m): ?>
          <tr>
            <td><code>V<?= (int)$m['visitor_id'] ?></code></td>
            <td><?= e((string) $m['memory_key']) ?></td>
            <td>
              <?php $memoryValue = (string) ($m['memory_value'] ?? ''); ?>
              <?php if ($isIsoInstant($memoryValue)): ?>
                <time class="ld-local-time" datetime="<?= e($memoryValue) ?>" data-local-time><?= e($memoryValue) ?></time>
              <?php else: ?>
                <span title="<?= e($memoryValue) ?>"><?= e($memoryValue) ?></span>
              <?php endif; ?>
            </td>
            <td class="muted"><time class="ld-local-time" datetime="<?= e((string) $m['updated_at']) ?>" data-local-time><?= e((string) $m['updated_at']) ?></time></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<p class="ld-footer-note">Vaqtlar saqlangan aniq vaqt nuqtasiga asoslanadi. Tashrifchining vaqt mintaqasi siz ko‘radigan sanani o‘zgartirmaydi. Qurilmangiz mintaqasi o‘zgarsa, ochiq sahifadagi vaqtlar qayta hisoblanadi; yangi loglarni olish uchun sahifani yangilang.</p>
</div>
<script type="module" src="<?= e(asset('/js/logsdash.js')) ?>"></script>
