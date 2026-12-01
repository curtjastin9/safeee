<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/partials/ui.php';
require_once __DIR__ . '/partials.php';

$adminUser = require_role('admin', 'manager');
$conn = db();

/* ===================== helpers ===================== */
function an_q(mysqli $c, string $sql, string $types = '', array $p = []): array
{
    try {
        $st = $c->prepare($sql);
        if ($types !== '') $st->bind_param($types, ...$p);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $rows;
    } catch (Throwable $e) {
        return [];
    }
}
function an_n(mysqli $c, string $sql): int
{
    try { return (int) ($c->query($sql)->fetch_assoc()['c'] ?? 0); } catch (Throwable $e) { return 0; }
}
function an_money(float $v): string
{
    return '₱' . number_format($v, $v >= 1000 ? 0 : 2);
}
function an_short(float $v): string
{
    if ($v >= 1000000) return round($v / 1000000, 1) . 'M';
    if ($v >= 1000) return round($v / 1000, 1) . 'k';
    return (string) round($v);
}

/** Area/line chart (inline SVG). */
function an_line(array $labels, array $vals, string $color = '#12634A', string $prefix = ''): string
{
    $W = 640; $H = 240; $pl = 46; $pr = 16; $pt = 16; $pb = 30;
    $n = count($vals);
    $max = max(1, max($vals));
    $step = $max <= 4 ? 1 : (int) ceil($max / 4);
    $top = $step * 4;
    if ($top < $max) $top = (int) (ceil($max / 4) * 4);
    $x = fn(int $i): float => $pl + ($n > 1 ? $i * ($W - $pl - $pr) / ($n - 1) : 0);
    $y = fn(float $v): float => $H - $pb - ($v / $top) * ($H - $pt - $pb);
    $o = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" style="display:block">';
    $o .= '<defs><linearGradient id="g' . md5($color . $prefix) . '" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="' . $color . '" stop-opacity=".28"/><stop offset="1" stop-color="' . $color . '" stop-opacity="0"/></linearGradient></defs>';
    for ($g = 0; $g <= 4; $g++) {
        $v = $top / 4 * $g; $yy = $y($v);
        $o .= '<line x1="' . $pl . '" x2="' . ($W - $pr) . '" y1="' . $yy . '" y2="' . $yy . '" stroke="#E4E9E6" stroke-dasharray="' . ($g ? '4 4' : '0') . '"/>';
        $o .= '<text x="' . ($pl - 8) . '" y="' . ($yy + 4) . '" text-anchor="end" font-size="11" fill="#8A958F">' . e($prefix . an_short($v)) . '</text>';
    }
    $pts = []; foreach ($vals as $i => $v) $pts[] = round($x($i), 1) . ',' . round($y((float) $v), 1);
    $o .= '<polygon fill="url(#g' . md5($color . $prefix) . ')" points="' . round($x(0), 1) . ',' . ($H - $pb) . ' ' . implode(' ', $pts) . ' ' . round($x($n - 1), 1) . ',' . ($H - $pb) . '"/>';
    $o .= '<polyline fill="none" stroke="' . $color . '" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" points="' . implode(' ', $pts) . '"/>';
    foreach ($vals as $i => $v) {
        $o .= '<circle cx="' . round($x($i), 1) . '" cy="' . round($y((float) $v), 1) . '" r="4" fill="#fff" stroke="' . $color . '" stroke-width="2"><title>' . e($labels[$i] . ': ' . $prefix . number_format((float) $v)) . '</title></circle>';
        $o .= '<text x="' . round($x($i), 1) . '" y="' . ($H - 8) . '" text-anchor="middle" font-size="11" fill="#8A958F">' . e($labels[$i]) . '</text>';
    }
    return $o . '</svg>';
}

