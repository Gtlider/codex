<?php
/** @var array|null $campaign */
/** @var array $errors */
$isEdit = !empty($campaign['id']);
$action = $isEdit
    ? '/admin/logsdash/campaigns/update?id=' . e((string) $campaign['id'])
    : '/admin/logsdash/campaigns/store';
$val = static fn (string $key, $default = '') => e((string) ($campaign[$key] ?? $default));
$fmt = (string) ($campaign['welcome_format'] ?? 'plain');
$status = (string) ($campaign['status'] ?? 'active');
?>
<h1><?= $isEdit ? 'Campaign tahrirlash' : 'Campaign link yaratish' ?></h1>
<p class="muted"><a href="/admin/logsdash">← LogsDash</a></p>
<?php if ($errors): ?><div class="errors"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>

<form class="card" method="post" action="<?= $action ?>">
  <?= \App\Core\Csrf::field() ?>

  <label>Nom <span class="muted">(majburiy)</span></label>
  <input name="name" value="<?= $val('name') ?>" required>

  <label>Code <span class="muted">(short link: /r/CODE — bo‘sh = nomdan avtomatik)</span></label>
  <input name="code" value="<?= $val('code') ?>" placeholder="masalan: ig-bio, tg-post-crm">

  <label>Target URL <span class="muted">(faqat ichki path, masalan /coding/qalam-crm)</span></label>
  <input name="target_url" value="<?= $val('target_url', '/') ?>" required>

  <div class="grid">
    <div>
      <label>Status</label>
      <select name="status">
        <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>active</option>
        <option value="paused" <?= $status === 'paused' ? 'selected' : '' ?>>paused</option>
      </select>
    </div>
    <div>
      <label>UTM source</label>
      <input name="utm_source" value="<?= $val('utm_source') ?>" placeholder="instagram">
    </div>
    <div>
      <label>UTM medium</label>
      <input name="utm_medium" value="<?= $val('utm_medium') ?>" placeholder="bio">
    </div>
    <div>
      <label>UTM campaign</label>
      <input name="utm_campaign" value="<?= $val('utm_campaign') ?>" placeholder="crm_launch">
    </div>
    <div>
      <label>UTM term</label>
      <input name="utm_term" value="<?= $val('utm_term') ?>">
    </div>
    <div>
      <label>UTM content</label>
      <input name="utm_content" value="<?= $val('utm_content') ?>" placeholder="button_a">
    </div>
  </div>

  <hr style="margin:24px 0;border:0;border-top:1px solid #e5e7eb;">
  <h2 style="font-size:1.05rem;">Welcome dialog (personalizatsiya)</h2>
  <label class="mode-opt"><input type="checkbox" name="welcome_enabled" value="1" <?= !empty($campaign['welcome_enabled']) ? 'checked' : '' ?>> Welcome dialogni yoqish</label>

  <div class="grid">
    <div>
      <label>Format</label>
      <select name="welcome_format">
        <option value="plain" <?= $fmt === 'plain' ? 'selected' : '' ?>>plain</option>
        <option value="markdown" <?= $fmt === 'markdown' ? 'selected' : '' ?>>markdown</option>
        <option value="html" <?= $fmt === 'html' ? 'selected' : '' ?>>html (trusted admin)</option>
      </select>
    </div>
    <div>
      <label>Delay (ms)</label>
      <input name="welcome_delay_ms" type="number" min="0" max="10000" value="<?= $val('welcome_delay_ms', '600') ?>">
    </div>
  </div>

  <label>Welcome title</label>
  <input name="welcome_title" value="<?= $val('welcome_title') ?>" placeholder="Telegramdan kelganingiz uchun rahmat">

  <label>Welcome body</label>
  <textarea name="welcome_body" placeholder="Bu sahifa aynan shu post uchun tayyorlangan."><?= $val('welcome_body') ?></textarea>

  <div class="grid">
    <div>
      <label>Button matni</label>
      <input name="welcome_button_text" value="<?= $val('welcome_button_text') ?>" placeholder="Loyihani ko‘rish">
    </div>
    <div>
      <label>Button URL <span class="muted">(ichki path)</span></label>
      <input name="welcome_button_url" value="<?= $val('welcome_button_url') ?>" placeholder="/coding/qalam-crm">
    </div>
  </div>

  <label class="mode-opt"><input type="checkbox" name="welcome_show_once" value="1" <?= (!$isEdit || !empty($campaign['welcome_show_once'])) ? 'checked' : '' ?>> Faqat bir marta ko‘rsatilsin (show once)</label>

  <p style="margin-top:18px;"><button class="btn" type="submit">Saqlash</button> <a class="btn secondary" href="/admin/logsdash">Bekor qilish</a></p>
</form>
