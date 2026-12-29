import { formatLogTime } from './logsdash-time.js';

const zoneLabel = document.querySelector('[data-ld-zone]');
const lastUpdate = document.querySelector('[data-ld-rendered]');
const stamps = [...document.querySelectorAll('time[data-local-time]')];

function renderDeviceTimes() {
  // Browser/device zone, never a value from visitor analytics records.
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
  const now = new Date();
  for (const el of stamps) {
    const result = formatLogTime(el.getAttribute('datetime') || '', { now });
    if (!result) continue; // Preserve the original value for malformed legacy records.
    el.textContent = result.text;
    el.title = result.exact + (zone ? ' · ' + zone.replaceAll('_', ' ') : '');
    el.setAttribute('aria-label', el.title);
  }
  if (zoneLabel) {
    zoneLabel.textContent = 'Qurilmangiz vaqti: ' + (zone ? zone.replaceAll('_', ' ') : 'mahalliy vaqt');
  }
  if (lastUpdate) lastUpdate.textContent = 'Vaqtlar qurilmangizga moslandi';
}

renderDeviceTimes();
document.addEventListener('visibilitychange', () => {
  if (!document.hidden) renderDeviceTimes();
});
window.addEventListener('focus', renderDeviceTimes);
window.addEventListener('pageshow', renderDeviceTimes);
setInterval(renderDeviceTimes, 60_000);

// Campaign short links: only relative same-origin destinations can be copied.
document.querySelectorAll('[data-copy]').forEach((button) => {
  button.addEventListener('click', async () => {
    const path = button.getAttribute('data-copy') || '';
    if (!/^\/r\/[a-z0-9-]+$/.test(path) || !navigator.clipboard?.writeText) return;
    const before = button.textContent;
    try {
      await navigator.clipboard.writeText(location.origin + path);
      button.textContent = 'Nusxalandi ✓';
      setTimeout(() => { button.textContent = before; }, 1400);
    } catch {
      button.textContent = 'Nusxalab bo‘lmadi';
      setTimeout(() => { button.textContent = before; }, 1800);
    }
  });
});

// Deep links remain usable without JS. With JS only the selected report is mounted visually.
const sections = [...document.querySelectorAll('.ld-section')];
const links = [...document.querySelectorAll('.ld-jump-nav a')];
function selectReport() {
  const active = sections.find(s => '#' + s.id === location.hash) || sections[0];
  for (const section of sections) section.hidden = section !== active;
  for (const link of links) {
    if (link.hash === '#' + active.id) {
      link.setAttribute('aria-current', 'page');
      link.parentElement.scrollLeft = link.offsetLeft - link.parentElement.offsetLeft - 12;
    } else link.removeAttribute('aria-current');
  }
}
selectReport();
window.addEventListener('hashchange', () => {
  selectReport();
  document.querySelector('.ld-jump-nav').scrollIntoView({block:'start'});
});
document.querySelector('.ld-filters').addEventListener('submit', event => {
  event.currentTarget.action = '/admin/logsdash' + (links.find(a => a.hash === location.hash)?.hash || '');
});
for (const bar of document.querySelectorAll('[data-stamp]')) {
  const label = new Date(bar.dataset.stamp).toLocaleString('uz-UZ', {
    day:'numeric', month:'short', hour:'2-digit', minute:'2-digit'
  }) + ' dan · ' + bar.dataset.count + ' sessiya';
  bar.setAttribute('aria-label', label);
  const show = () => { document.querySelector('#ld-point').textContent = label; };
  for (const type of ['focus','pointerenter','click']) bar.addEventListener(type, show);
}

for (const table of document.querySelectorAll('table.ld')) {
  const headings = [...table.querySelectorAll('th')];
  const rows = [...table.tBodies[0].rows];
  for (const row of rows) {
    [...row.cells].forEach((cell, i) => { cell.dataset.label = headings[i].textContent || 'Ulush'; });
  }
  table.classList.add('ld-ready');
  if (rows.length <= 6) continue;
  const tools = document.createElement('div');
  tools.className = 'ld-tools';
  tools.innerHTML = '<input type="search" aria-label="Jadvaldan izlash" placeholder="Jadvaldan izlash…"><output></output><button type="button" class="ld-copy">CSV</button>';
  table.closest('.ld-table-wrap').before(tools);
  const search = tools.querySelector('input');
  const update = () => {
    const term = search.value.toLowerCase().trim();
    for (const row of rows) row.hidden = !row.textContent.toLowerCase().includes(term);
    tools.querySelector('output').textContent = rows.filter(r => !r.hidden).length + ' / ' + rows.length;
  };
  search.addEventListener('input',update);
  update();
  tools.querySelector('button').addEventListener('click', () => {
    const quote = value => '"' + value.trim().replace(/^[=+@-]/, "'$&").replaceAll('"','""') + '"';
    const csv = [...table.rows].filter(row => !row.hidden).map(row =>
      [...row.cells].map(cell => quote(cell.querySelector('time')?.dateTime || cell.textContent)).join(',')
    ).join('\r\n');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob(['\ufeff',csv], {type:'text/csv;charset=utf-8'}));
    a.download = 'logsdash-' + table.closest('section').id + '.csv';
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href),1000);
  });
}