/** Vertical bar chart (inline SVG). */
function an_bars(array $labels, array $vals, string $color = '#2F62D8'): string
{
    $W = 640; $H = 240; $pl = 40; $pr = 12; $pt = 16; $pb = 30;
    $n = max(1, count($vals));
    $max = max(1, max($vals));
    $top = max(4, (int) (ceil($max / 4) * 4));
    $bw = ($W - $pl - $pr) / $n;
    $o = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" style="display:block">';
    for ($g = 0; $g <= 4; $g++) {
        $v = $top / 4 * $g; $yy = $H - $pb - ($v / $top) * ($H - $pt - $pb);
        $o .= '<line x1="' . $pl . '" x2="' . ($W - $pr) . '" y1="' . $yy . '" y2="' . $yy . '" stroke="#E4E9E6" stroke-dasharray="' . ($g ? '4 4' : '0') . '"/>';
        $o .= '<text x="' . ($pl - 8) . '" y="' . ($yy + 4) . '" text-anchor="end" font-size="11" fill="#8A958F">' . an_short($v) . '</text>';
    }
    foreach ($vals as $i => $v) {
        $h = ($v / $top) * ($H - $pt - $pb);
        $bx = $pl + $i * $bw + $bw * .2;
        $o .= '<rect x="' . round($bx, 1) . '" y="' . round($H - $pb - $h, 1) . '" width="' . round($bw * .6, 1) . '" height="' . round($h, 1) . '" rx="5" fill="' . $color . '"><title>' . e($labels[$i] . ': ' . $v) . '</title></rect>';
        if ($v > 0) $o .= '<text x="' . round($bx + $bw * .3, 1) . '" y="' . round($H - $pb - $h - 5, 1) . '" text-anchor="middle" font-size="11" font-weight="700" fill="#0F1A15">' . $v . '</text>';
        $o .= '<text x="' . round($bx + $bw * .3, 1) . '" y="' . ($H - 8) . '" text-anchor="middle" font-size="11" fill="#8A958F">' . e($labels[$i]) . '</text>';
    }
    return $o . '</svg>';
}

/** Donut + legend. $items = [[label, value, color], ...] */
function an_donut(array $items, string $centerLabel): string
{
    $total = array_sum(array_column($items, 1));
    $o = '<div style="display:flex;align-items:center;gap:26px;flex-wrap:wrap">';
    $o .= '<svg viewBox="0 0 42 42" width="170" height="170" role="img"><circle cx="21" cy="21" r="15.9155" fill="none" stroke="#EEF1EF" stroke-width="5.5"/>';
    $off = 25;
    if ($total > 0) {
        foreach ($items as [$l, $v, $c]) {
            if ($v <= 0) continue;
            $pct = $v / $total * 100;
            $o .= '<circle cx="21" cy="21" r="15.9155" fill="none" stroke="' . $c . '" stroke-width="5.5" stroke-dasharray="' . round($pct, 2) . ' ' . round(100 - $pct, 2) . '" stroke-dashoffset="' . round($off, 2) . '"><title>' . e($l . ': ' . $v) . '</title></circle>';
            $off -= $pct;
        }
    }
    $o .= '<text x="21" y="21.5" text-anchor="middle" font-size="7" font-weight="800" fill="#0F1A15">' . number_format($total) . '</text>';
    $o .= '<text x="21" y="27" text-anchor="middle" font-size="3" fill="#8A958F">' . e($centerLabel) . '</text></svg>';
    $o .= '<div style="flex:1;min-width:160px;display:grid;gap:9px">';
    foreach ($items as [$l, $v, $c]) {
        $pct = $total > 0 ? round($v / $total * 100) : 0;
        $o .= '<div style="display:flex;align-items:center;gap:9px;font-size:13.5px"><i style="width:11px;height:11px;border-radius:4px;background:' . $c . '"></i><span style="flex:1">' . e($l) . '</span><b>' . number_format($v) . '</b><span class="ax-muted" style="width:38px;text-align:right">' . $pct . '%</span></div>';
    }
    return $o . '</div></div>';
}

/** Horizontal bars list. */
function an_hbars(array $rows, string $color = '#12634A'): string
{
    $max = max(1, max(array_column($rows, 1) ?: [1]));
    $o = '<div style="display:grid;gap:13px">';
    foreach ($rows as [$l, $v]) {
        $o .= '<div><div style="display:flex;justify-content:space-between;font-size:13.5px;margin-bottom:5px"><span>' . e($l) . '</span><b>' . number_format((int) $v) . '</b></div>'
            . '<div class="ax-meter"><i style="width:' . max(2, (int) round($v / $max * 100)) . '%;background:' . $color . '"></i></div></div>';
    }
    return $o . '</div>';
}

