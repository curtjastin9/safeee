<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/partials/ui.php';
require_once __DIR__ . '/../includes/log_viewer.php';
require_once __DIR__ . '/partials.php';

$adminUser = require_role('admin', 'manager');
$conn = db();
$cols = lv_cols($conn);

/* ===================== helpers ===================== */
function mon_rows(mysqli $c, string $sql): array
{
    try {
        $r = $c->query($sql);
        return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
    } catch (Throwable $e) {
        error_log('[SafeTrade] monitor query failed: ' . $e->getMessage());
        return [];
    }
}
function mon_n(mysqli $c, string $sql): int
{
    return (int) (mon_rows($c, $sql)[0]['c'] ?? 0);
}
function mon_money(float $v): string
{
    return '₱' . number_format($v, $v >= 1000 ? 0 : 2);
}
function mon_initials(?string $f, ?string $l): string
{
    return strtoupper(mb_substr((string) $f, 0, 1) . mb_substr((string) $l, 0, 1)) ?: '?';
}
function mon_delta(int $now, int $prev): string
{
    if ($prev === 0) return $now > 0 ? '<b>New</b> activity vs. previous 24h' : 'No change vs. previous 24h';
    $p = (int) round(($now - $prev) / $prev * 100);
    $arrow = $p >= 0 ? '▲' : '▼';
    return '<b>' . $arrow . ' ' . abs($p) . '%</b> vs. previous 24h';
}

/** Smooth area chart (inline SVG). */
function mon_area(array $labels, array $vals, string $color = '#12634A'): string
{
    $W = 720; $H = 230; $pl = 34; $pr = 12; $pt = 14; $pb = 28;
    $n = count($vals);
    $max = max(1, max($vals));
    $top = max(4, (int) (ceil($max / 4) * 4));
    $x = fn(int $i): float => $pl + ($n > 1 ? $i * ($W - $pl - $pr) / ($n - 1) : 0);
    $y = fn(float $v): float => $H - $pb - ($v / $top) * ($H - $pt - $pb);
    $gid = 'mg' . substr(md5($color), 0, 6);
    $o = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" aria-label="Activity chart" style="display:block">';
    $o .= '<defs><linearGradient id="' . $gid . '" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="' . $color . '" stop-opacity=".30"/><stop offset="1" stop-color="' . $color . '" stop-opacity="0"/></linearGradient></defs>';
    for ($g = 0; $g <= 4; $g++) {
        $v = $top / 4 * $g;
        $yy = round($y($v), 1);
        $o .= '<line x1="' . $pl . '" x2="' . ($W - $pr) . '" y1="' . $yy . '" y2="' . $yy . '" stroke="#E4E9E6"' . ($g ? ' stroke-dasharray="4 4"' : '') . '/>';
        $o .= '<text x="' . ($pl - 8) . '" y="' . ($yy + 4) . '" text-anchor="end" font-size="11" fill="#8A958F">' . (int) round($v) . '</text>';
    }
    $pts = [];
    foreach ($vals as $i => $v) $pts[] = round($x($i), 1) . ',' . round($y((float) $v), 1);
    $o .= '<polygon fill="url(#' . $gid . ')" points="' . round($x(0), 1) . ',' . ($H - $pb) . ' ' . implode(' ', $pts) . ' ' . round($x($n - 1), 1) . ',' . ($H - $pb) . '"/>';
    $o .= '<polyline fill="none" stroke="' . $color . '" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" points="' . implode(' ', $pts) . '"/>';
    foreach ($vals as $i => $v) {
        $show = ($i % 4 === 0) || $i === $n - 1;
        $o .= '<circle cx="' . round($x($i), 1) . '" cy="' . round($y((float) $v), 1) . '" r="' . ($v > 0 ? 3.5 : 2) . '" fill="#fff" stroke="' . $color . '" stroke-width="2"><title>' . e($labels[$i] . ': ' . $v . ' event' . ($v === 1 ? '' : 's')) . '</title></circle>';
        if ($show) $o .= '<text x="' . round($x($i), 1) . '" y="' . ($H - 8) . '" text-anchor="middle" font-size="11" fill="#8A958F">' . e($labels[$i]) . '</text>';
    }
    return $o . '</svg>';
}