/* ===================== filters ===================== */
$curY = (int) date('Y');
$selYear  = max(2025, min($curY + 2, (int) ($_GET['year'] ?? $curY)));
$selMon   = max(1, min(12, (int) ($_GET['month'] ?? date('n'))));
$selMonth = sprintf('%04d-%02d', $selYear, $selMon);
$mkLabel  = date('F Y', strtotime($selMonth . '-01'));
$mNames   = [];
for ($m = 1; $m <= 12; $m++) $mNames[$m] = date('M', mktime(0, 0, 0, $m, 1));

/* ===================== data ===================== */
$totalUsers   = an_n($conn, "SELECT COUNT(*) c FROM users WHERE role='user'");
$activeUsers  = an_n($conn, "SELECT COUNT(*) c FROM users WHERE role='user' AND status='active'");
$pendingUsers = an_n($conn, "SELECT COUNT(*) c FROM users WHERE verification_status='pending'");
$bannedUsers  = an_n($conn, "SELECT COUNT(*) c FROM users WHERE status='banned'");
$suspUsers    = an_n($conn, "SELECT COUNT(*) c FROM users WHERE status='suspended'");
$totalTx      = an_n($conn, "SELECT COUNT(*) c FROM transactions");
$doneTx       = an_n($conn, "SELECT COUNT(*) c FROM transactions WHERE status='completed'");
$activeTx     = an_n($conn, "SELECT COUNT(*) c FROM transactions WHERE status NOT IN ('completed','cancelled')");
$cancelTx     = an_n($conn, "SELECT COUNT(*) c FROM transactions WHERE status IN ('cancelled','disputed')");
$listAll      = an_n($conn, "SELECT COUNT(*) c FROM products WHERE is_deleted=0");
$listActive   = an_n($conn, "SELECT COUNT(*) c FROM products WHERE is_deleted=0 AND is_draft=0 AND is_active=1");
$listSold     = an_n($conn, "SELECT COUNT(*) c FROM products WHERE is_deleted=0 AND is_draft=0 AND is_active=0");
$listDraft    = an_n($conn, "SELECT COUNT(*) c FROM products WHERE is_deleted=0 AND is_draft=1");
$listRemoved  = an_n($conn, "SELECT COUNT(*) c FROM products WHERE is_deleted=1");
$groups       = an_n($conn, "SELECT COUNT(*) c FROM groups");
$members      = an_n($conn, "SELECT COUNT(*) c FROM group_members WHERE status='approved'");
$openReports  = an_n($conn, "SELECT COUNT(*) c FROM reports WHERE status='open'");

$qty = 'COALESCE(t.quantity,1)';
$revTotal = (float) (an_q($conn, "SELECT COALESCE(SUM(p.price*$qty),0) s FROM transactions t JOIN products p ON p.id=t.product_id WHERE t.status='completed'")[0]['s'] ?? 0);
if (!$revTotal) $revTotal = (float) (an_q($conn, "SELECT COALESCE(SUM(p.price),0) s FROM transactions t JOIN products p ON p.id=t.product_id WHERE t.status='completed'")[0]['s'] ?? 0);

// yearly series
$salesM = array_fill(1, 12, 0); $revM = array_fill(1, 12, 0.0); $userM = array_fill(1, 12, 0); $listM = array_fill(1, 12, 0);
$rows = an_q($conn, "SELECT MONTH(t.completed_at) m, COUNT(*) c, SUM(p.price*$qty) r FROM transactions t JOIN products p ON p.id=t.product_id WHERE t.status='completed' AND YEAR(t.completed_at)=? GROUP BY m", 'i', [$selYear]);
if (!$rows) $rows = an_q($conn, "SELECT MONTH(t.completed_at) m, COUNT(*) c, SUM(p.price) r FROM transactions t JOIN products p ON p.id=t.product_id WHERE t.status='completed' AND YEAR(t.completed_at)=? GROUP BY m", 'i', [$selYear]);
foreach ($rows as $r) { $salesM[(int) $r['m']] = (int) $r['c']; $revM[(int) $r['m']] = (float) $r['r']; }
foreach (an_q($conn, "SELECT MONTH(created_at) m, COUNT(*) c FROM users WHERE role='user' AND YEAR(created_at)=? GROUP BY m", 'i', [$selYear]) as $r) $userM[(int) $r['m']] = (int) $r['c'];
foreach (an_q($conn, "SELECT MONTH(created_at) m, COUNT(*) c FROM products WHERE is_deleted=0 AND is_draft=0 AND YEAR(created_at)=? GROUP BY m", 'i', [$selYear]) as $r) $listM[(int) $r['m']] = (int) $r['c'];
$yearRev = array_sum($revM); $yearSales = array_sum($salesM); $yearUsers = array_sum($userM);