/** Horizontal bars. rows = [[label, value, color], ...] */
function mon_hbars(array $rows): string
{
    $max = max(1, max(array_column($rows, 1) ?: [1]));
    $o = '<div style="display:grid;gap:14px">';
    foreach ($rows as [$l, $v, $c]) {
        $o .= '<div><div style="display:flex;justify-content:space-between;font-size:13.5px;margin-bottom:6px"><span style="display:flex;align-items:center;gap:8px"><i style="width:10px;height:10px;border-radius:3px;background:' . $c . '"></i>' . e($l) . '</span><b>' . number_format((int) $v) . '</b></div>'
            . '<div class="ax-meter"><i style="width:' . ($v > 0 ? max(3, (int) round($v / $max * 100)) : 0) . '%;background:' . $c . '"></i></div></div>';
    }
    return $o . '</div>';
}

/* ===================== data ===================== */
$tx = mon_rows($conn, mon_tx_sql('COALESCE(t.quantity,1)'));
if (!$tx) $tx = mon_rows($conn, mon_tx_sql('1'));

function mon_tx_sql(string $qty): string
{
    return "SELECT t.id, t.status, t.created_at, t.meetup_date, t.meetup_time, t.meetup_location, $qty AS qty,
                   p.id AS pid, p.title, p.price, p.icon,
                   (SELECT pi.id FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.id ASC LIMIT 1) AS img,
                   t.buyer_id, t.seller_id,
                   bu.first_name bfn, bu.last_name bln, se.first_name sfn, se.last_name sln
            FROM transactions t
            JOIN products p ON p.id = t.product_id
            JOIN users bu ON bu.id = t.buyer_id
            JOIN users se ON se.id = t.seller_id
            WHERE t.status NOT IN ('completed','cancelled')
            ORDER BY t.created_at DESC LIMIT 100";
}

$stageDefs = [
    'negotiating'      => ['Negotiating',       '#2F62D8', 'info'],
    'meetup_proposed'  => ['Meet-up proposed',  '#D69A1E', 'warn'],
    'meetup_scheduled' => ['Meet-up scheduled', '#8E6BD8', 'info'],
    'confirmed'        => ['Item received',     '#12634A', 'good'],
    'disputed'         => ['Disputed',          '#C2412D', 'bad'],
];
$stageCount = array_fill_keys(array_keys($stageDefs), 0);
$valueInPlay = 0.0;
foreach ($tx as $t) {
    if (isset($stageCount[$t['status']])) $stageCount[$t['status']]++;
    $valueInPlay += (float) $t['price'] * max(1, (int) $t['qty']);
}
$activeTx   = count($tx);
$meetups    = $stageCount['meetup_proposed'] + $stageCount['meetup_scheduled'];
$doneToday  = mon_n($conn, "SELECT COUNT(*) c FROM transactions WHERE status='completed' AND completed_at >= CURDATE()");

$ev24   = mon_n($conn, "SELECT COUNT(*) c FROM audit_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");
$evPrev = mon_n($conn, "SELECT COUNT(*) c FROM audit_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR) AND created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)");
$people = mon_n($conn, "SELECT COUNT(DISTINCT actor_id) c FROM audit_logs WHERE actor_id IS NOT NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");

// hourly buckets (last 24 hours), labelled with MySQL's own clock
$nowTs = strtotime((string) (mon_rows($conn, 'SELECT NOW() n')[0]['n'] ?? date('Y-m-d H:i:s'))) ?: time();
$byAgo = [];
foreach (mon_rows($conn, "SELECT TIMESTAMPDIFF(HOUR, created_at, NOW()) ago, COUNT(*) c FROM audit_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) GROUP BY ago") as $r) $byAgo[(int) $r['ago']] = (int) $r['c'];
$hLabels = []; $hVals = [];
for ($ago = 23; $ago >= 0; $ago--) {
    $hLabels[] = date('gA', $nowTs - $ago * 3600);
    $hVals[]   = $byAgo[$ago] ?? 0;
}