// month leaderboards
$mSales = (int) ($salesM[$selMon] ?? 0); $mRev = (float) ($revM[$selMon] ?? 0);
$sellers = an_q($conn, "SELECT u.id, u.first_name, u.last_name, u.email, COUNT(t.id) sales, SUM(p.price*$qty) revenue FROM transactions t JOIN users u ON u.id=t.seller_id JOIN products p ON p.id=t.product_id WHERE t.status='completed' AND DATE_FORMAT(t.completed_at,'%Y-%m')=? GROUP BY t.seller_id ORDER BY sales DESC, revenue DESC LIMIT 5", 's', [$selMonth]);
$buyers  = an_q($conn, "SELECT u.id, u.first_name, u.last_name, u.email, COUNT(t.id) purchases, SUM(p.price*$qty) spent FROM transactions t JOIN users u ON u.id=t.buyer_id JOIN products p ON p.id=t.product_id WHERE t.status='completed' AND DATE_FORMAT(t.completed_at,'%Y-%m')=? GROUP BY t.buyer_id ORDER BY purchases DESC, spent DESC LIMIT 5", 's', [$selMonth]);
$items   = an_q($conn, "SELECT p.id, p.title, p.icon, u.first_name, u.last_name, SUM($qty) units, SUM(p.price*$qty) revenue FROM transactions t JOIN products p ON p.id=t.product_id JOIN users u ON u.id=p.seller_id WHERE t.status='completed' AND DATE_FORMAT(t.completed_at,'%Y-%m')=? GROUP BY p.id ORDER BY units DESC, revenue DESC LIMIT 5", 's', [$selMonth]);
if (!$sellers && !$items) { // quantity column missing
    $q1 = 'COALESCE(1,1)';
}

$txStatus = an_q($conn, "SELECT status, COUNT(*) c FROM transactions GROUP BY status");
$statusColors = ['completed' => '#12634A', 'negotiating' => '#2F62D8', 'meetup_proposed' => '#D69A1E', 'meetup_scheduled' => '#8E6BD8', 'confirmed' => '#3FB58A', 'disputed' => '#C2412D', 'cancelled' => '#8A958F'];
$txItems = [];
foreach ($txStatus as $r) $txItems[] = [ucwords(str_replace('_', ' ', $r['status'])), (int) $r['c'], $statusColors[$r['status']] ?? '#5E6B64'];

$cats = an_q($conn, "SELECT CONCAT(c.icon,' ',c.name) n, COUNT(p.id) t FROM categories c LEFT JOIN products p ON p.category_id IN (SELECT id FROM categories x WHERE x.id=c.id OR x.parent_id=c.id) AND p.is_deleted=0 WHERE c.parent_id IS NULL GROUP BY c.id ORDER BY t DESC LIMIT 8");
$catRows = array_map(fn($r) => [$r['n'], (int) $r['t']], $cats);

$rating = an_q($conn, "SELECT rating, COUNT(*) c FROM feedback GROUP BY rating");
$rMap = array_fill(1, 5, 0); foreach ($rating as $r) $rMap[(int) $r['rating']] = (int) $r['c'];
$rTotal = array_sum($rMap); $rAvg = $rTotal ? array_sum(array_map(fn($k, $v) => $k * $v, array_keys($rMap), $rMap)) / $rTotal : 0;

$conv = $totalTx > 0 ? round($doneTx / $totalTx * 100) : 0;
$sellThrough = ($listSold + $listActive) > 0 ? round($listSold / ($listSold + $listActive) * 100) : 0;
$medals = ['🥇', '🥈', '🥉', '4', '5'];

$pageTitle = 'View Analytics · SafeTrade Admin';
$assetBase = '..';
require __DIR__ . '/../includes/partials/head.php';
?>
<style>
.an-sel{display:flex;gap:8px;align-items:center}
.an-card-t{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:18px 22px 0}
.an-card-t h3{font-size:16px;font-weight:700}.an-card-t p{font-size:12.5px;color:var(--ax-faint);margin-top:3px}
.an-big{font-size:26px;font-weight:780;letter-spacing:-.03em;text-align:right;line-height:1}
.an-big small{display:block;font-size:11.5px;font-weight:600;color:var(--ax-faint);letter-spacing:0;margin-top:5px}
.an-pad{padding:10px 18px 18px}
.an-sec{font-size:12px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:var(--ax-faint);margin:30px 0 14px}
.an-star{display:flex;align-items:center;gap:10px;font-size:13px;margin:7px 0}
.an-star span:first-child{width:28px;font-weight:700}.an-star .ax-meter{flex:1}.an-star b{width:30px;text-align:right}
.an-rank{font-size:18px;width:30px;text-align:center}
</style>
<div class="admin-app">
  <?php render_admin_sidebar('analytics', $adminUser); ?>
  <main class="admin-main">

    <header class="ax-head">
      <div><h1>View Analytics</h1><p>Sales, users, listings and activity — all in one clear view.</p></div>
      <form method="get" class="an-sel">
        <select class="ax-select" name="month" onchange="this.form.submit()">
          <?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>" <?= $m === $selMon ? 'selected' : '' ?>><?= e(date('F', mktime(0, 0, 0, $m, 1))) ?></option><?php endfor; ?>
        </select>
        <select class="ax-select" name="year" onchange="this.form.submit()">
          <?php for ($y = 2025; $y <= $curY + 2; $y++): ?><option value="<?= $y ?>" <?= $y === $selYear ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?>
        </select>
        <button type="button" class="ax-btn" onclick="window.print()"><?= ax_svg('print', 16) ?> Print</button>
      </form>
    </header>

    <!-- KPIs -->
    <section class="ax-kpis">
      <div class="ax-kpi"><div><div class="l">Total revenue</div><div class="v"><?= e(an_money($revTotal)) ?></div><div class="s"><b><?= e(an_money($yearRev)) ?></b> in <?= $selYear ?></div></div><div class="ax-ico"><?= ax_svg('cash', 20) ?></div></div>
      <div class="ax-kpi"><div><div class="l">Completed trades</div><div class="v"><?= number_format($doneTx) ?></div><div class="s"><b><?= $conv ?>%</b> of all transactions</div></div><div class="ax-ico blue"><?= ax_svg('swap', 20) ?></div></div>
      <div class="ax-kpi"><div><div class="l">Members</div><div class="v"><?= number_format($totalUsers) ?></div><div class="s"><b><?= number_format($activeUsers) ?></b> active · <?= number_format($pendingUsers) ?> pending</div></div><div class="ax-ico gold"><?= ax_svg('users', 20) ?></div></div>
      <div class="ax-kpi"><div><div class="l">Live listings</div><div class="v"><?= number_format($listActive) ?></div><div class="s"><b><?= $sellThrough ?>%</b> sell-through rate</div></div><div class="ax-ico"><?= ax_svg('cube', 20) ?></div></div>
    </section>

    <div class="an-sec">Trends · <?= $selYear ?></div>
    <div class="ax-grid c2">
      <div class="ax-card">
        <div class="an-card-t"><div><h3>Revenue per month</h3><p>Value of completed sales</p></div><div class="an-big"><?= e(an_money($yearRev)) ?><small>year total</small></div></div>
        <div class="an-pad"><?= an_line(array_values($mNames), array_values($revM), '#12634A', '₱') ?></div>
      </div>
      <div class="ax-card">
        <div class="an-card-t"><div><h3>Completed sales per month</h3><p>Number of finished trades</p></div><div class="an-big"><?= number_format($yearSales) ?><small>year total</small></div></div>
        <div class="an-pad"><?= an_line(array_values($mNames), array_values($salesM), '#2F62D8') ?></div>
      </div>
      <div class="ax-card">
        <div class="an-card-t"><div><h3>New members per month</h3><p>Registrations</p></div><div class="an-big"><?= number_format($yearUsers) ?><small>year total</small></div></div>
        <div class="an-pad"><?= an_bars(array_values($mNames), array_values($userM), '#D69A1E') ?></div>
      </div>
      <div class="ax-card">
        <div class="an-card-t"><div><h3>New listings per month</h3><p>Items posted</p></div><div class="an-big"><?= number_format(array_sum($listM)) ?><small>year total</small></div></div>
        <div class="an-pad"><?= an_bars(array_values($mNames), array_values($listM), '#8E6BD8') ?></div>
      </div>
    </div>

    <div class="an-sec">Breakdown</div>
    <div class="ax-grid c3">
      <div class="ax-card"><div class="an-card-t"><div><h3>Transactions</h3><p>By current status</p></div></div>
        <div class="ax-card-b"><?= $txItems ? an_donut($txItems, 'trades') : '<div class="ax-empty">No transactions yet.</div>' ?></div></div>
      <div class="ax-card"><div class="an-card-t"><div><h3>Listings</h3><p>By state</p></div></div>
        <div class="ax-card-b"><?= an_donut([['Active', $listActive, '#12634A'], ['Sold', $listSold, '#2F62D8'], ['Draft', $listDraft, '#D69A1E'], ['Removed', $listRemoved, '#C2412D']], 'listings') ?></div></div>
      <div class="ax-card"><div class="an-card-t"><div><h3>Members</h3><p>By account status</p></div></div>
        <div class="ax-card-b"><?= an_donut([['Active', $activeUsers, '#12634A'], ['Pending', $pendingUsers, '#D69A1E'], ['Suspended', $suspUsers, '#8E6BD8'], ['Banned', $bannedUsers, '#C2412D']], 'members') ?></div></div>
    </div>

    <div class="an-sec">Marketplace</div>
    <div class="ax-grid c2">
      <div class="ax-card"><div class="an-card-t"><div><h3>Listings by category</h3><p>Where sellers post the most</p></div></div>
        <div class="ax-card-b"><?= $catRows ? an_hbars($catRows) : '<div class="ax-empty">No listings yet.</div>' ?></div></div>
      <div class="ax-card"><div class="an-card-t"><div><h3>Trade ratings</h3><p>Feedback left after completed trades</p></div>
          <div class="an-big"><?= $rTotal ? number_format($rAvg, 2) . ' ★' : '—' ?><small><?= number_format($rTotal) ?> review<?= $rTotal === 1 ? '' : 's' ?></small></div></div>
        <div class="ax-card-b"><?php for ($s = 5; $s >= 1; $s--): $pc = $rTotal ? round($rMap[$s] / $rTotal * 100) : 0; ?>
          <div class="an-star"><span><?= $s ?>★</span><div class="ax-meter"><i style="width:<?= $pc ?>%;background:linear-gradient(90deg,#D69A1E,#F2C25B)"></i></div><b><?= $rMap[$s] ?></b></div>
        <?php endfor; ?></div></div>
    </div>

    <div class="an-sec">Leaderboard · <?= e($mkLabel) ?></div>
    <section class="ax-kpis" style="grid-template-columns:repeat(4,minmax(0,1fr))">
      <div class="ax-kpi"><div><div class="l">Sales this month</div><div class="v"><?= number_format($mSales) ?></div></div><div class="ax-ico blue"><?= ax_svg('swap', 20) ?></div></div>
      <div class="ax-kpi"><div><div class="l">Revenue this month</div><div class="v"><?= e(an_money($mRev)) ?></div></div><div class="ax-ico"><?= ax_svg('cash', 20) ?></div></div>
      <div class="ax-kpi"><div><div class="l">Groups</div><div class="v"><?= number_format($groups) ?></div><div class="s"><?= number_format($members) ?> members</div></div><div class="ax-ico gold"><?= ax_svg('group', 20) ?></div></div>
      <div class="ax-kpi"><div><div class="l">Open reports</div><div class="v"><?= number_format($openReports) ?></div></div><div class="ax-ico red"><?= ax_svg('alert', 20) ?></div></div>
    </section>

    <div class="ax-grid c3">
      <div class="ax-card"><div class="ax-card-h"><h3>🏅 Top sellers</h3></div><div class="ax-tw"><table class="ax-table"><thead><tr><th></th><th>Seller</th><th>Sales</th><th>Revenue</th></tr></thead><tbody>
        <?php if (!$sellers): ?><tr><td colspan="4"><div class="ax-empty">No completed sales this month.</div></td></tr><?php endif; ?>
        <?php foreach ($sellers as $i => $r): ?><tr><td class="an-rank"><?= $medals[$i] ?></td>
          <td><div class="ax-person"><span class="ax-pav"><?= e(strtoupper(substr($r['first_name'], 0, 1) . substr($r['last_name'], 0, 1))) ?></span><div><b><?= e($r['first_name'] . ' ' . $r['last_name']) ?></b></div></div></td>
          <td><b><?= (int) $r['sales'] ?></b></td><td><?= e(an_money((float) $r['revenue'])) ?></td></tr><?php endforeach; ?>
      </tbody></table></div></div>

      <div class="ax-card"><div class="ax-card-h"><h3>🔥 Top items</h3></div><div class="ax-tw"><table class="ax-table"><thead><tr><th></th><th>Item</th><th>Units</th><th>Revenue</th></tr></thead><tbody>
        <?php if (!$items): ?><tr><td colspan="4"><div class="ax-empty">No items sold this month.</div></td></tr><?php endif; ?>
        <?php foreach ($items as $i => $r): ?><tr><td class="an-rank"><?= $medals[$i] ?></td>
          <td><b><?= e(($r['icon'] ?? '') . ' ' . $r['title']) ?></b><div class="ax-muted">by <?= e($r['first_name'] . ' ' . $r['last_name']) ?></div></td>
          <td><b><?= (int) $r['units'] ?></b></td><td><?= e(an_money((float) $r['revenue'])) ?></td></tr><?php endforeach; ?>
      </tbody></table></div></div>

      <div class="ax-card"><div class="ax-card-h"><h3>🛒 Top buyers</h3></div><div class="ax-tw"><table class="ax-table"><thead><tr><th></th><th>Buyer</th><th>Orders</th><th>Spent</th></tr></thead><tbody>
        <?php if (!$buyers): ?><tr><td colspan="4"><div class="ax-empty">No purchases this month.</div></td></tr><?php endif; ?>
        <?php foreach ($buyers as $i => $r): ?><tr><td class="an-rank"><?= $medals[$i] ?></td>
          <td><div class="ax-person"><span class="ax-pav"><?= e(strtoupper(substr($r['first_name'], 0, 1) . substr($r['last_name'], 0, 1))) ?></span><div><b><?= e($r['first_name'] . ' ' . $r['last_name']) ?></b></div></div></td>
          <td><b><?= (int) $r['purchases'] ?></b></td><td><?= e(an_money((float) $r['spent'])) ?></td></tr><?php endforeach; ?>
      </tbody></table></div></div>
    </div>

    <div class="ax-card" style="margin-top:22px"><div class="ax-card-h"><h3>📅 Month-by-month summary · <?= $selYear ?></h3></div><div class="ax-tw"><table class="ax-table">
      <thead><tr><th>Month</th><th>Completed sales</th><th>Revenue</th><th>New members</th><th>New listings</th></tr></thead><tbody>
      <?php for ($m = 1; $m <= 12; $m++): ?>
        <tr<?= $m === $selMon ? ' style="background:#F2F8F4"' : '' ?>><td><b><?= e(date('F', mktime(0, 0, 0, $m, 1))) ?></b></td><td><?= $salesM[$m] ?></td><td><?= e(an_money($revM[$m])) ?></td><td><?= $userM[$m] ?></td><td><?= $listM[$m] ?></td></tr>
      <?php endfor; ?>
      </tbody></table></div></div>

  </main>
</div>
</body>
</html>