// activity by type (24h)
$catTotals = [];
foreach (mon_rows($conn, "SELECT action, COUNT(*) c FROM audit_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) GROUP BY action") as $r) {
    [, $cl] = lv_category((string) $r['action']);
    $catTotals[$cl] = ($catTotals[$cl] ?? 0) + (int) $r['c'];
}
arsort($catTotals);
$palette = ['#12634A', '#2F62D8', '#D69A1E', '#8E6BD8', '#C2412D', '#3FB58A', '#8A958F'];
$catRows = []; $ci = 0;
foreach (array_slice($catTotals, 0, 7, true) as $l => $v) $catRows[] = [$l, $v, $palette[$ci++ % count($palette)]];

// recent feed
$feed = [];
try {
    $feed = lv_all($conn, lv_select($cols) . ' ORDER BY a.created_at DESC, a.id DESC LIMIT 40');
} catch (Throwable $e) {
    error_log('[SafeTrade] monitor feed failed: ' . $e->getMessage());
}
$feedCats = [];
foreach ($feed as $r) { [$k, $l] = lv_category((string) $r['action']); $feedCats[$k] = $l; }

$pageTitle = 'Monitor Activity · SafeTrade Admin';
$assetBase = '..';
require __DIR__ . '/../includes/partials/head.php';
?>
<style>
.mn-live{display:inline-flex;align-items:center;gap:8px;height:38px;padding:0 14px;border-radius:10px;border:1px solid var(--ax-line2);background:#fff;font-size:13px;font-weight:600;color:var(--ax-mute)}
.mn-dot{width:9px;height:9px;border-radius:50%;background:#12B76A;box-shadow:0 0 0 0 rgba(18,183,106,.55);animation:mnPulse 1.8s infinite}
.mn-live.off .mn-dot{background:#B7C0BB;animation:none}
@keyframes mnPulse{70%{box-shadow:0 0 0 8px rgba(18,183,106,0)}100%{box-shadow:0 0 0 0 rgba(18,183,106,0)}}
.mn-sw{position:relative;width:34px;height:20px;border-radius:99px;background:#CBD3CE;cursor:pointer;border:0;padding:0;transition:background .15s}
.mn-sw::after{content:"";position:absolute;top:2px;left:2px;width:16px;height:16px;border-radius:50%;background:#fff;transition:transform .15s;box-shadow:0 1px 3px rgba(0,0,0,.25)}
.mn-sw.on{background:#12634A}.mn-sw.on::after{transform:translateX(14px)}
.mn-sec{font-size:12px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:var(--ax-faint);margin:28px 0 14px}
.mn-prod{display:flex;align-items:center;gap:12px;min-width:0}
.mn-thumb{width:44px;height:44px;border-radius:10px;overflow:hidden;background:var(--ax-brand-l);display:flex;align-items:center;justify-content:center;font-size:21px;flex-shrink:0}
.mn-thumb img{width:100%;height:100%;object-fit:cover;display:block}
.mn-prod b{display:block;font-size:14px;font-weight:650;max-width:220px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mn-prod span{font-size:12.5px;color:var(--ax-faint)}
.mn-flow{display:flex;align-items:center;gap:8px;font-size:13.5px}
.mn-flow .ar{color:var(--ax-faint)}
.mn-stages{display:flex;gap:6px;margin-top:6px}
.mn-stages i{height:5px;flex:1;border-radius:99px;background:var(--ax-line)}
.mn-stages i.on{background:var(--ax-brand)}
.mn-card-sub{font-size:12.5px;color:var(--ax-faint);margin-top:3px}
.mn-card-t{padding:18px 22px 0}
.mn-card-t h3{font-size:16px;font-weight:700}
.mn-pad{padding:10px 18px 18px}
.mn-chips{display:flex;gap:8px;flex-wrap:wrap;padding:14px 22px;border-bottom:1px solid var(--ax-line)}
.mn-chips button{font:inherit;cursor:pointer}
.mn-empty-row{display:none}
</style>

<div class="admin-app">
  <?php render_admin_sidebar('monitor', $adminUser); ?>
  <main class="admin-main">

    <header class="ax-head">
      <div><h1>Monitor Activity</h1><p>Live trades and everything happening across SafeTrade right now.</p></div>
      <div class="ax-actions">
        <span class="mn-live" id="mnLive"><i class="mn-dot"></i><span>Live · updated <b id="mnTime"><?= e(date('g:i:s A')) ?></b></span>
          <button type="button" class="mn-sw on" id="mnSw" aria-label="Toggle auto-refresh" title="Auto-refresh every 30s"></button></span>
        <a class="ax-btn" href="monitor.php"><?= ax_svg('undo', 15) ?> Refresh</a>
        <a class="ax-btn" href="dashboard.php?tab=audit"><?= ax_svg('audit', 15) ?> Audit log</a>
      </div>
    </header>

    <!-- KPIs -->
    <section class="ax-kpis">
      <div class="ax-kpi"><div><div class="l">Active trades</div><div class="v"><?= number_format($activeTx) ?></div><div class="s"><b><?= number_format($stageCount['negotiating']) ?></b> negotiating now</div></div><div class="ax-ico blue"><?= ax_svg('swap', 20) ?></div></div>
      <div class="ax-kpi"><div><div class="l">Meet-ups pending</div><div class="v"><?= number_format($meetups) ?></div><div class="s">proposed or scheduled</div></div><div class="ax-ico gold"><?= ax_svg('clock', 20) ?></div></div>
      <div class="ax-kpi"><div><div class="l">Value in play</div><div class="v"><?= e(mon_money($valueInPlay)) ?></div><div class="s"><b><?= number_format($doneToday) ?></b> completed today</div></div><div class="ax-ico"><?= ax_svg('cash', 20) ?></div></div>
      <div class="ax-kpi"><div><div class="l">Events · 24h</div><div class="v"><?= number_format($ev24) ?></div><div class="s"><?= mon_delta($ev24, $evPrev) ?> · <?= number_format($people) ?> people</div></div><div class="ax-ico red"><?= ax_svg('pulse', 20) ?></div></div>
    </section>

    <!-- Charts -->
    <div class="ax-grid main-side">
      <div class="ax-card">
        <div class="mn-card-t"><h3>Platform activity · last 24 hours</h3><div class="mn-card-sub">Events recorded per hour (logins, listings, trades, moderation…)</div></div>
        <div class="mn-pad"><?= mon_area($hLabels, $hVals) ?></div>
      </div>
      <div class="ax-card">
        <div class="mn-card-t"><h3>Trade pipeline</h3><div class="mn-card-sub">Where active deals currently stand</div></div>
        <div class="ax-card-b">
          <?php
            $pRows = [];
            foreach ($stageDefs as $k => [$l, $c]) $pRows[] = [$l, $stageCount[$k], $c];
            echo $activeTx ? mon_hbars($pRows) : '<div class="ax-empty">' . ax_svg('swap', 34) . '<b>No active trades</b>New deals will appear here.</div>';
          ?>
        </div>
      </div>
    </div>

    <!-- Active trades -->
    <div class="mn-sec">Active transactions</div>
    <div class="ax-card">
      <div class="ax-card-h"><h3>Deals in progress</h3><span class="ax-muted"><?= number_format($activeTx) ?> open</span></div>
      <div class="ax-tw"><table class="ax-table">
        <thead><tr><th>Product</th><th>Buyer → Seller</th><th>Value</th><th>Stage</th><th>Meet-up</th><th>Started</th></tr></thead>
        <tbody>
        <?php if (!$tx): ?>
          <tr><td colspan="6"><div class="ax-empty"><?= ax_svg('swap', 34) ?><b>No active transactions</b>When a buyer starts a chat, the deal shows up here.</div></td></tr>
        <?php endif; ?>
        <?php foreach ($tx as $t):
          $qty = max(1, (int) $t['qty']);
          [$stLabel, , $stTone] = $stageDefs[$t['status']] ?? [ucwords(str_replace('_', ' ', (string) $t['status'])), '#8A958F', ''];
          $order = array_keys($stageDefs);
          $pos = array_search($t['status'], $order, true);
          $pos = $pos === false ? 0 : min($pos, 3);
          $buyer  = trim($t['bfn'] . ' ' . $t['bln']);
          $seller = trim($t['sfn'] . ' ' . $t['sln']); ?>
          <tr>
            <td><div class="mn-prod"><span class="mn-thumb"><?php if (!empty($t['img'])): ?><img src="<?= e(rtrim(BASE_URL, '/')) ?>/image.php?type=product&amp;id=<?= (int) $t['img'] ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?><?= e((string) $t['icon']) ?><?php endif; ?></span>
              <div><b title="<?= e((string) $t['title']) ?>"><?= e((string) $t['title']) ?></b><span>×<?= $qty ?> · <?= e(mon_money((float) $t['price'])) ?> each</span></div></div></td>
            <td><div class="mn-flow"><a href="user-detail.php?id=<?= (int) $t['buyer_id'] ?>"><b><?= e($buyer) ?></b></a><span class="ar">→</span><a href="user-detail.php?id=<?= (int) $t['seller_id'] ?>"><?= e($seller) ?></a></div></td>
            <td><b><?= e(mon_money((float) $t['price'] * $qty)) ?></b></td>
            <td><span class="ax-b <?= $stTone ?>"><?= e($stLabel) ?></span>
              <div class="mn-stages" title="Progress"><?php for ($i = 0; $i < 4; $i++): ?><i class="<?= $i <= $pos ? 'on' : '' ?>"></i><?php endfor; ?></div></td>
            <td class="ax-muted"><?php if (!empty($t['meetup_location']) || !empty($t['meetup_date'])): ?>
              <?= !empty($t['meetup_date']) ? e(date('M j', strtotime((string) $t['meetup_date']))) . ' ' : '' ?><?= e((string) ($t['meetup_time'] ?? '')) ?><br><?= ax_svg('pin', 12) ?> <?= e((string) ($t['meetup_location'] ?? '')) ?>
              <?php else: ?>—<?php endif; ?></td>
            <td style="white-space:nowrap"><b><?= e(date('M j, Y', strtotime((string) $t['created_at']))) ?></b><div class="ax-muted"><?= e(date('g:i A', strtotime((string) $t['created_at']))) ?> · <?= e(time_ago((string) $t['created_at'])) ?></div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>

    <!-- Activity -->
    <div class="mn-sec">Platform activity</div>
    <div class="ax-grid main-side">
      <div class="ax-card" style="margin-bottom:0">
        <div class="ax-card-h"><h3>Recent events</h3><a class="more" href="user-logs.php" style="font-size:13px;font-weight:650;color:var(--ax-brand)">Full logs →</a></div>
        <div class="mn-chips" id="mnChips">
          <button type="button" class="ax-chip on" data-cat="">All <em><?= count($feed) ?></em></button>
          <?php foreach ($feedCats as $k => $l): ?><button type="button" class="ax-chip" data-cat="<?= e($k) ?>"><?= e($l) ?></button><?php endforeach; ?>
        </div>
        <div class="ax-tw"><table class="ax-table" id="mnFeed">
          <thead><tr><th>Who</th><th>Activity</th><th>Target</th><th>IP</th><th>When</th></tr></thead>
          <tbody>
          <?php if (!$feed): ?><tr><td colspan="5"><div class="ax-empty"><?= ax_svg('pulse', 34) ?><b>No activity yet</b>Events appear as people use SafeTrade.</div></td></tr><?php endif; ?>
          <?php foreach ($feed as $r):
            [$ck, $cl, $ctone] = lv_category((string) $r['action']);
            $isSys = $r['actor_id'] === null;
            $nm = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
            $isAdm = in_array((string) ($r['role'] ?? ''), ['admin', 'manager'], true);
            $ts = strtotime((string) $r['created_at']) ?: 0;
            $tt = (string) ($r['ttype'] ?? ''); $ti = (string) ($r['tid'] ?? '');
            $target = ($tt === '' && ($ti === '' || $ti === '0')) ? '' : trim(ucfirst($tt) . ($ti !== '' && $ti !== '0' ? ' #' . $ti : '')); ?>
            <tr data-cat="<?= e($ck) ?>">
              <td><?php if ($isSys): ?><span class="ax-muted">System</span><?php else: ?>
                <div class="ax-person"><span class="ax-pav"><?= e(mon_initials($r['first_name'] ?? '', $r['last_name'] ?? '')) ?></span><div>
                  <b><a href="<?= $isAdm ? 'admin-logs.php' : 'user-logs.php' ?>?view=person&amp;uid=<?= (int) $r['actor_id'] ?>"><?= e($nm !== '' ? $nm : 'Deleted user') ?></a></b>
                  <small><?= e($isAdm ? ucfirst((string) $r['role']) : 'Member') ?></small></div></div><?php endif; ?></td>
              <td><b><?= e(lv_label((string) $r['action'])) ?></b><div style="margin-top:4px"><span class="ax-b <?= $ctone ?>"><?= e($cl) ?></span></div></td>
              <td><?php if ($tt === 'user' && ctype_digit($ti) && (int) $ti > 0): ?><a href="user-detail.php?id=<?= (int) $ti ?>"><?= e($target) ?></a><?php else: ?><?= $target !== '' ? e($target) : '<span class="ax-muted">—</span>' ?><?php endif; ?></td>
              <td class="ax-muted" style="white-space:nowrap"><?= e((string) ($r['ip_address'] ?: '—')) ?></td>
              <td style="white-space:nowrap"><b><?= e(time_ago((string) $r['created_at'])) ?></b><div class="ax-muted"><?= e(date('M j, g:i A', $ts)) ?></div></td>
            </tr>
          <?php endforeach; ?>
          <tr class="mn-empty-row" id="mnNone"><td colspan="5"><div class="ax-empty">No events of this type in the latest 40.</div></td></tr>
          </tbody>
        </table></div>
      </div>

      <div class="ax-card" style="margin-bottom:0">
        <div class="mn-card-t"><h3>Activity by type · 24h</h3><div class="mn-card-sub">What people are doing most</div></div>
        <div class="ax-card-b"><?= $catRows ? mon_hbars($catRows) : '<div class="ax-empty">' . ax_svg('pulse', 34) . '<b>Quiet day</b>No events in the last 24 hours.</div>' ?></div>
      </div>
    </div>

  </main>
</div>

<script>
(function () {
  // ---- feed filter chips ----
  var chips = document.querySelectorAll('#mnChips .ax-chip');
  var rows = document.querySelectorAll('#mnFeed tbody tr[data-cat]');
  var none = document.getElementById('mnNone');
  chips.forEach(function (c) {
    c.addEventListener('click', function () {
      chips.forEach(function (x) { x.classList.toggle('on', x === c); });
      var k = c.getAttribute('data-cat'), shown = 0;
      rows.forEach(function (r) {
        var ok = !k || r.getAttribute('data-cat') === k;
        r.style.display = ok ? '' : 'none';
        if (ok) shown++;
      });
      if (none) none.style.display = shown ? 'none' : 'table-row';
    });
  });

  // ---- auto refresh ----
  var KEY = 'safetrade_monitor_auto', sw = document.getElementById('mnSw'), live = document.getElementById('mnLive');
  var on = true;
  try { on = localStorage.getItem(KEY) !== '0'; } catch (e) {}
  function paint() { sw.classList.toggle('on', on); live.classList.toggle('off', !on); }
  paint();
  sw.addEventListener('click', function () {
    on = !on; paint();
    try { localStorage.setItem(KEY, on ? '1' : '0'); } catch (e) {}
  });
  setInterval(function () { if (on && !document.hidden) location.reload(); }, 30000);
})();
</script>
</body>
</html>
