<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Sales Report — admin.
 * Overview with profit/margin, trend, products, categories,
 * manufacturers, customers, cashiers, tenders, orders, CSV
 * export and print. Original code; read-only reporting.
 */
require 'includes/application_top.php';
require_once __DIR__ . '/includes/classes/ZenxSalesReportManager.php';

// Never let a browser or proxy serve a stale copy of this page.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

function zsr_e($v) { return ZenxSalesReportManager::e($v); }
function zsr_m($v) { return ZenxSalesReportManager::money($v); }

function zsr_money_short($v): string
{
    $v = (float)$v;
    $sign = $v < 0 ? '-' : '';
    $a = abs($v);
    if ($a >= 1000000) return $sign . '$' . number_format($a / 1000000, 1) . 'M';
    if ($a >= 1000) return $sign . '$' . number_format($a / 1000, 1) . 'k';
    return $sign . '$' . number_format($a, 0);
}

/** Sales trend column chart (gross bars + orders line), self-contained SVG. */
function zsr_chart_trend(array $trend, string $group): string
{
    if (empty($trend)) return '<p class="zsr-note">No sales in this period to graph.</p>';
    $w = 960; $h = 340; $l = 72; $r = 52; $top = 28; $bottom = 58;
    $cw = $w - $l - $r; $ch = $h - $top - $bottom;
    $maxGross = max(1.0, ...array_map(fn($row) => (float)$row['gross'], $trend));
    $maxOrders = max(1, ...array_map(fn($row) => (int)$row['orders'], $trend));
    $n = count($trend);
    $slot = $cw / max(1, $n);
    $barW = max(2.0, min(46.0, $slot * 0.62));
    $labelEvery = max(1, (int)ceil($n / 12));
    $out = '<div class="zsr-chart"><div class="zsr-chart-title">Gross sales by ' . zsr_e($group)
        . ' <span class="zsr-legend"><i style="background:#1f6f43"></i>Gross'
        . ' <i style="background:#e07b24"></i>Orders</span></div>';
    $out .= '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Gross sales trend chart" preserveAspectRatio="xMidYMid meet">';
    for ($i = 0; $i <= 4; $i++) {
        $y = $top + $ch - ($ch * $i / 4);
        $out .= '<line x1="' . $l . '" y1="' . $y . '" x2="' . ($w - $r) . '" y2="' . $y . '" class="zsr-grid"/>'
            . '<text x="' . ($l - 8) . '" y="' . ($y + 4) . '" text-anchor="end" class="zsr-axis">'
            . zsr_e(zsr_money_short($maxGross * $i / 4)) . '</text>';
    }
    $points = [];
    foreach ($trend as $i => $row) {
        $cx = $l + $slot * $i + $slot / 2;
        $bh = $ch * max(0.0, (float)$row['gross']) / $maxGross;
        $tip = $row['bucket'] . ' — ' . zsr_m($row['gross']) . ' gross, ' . $row['orders'] . ' orders';
        $out .= '<rect class="zsr-tip" data-tip="' . zsr_e($tip) . '" x="' . round($cx - $barW / 2, 1) . '" y="' . round($top + $ch - $bh, 1)
            . '" width="' . round($barW, 1) . '" height="' . round($bh, 1) . '" rx="2" fill="#1f6f43">'
            . '<title>' . zsr_e($tip) . '</title></rect>';
        $oy = $top + $ch - ($ch * (int)$row['orders'] / $maxOrders);
        $points[] = round($cx, 1) . ',' . round($oy, 1);
        if ($i % $labelEvery === 0 || $i === $n - 1) {
            $out .= '<text x="' . round($cx, 1) . '" y="' . ($h - 34) . '" text-anchor="middle" class="zsr-axis">'
                . zsr_e($row['bucket']) . '</text>';
        }
    }
    if ($n > 1) {
        $out .= '<polyline points="' . implode(' ', $points) . '" fill="none" stroke="#e07b24" stroke-width="2.5"/>';
    }
    foreach ($trend as $i => $row) {
        $cx = $l + $slot * $i + $slot / 2;
        $oy = $top + $ch - ($ch * (int)$row['orders'] / $maxOrders);
        $tip = $row['bucket'] . ' — ' . zsr_m($row['gross']) . ' gross, ' . $row['orders'] . ' orders';
        // Big invisible hit area so the dot is easy to hover/tap; tooltip shows price + orders.
        $out .= '<circle class="zsr-tip zsr-dot-hit" data-tip="' . zsr_e($tip) . '" cx="' . round($cx, 1)
            . '" cy="' . round($oy, 1) . '" r="14" fill="transparent"><title>' . zsr_e($tip) . '</title></circle>'
            . '<circle class="zsr-dot" cx="' . round($cx, 1) . '" cy="' . round($oy, 1)
            . '" r="4.5" fill="#e07b24" stroke="#fff" stroke-width="1.5" pointer-events="none"/>';
    }
    $out .= '<text x="' . ($w - $r + 8) . '" y="' . ($top + 4) . '" class="zsr-axis">' . $maxOrders . '</text>'
        . '<text x="' . ($w - $r + 8) . '" y="' . ($top + $ch) . '" class="zsr-axis">0</text>';
    return $out . '</svg></div>';
}

/**
 * Horizontal bar chart. $series = [[key, label, color], ...].
 * Top $limit rows shown; the rest are combined as Other.
 */
function zsr_chart_bars(string $title, array $rows, string $labelKey, array $series, int $limit = 10, bool $share = false): string
{
    $rows = array_values(array_filter($rows, fn($row) => trim((string)($row[$labelKey] ?? '')) !== ''));
    if (empty($rows)) return '';
    if (count($rows) > $limit) {
        $other = [$labelKey => 'Other (' . (count($rows) - $limit) . ')'];
        foreach ($series as [$key]) {
            $other[$key] = array_sum(array_map(fn($row) => (float)($row[$key] ?? 0), array_slice($rows, $limit)));
        }
        $rows = array_merge(array_slice($rows, 0, $limit), [$other]);
    }
    $max = 1.0;
    foreach ($rows as $row) foreach ($series as [$key]) $max = max($max, abs((float)($row[$key] ?? 0)));
    $total = 0.0;
    if ($share) foreach ($rows as $row) $total += max(0.0, (float)($row[$series[0][0]] ?? 0));
    $legend = '';
    if (count($series) > 1) {
        $legend = ' <span class="zsr-legend">';
        foreach ($series as [, $label, $color]) $legend .= '<i style="background:' . zsr_e($color) . '"></i>' . zsr_e($label) . ' ';
        $legend .= '</span>';
    }
    $out = '<div class="zsr-chart"><div class="zsr-chart-title">' . zsr_e($title) . $legend . '</div>';
    foreach ($rows as $row) {
        $out .= '<div class="zsr-chart-row"><div class="zsr-chart-label" title="' . zsr_e($row[$labelKey]) . '">'
            . zsr_e($row[$labelKey]) . '</div><div class="zsr-chart-bars">';
        foreach ($series as [$key, $label, $color]) {
            $value = (float)($row[$key] ?? 0);
            $pct = min(100.0, 100.0 * abs($value) / $max);
            $shareText = ($share && $total > 0) ? ' (' . number_format(100.0 * max(0.0, $value) / $total, 1) . '%)' : '';
            $out .= '<div class="zsr-chart-line"><div class="zsr-chart-track">'
                . '<div class="zsr-chart-fill" style="width:' . round($pct, 2) . '%;background:'
                . zsr_e($value < 0 ? '#b00020' : $color) . '"></div></div>'
                . '<div class="zsr-chart-value">' . zsr_e(zsr_m($value) . $shareText) . '</div></div>';
        }
        $out .= '</div></div>';
    }
    return $out . '</div>';
}

$f = ZenxSalesReportManager::filters($_GET);
$tab = (string)($_GET['tab'] ?? 'overview');
$tabs = ['overview' => 'Overview', 'products' => 'Products', 'categories' => 'Categories',
    'manufacturers' => 'Manufacturers', 'customers' => 'Customers', 'cashiers' => 'Cashiers',
    'tenders' => 'Tenders', 'orders' => 'Orders', 'settings' => 'Settings'];
if (!isset($tabs[$tab])) $tab = 'overview';

if (($_GET['action'] ?? '') === 'export') {
    $report = (string)($_GET['report'] ?? 'overview');
    $rows = ZenxSalesReportManager::exportRows($report, $f);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="zenx-sales-' . preg_replace('/[^a-z_]/', '', $report)
        . '-' . $f['from'] . '-to-' . $f['to'] . '.csv"');
    $out = fopen('php://output', 'w');
    if (!empty($rows)) {
        fputcsv($out, array_keys($rows[0]));
        foreach ($rows as $row) fputcsv($out, $row);
    } else {
        fputcsv($out, ['no rows']);
    }
    fclose($out);
    exit;
}

if (($_GET['action'] ?? '') === 'accounting') {
    $format = (string)($_GET['format'] ?? 'generic');
    if (!in_array($format, ['quickbooks_iif', 'quickbooks_csv', 'xero', 'wave', 'freshbooks', 'sage', 'generic'], true)) {
        $format = 'generic';
    }
    $entries = ZenxSalesReportManager::accountingJournal($f);
    [$ext, $contentType, $contents] = ZenxSalesReportManager::formatAccounting($format, $entries, $f);
    header('Content-Type: ' . $contentType);
    header('Content-Disposition: attachment; filename="zenx-sales-' . $format
        . '-' . $f['from'] . '-to-' . $f['to'] . '.' . $ext . '"');
    echo $contents;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'settings') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken'])
        || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        $messageStack->add_session('Security token mismatch', 'error');
    } else {
        $boolKeys = ['ZENX_SALES_REPORT_ENABLED'];
        foreach ($boolKeys as $key) {
            $val = (($_POST[$key] ?? '') === 'true') ? 'true' : 'false';
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='$val', last_modified=NOW()"
                . " WHERE configuration_key='$key'");
        }
        $excluded = preg_replace('/[^0-9,]/', '', (string)($_POST['ZENX_SALES_REPORT_EXCLUDED_STATUSES'] ?? ''));
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='" . zen_db_input($excluded)
            . "', last_modified=NOW() WHERE configuration_key='ZENX_SALES_REPORT_EXCLUDED_STATUSES'");
        $low = max(0, min(100, (float)($_POST['ZENX_SALES_REPORT_LOW_MARGIN'] ?? 10)));
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='" . $low
            . "', last_modified=NOW() WHERE configuration_key='ZENX_SALES_REPORT_LOW_MARGIN'");
        $granularity = (($_POST['ZENX_SALES_REPORT_ACCT_GRANULARITY'] ?? 'daily') === 'period') ? 'period' : 'daily';
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='$granularity'"
            . ", last_modified=NOW() WHERE configuration_key='ZENX_SALES_REPORT_ACCT_GRANULARITY'");
        $xeroTax = trim((string)($_POST['ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE'] ?? 'Tax Exempt'));
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='" . zen_db_input($xeroTax)
            . "', last_modified=NOW() WHERE configuration_key='ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE'");
        foreach (ZenxSalesReportManager::accountingAccountDefaults() as $key => $def) {
            $name = trim((string)($_POST['acct_name_' . $key] ?? ''));
            $code = trim((string)($_POST['acct_code_' . $key] ?? ''));
            if ($name === '') $name = $def[1];
            if ($code === '') $code = $def[2];
            $configKey = 'ZENX_SALES_REPORT_ACCT_' . strtoupper($key);
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='"
                . zen_db_input($name . '|' . $code) . "', last_modified=NOW()"
                . " WHERE configuration_key='$configKey'");
        }
        $messageStack->add_session('zenX Sales Report settings saved', 'success');
    }
    zen_redirect(zen_href_link(FILENAME_ZENX_SALES_REPORT, 'tab=settings'));
}

function zsr_query(array $f, array $extra = []): string
{
    $q = ['preset' => $f['preset'], 'from' => $f['from'], 'to' => $f['to'],
        'channel' => $f['channel'], 'group' => $f['group'],
        'manufacturer_id' => $f['manufacturer_id'], 'category_id' => $f['category_id'],
        'search' => $f['search']];
    foreach ($f['statuses'] as $s) $q['statuses'][] = $s;
    return http_build_query(array_merge($q, $extra));
}

$lowMargin = (float)ZenxSalesReportManager::setting('ZENX_SALES_REPORT_LOW_MARGIN', '10');
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
/* Explicit text colours on every light surface: a dark admin theme sets
   near-white body text, which was white-on-white on these cards/filters. */
.zsr-tabs{margin:12px 0}.zsr-tabs a{display:inline-block;padding:10px 16px;margin:0 6px 6px 0;border:1px solid #888;border-radius:8px;text-decoration:none;font-size:15px;color:#212529;background:#fff}
.zsr-tabs a.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
.zsr-filters{background:#f4f4f4;color:#212529;border:1px solid #ccc;border-radius:8px;padding:12px;margin-bottom:14px}
.zsr-filters label{margin-right:14px;font-size:14px;color:#212529;background:transparent}
.zsr-filters input,.zsr-filters select,.zsr-settings input,.zsr-settings select{padding:7px;font-size:14px;background:#fff;color:#212529;border:1px solid #999;border-radius:4px;color-scheme:light}
.zsr-filters input::placeholder{color:#6c757d}
.zsr-cards{display:flex;flex-wrap:wrap;gap:10px;margin-bottom:14px}
.zsr-card{border:1px solid #ccc;border-radius:8px;padding:12px 16px;min-width:160px;background:#fff;color:#212529}
.zsr-card .v{font-size:24px;font-weight:700;color:#212529}.zsr-card .k{font-size:13px;color:#555}
.zsr-card .d{font-size:12px}.up{color:#1f6f43}.down{color:#b00020}
table.zsr{border-collapse:collapse;width:100%;margin-bottom:18px;background:#fff;color:#212529}
table.zsr th,table.zsr td{border:1px solid #ddd;padding:7px 9px;text-align:right;font-size:14px;color:#212529;background:transparent}
table.zsr th{background:#eee;color:#212529}table.zsr td:first-child,table.zsr th:first-child{text-align:left}
tr.low td{background:#fff3e0}.zsr-bar{background:#1f6f43;height:14px;min-width:2px}
.zsr-note{color:#555;font-size:13px;margin:8px 0}
.zsr-filters .zsr-note{color:#444}

.zsr-chart{border:1px solid #ccc;border-radius:8px;background:#fff;color:#212529;padding:14px 16px;margin:0 0 18px}
.zsr-chart-title{font-size:16px;font-weight:700;margin-bottom:10px;color:#212529}
.zsr-chart svg{width:100%;height:auto;display:block}
.zsr-grid{stroke:#e2e2e2;stroke-width:1}.zsr-axis{font-size:12px;fill:#555}
.zsr-legend{font-size:13px;font-weight:400;color:#555;margin-left:10px}
.zsr-legend i{display:inline-block;width:12px;height:12px;border-radius:2px;margin:0 4px 0 8px;vertical-align:-1px}
.zsr-chart-row{display:flex;gap:12px;align-items:flex-start;margin:7px 0}
.zsr-chart-label{flex:0 0 230px;max-width:230px;font-size:13px;line-height:1.25;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;padding-top:1px}
.zsr-chart-bars{flex:1;min-width:0}
.zsr-chart-line{display:flex;gap:10px;align-items:center;margin:2px 0}
.zsr-chart-track{flex:1;height:15px;background:#eef1ee;border-radius:3px;overflow:hidden}
.zsr-chart-fill{height:100%;min-width:2px;border-radius:3px}
.zsr-chart-value{flex:0 0 150px;font-size:13px;font-weight:600}
@media(max-width:760px){.zsr-chart-label{flex-basis:118px;max-width:118px}.zsr-chart-value{flex-basis:104px;font-size:12px}}
.zsr-tip{cursor:pointer}.zsr-dot-hit:hover+.zsr-dot{r:7}
#zsr-tooltip{position:fixed;z-index:9999;display:none;pointer-events:none;background:#222;color:#fff;
font-size:14px;font-weight:600;padding:7px 11px;border-radius:6px;box-shadow:0 2px 8px rgba(0,0,0,.35);white-space:nowrap}
/* zenX Admin dark mode (body.zenx-dark): same palette as the admin skin,
   so cards/inputs/charts/tables go dark with light text instead of
   light surfaces carrying the theme's near-white text. */
body.zenx-dark .zsr-tabs a{background:#232b36;color:#e8eef6;border-color:#3a4452}
body.zenx-dark .zsr-tabs a.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
body.zenx-dark .zsr-filters{background:#1e242e;color:#e8eef6;border-color:#333c48}
body.zenx-dark .zsr-filters label{color:#e8eef6;background:transparent}
body.zenx-dark .zsr-filters input,body.zenx-dark .zsr-filters select,
body.zenx-dark .zsr-settings input,body.zenx-dark .zsr-settings select{background:#232b36;color:#f1f5f9;border-color:#3a4452;color-scheme:dark}
body.zenx-dark .zsr-filters input::placeholder{color:#93a3b5}
body.zenx-dark .zsr-card{background:#1e242e;color:#e8eef6;border-color:#333c48}
body.zenx-dark .zsr-card .v{color:#f2f6fb}
body.zenx-dark .zsr-card .k{color:#9aa7b5}
body.zenx-dark .up{color:#4cc38a}body.zenx-dark .down{color:#ff7b72}
body.zenx-dark table.zsr{background:#1e242e;color:#e8eef6}
body.zenx-dark table.zsr th{background:#2a333f;color:#f2f6fb;border-color:#333c48}
body.zenx-dark table.zsr td{color:#e8eef6;border-color:#333c48}
body.zenx-dark tr.low td{background:#4a3520}
body.zenx-dark .zsr-note,body.zenx-dark .zsr-filters .zsr-note{color:#b6c2d2}
body.zenx-dark .zsr-chart{background:#1e242e;color:#e8eef6;border-color:#333c48}
body.zenx-dark .zsr-chart-title{color:#f2f6fb}
body.zenx-dark .zsr-grid{stroke:#333c48}
body.zenx-dark .zsr-axis{fill:#9aa7b5}
body.zenx-dark .zsr-legend{color:#b6c2d2}
body.zenx-dark .zsr-chart-track{background:#2a333f}
@media print{.zsr-chart{break-inside:avoid}#zsr-tooltip{display:none!important}}
@media print{.zsr-tabs,.zsr-filters,.zsr-noprint{display:none}
body.zenx-dark .zsr-card,body.zenx-dark .zsr-chart,body.zenx-dark table.zsr{background:#fff;color:#212529}
body.zenx-dark .zsr-card .v,body.zenx-dark .zsr-chart-title{color:#212529}
body.zenx-dark table.zsr th{background:#eee;color:#212529}
body.zenx-dark table.zsr td{color:#212529}
body.zenx-dark .zsr-note{color:#555}}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid"><h1>zenX Sales Report <small style="font-size:14px;color:#888">v1.2.5</small></h1>
<div class="zsr-tabs">
<?php foreach ($tabs as $key => $label): ?>
<a class="<?php echo $key === $tab ? 'on' : ''; ?>"
   href="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT, zsr_query($f, ['tab' => $key])); ?>"><?php echo zsr_e($label); ?></a>
<?php endforeach; ?>
</div>

<form class="zsr-filters" method="get" action="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT); ?>">
<input type="hidden" name="cmd" value="zenx_sales_report">
<input type="hidden" name="tab" value="<?php echo zsr_e($tab); ?>">
<label>Period <select name="preset" id="zsr-preset">
<?php foreach (['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', 'lastweek' => 'Last week',
    'month' => 'This month', 'lastmonth' => 'Last month', 'year' => 'This year', 'all' => 'All time',
    'custom' => 'Custom'] as $k => $label): ?>
<option value="<?php echo $k; ?>"<?php echo $f['preset'] === $k ? ' selected' : ''; ?>><?php echo $label; ?></option>
<?php endforeach; ?></select></label>
<label>From <input type="date" name="from" id="zsr-from" value="<?php echo zsr_e($f['from']); ?>"></label>
<label>To <input type="date" name="to" id="zsr-to" value="<?php echo zsr_e($f['to']); ?>"></label>
<script>
(function () {
    var preset = document.getElementById('zsr-preset');
    var from = document.getElementById('zsr-from');
    var to = document.getElementById('zsr-to');
    if (!preset || !from || !to) return;
    var ranges = <?php echo json_encode(ZenxSalesReportManager::presetRanges()); ?>;
    // Picking a period fills From/To with that period's dates.
    preset.addEventListener('change', function () {
        if (ranges[preset.value]) {
            from.value = ranges[preset.value][0];
            to.value = ranges[preset.value][1];
        }
    });
    // Editing From/To by hand switches Period to Custom, so the
    // typed dates are what Run report uses.
    [from, to].forEach(function (el) {
        el.addEventListener('change', function () { preset.value = 'custom'; });
        el.addEventListener('input', function () { preset.value = 'custom'; });
    });
})();
</script>
<label>Channel <select name="channel">
<?php foreach (['all' => 'All channels', 'online' => 'Online', 'zenx_pos' => 'zenX POS',
    'legacy_pos' => 'Legacy POS'] as $k => $label): ?>
<option value="<?php echo $k; ?>"<?php echo $f['channel'] === $k ? ' selected' : ''; ?>><?php echo $label; ?></option>
<?php endforeach; ?></select></label>
<label>Manufacturer <select name="manufacturer_id"><option value="0">All</option>
<?php foreach (ZenxSalesReportManager::manufacturers() as $id => $name): ?>
<option value="<?php echo $id; ?>"<?php echo $f['manufacturer_id'] === $id ? ' selected' : ''; ?>><?php echo zsr_e($name); ?></option>
<?php endforeach; ?></select></label>
<label>Search <input type="text" name="search" value="<?php echo zsr_e($f['search']); ?>" placeholder="order #, name, email"></label>
<label>Trend <select name="group">
<?php foreach (['day', 'week', 'month'] as $g): ?>
<option value="<?php echo $g; ?>"<?php echo $f['group'] === $g ? ' selected' : ''; ?>><?php echo ucfirst($g); ?></option>
<?php endforeach; ?></select></label>
<button type="submit" class="btn btn-primary">Run report</button>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT, zsr_query($f, ['action' => 'export', 'report' => $tab === 'settings' ? 'overview' : $tab])); ?>">Report CSV</a>
<button type="button" class="btn btn-default" onclick="window.print()">Print</button>
<div style="margin-top:10px"><strong>Accounting export</strong> — balanced
<?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ACCT_GRANULARITY', 'daily') === 'period' ? 'period' : 'daily'; ?>
journal for the dates above; account names/codes in Settings:
<?php foreach (['quickbooks_iif' => 'QuickBooks Desktop (IIF)', 'quickbooks_csv' => 'QuickBooks Online (CSV)',
    'xero' => 'Xero', 'wave' => 'Wave', 'freshbooks' => 'FreshBooks', 'sage' => 'Sage',
    'generic' => 'Accounting CSV'] as $fmt => $label): ?>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT, zsr_query($f, ['action' => 'accounting', 'format' => $fmt])); ?>"><?php echo zsr_e($label); ?></a>
<?php endforeach; ?>
<div class="zsr-note">Import each period once only, and back up the accounting file first.
Sales tax lands in the Sales Tax Payable account. Wave and FreshBooks have no journal-entry
CSV import in their own screens — those files are for Wave Connect / an accountant or importer.</div></div>
<div class="zsr-note"><?php echo zsr_e($f['from']); ?> to <?php echo zsr_e($f['to']); ?>.
Excluded by default: <?php echo zsr_e(implode(', ', array_map(fn($s) => ZenxSalesReportManager::statuses()[$s] ?? $s, $f['excluded']))); ?>.
Profit uses current product cost; lines without cost are excluded from COGS and shown as cost coverage. Labor/virtual revenue is separate from merchandise profit.</div>
</form>

<?php if ($tab === 'overview'):
    $o = ZenxSalesReportManager::overview($f);
    $prev = ZenxSalesReportManager::previousOverview($f);
    $delta = function ($now, $before) {
        if ($before == 0) return '';
        $pct = 100 * ($now - $before) / abs($before);
        return '<div class="d ' . ($pct >= 0 ? 'up' : 'down') . '">' . ($pct >= 0 ? '▲' : '▼')
            . ' ' . number_format(abs($pct), 1) . '% vs previous period</div>';
    };
    $cards = [
        ['Gross sales', zsr_m($o['gross']), $delta($o['gross'], $prev['data']['gross'])],
        ['Orders', number_format($o['orders']), $delta($o['orders'], $prev['data']['orders'])],
        ['Average order', zsr_m($o['avg_order']), $delta($o['avg_order'], $prev['data']['avg_order'])],
        ['Merchandise revenue', zsr_m($o['merch_revenue']), ''],
        ['Labor / virtual revenue', zsr_m($o['labor_revenue']), ''],
        ['COGS (known cost)', zsr_m($o['merch_cogs']), ''],
        ['Gross profit (merch)', zsr_m($o['gross_profit']), $delta($o['gross_profit'], $prev['data']['gross_profit'])],
        ['Margin', number_format($o['margin'], 1) . '%', ''],
        ['Cost coverage', number_format($o['cost_coverage'], 1) . '%', ''],
        ['Discounts', zsr_m($o['discounts']), ''],
        ['Shipping charged', zsr_m($o['shipping']), ''],
        ['Tax collected', zsr_m($o['tax']), ''],
        ['Fees / surcharges', zsr_m($o['fees']), ''],
        ['Items sold', number_format($o['items'], 2), ''],
        ['Customers', number_format($o['customers']), ''],
    ]; ?>
<div class="zsr-cards">
<?php foreach ($cards as [$k, $v, $d]): ?>
<div class="zsr-card"><div class="k"><?php echo zsr_e($k); ?></div><div class="v"><?php echo zsr_e($v); ?></div><?php echo $d; ?></div>
<?php endforeach; ?>
</div>
<p class="zsr-note">Previous period: <?php echo zsr_e($prev['from']); ?> to <?php echo zsr_e($prev['to']); ?>.</p>
<h2>Trend by <?php echo zsr_e($f['group']); ?></h2>
<?php $trend = ZenxSalesReportManager::trend($f);
      $max = max(1, ...array_map(fn($r) => $r['gross'], $trend ?: [['gross' => 1]]));
      echo zsr_chart_trend($trend, $f['group']); ?>
<table class="zsr"><tr><th>Period</th><th>Orders</th><th>Gross</th><th style="width:35%"></th></tr>
<?php foreach ($trend as $row): ?>
<tr><td><?php echo zsr_e($row['bucket']); ?></td><td><?php echo $row['orders']; ?></td>
<td><?php echo zsr_m($row['gross']); ?></td>
<td><div class="zsr-bar" style="width:<?php echo max(1, 100 * $row['gross'] / $max); ?>%"></div></td></tr>
<?php endforeach; ?></table>

<?php elseif (in_array($tab, ['products', 'categories', 'manufacturers'], true)):
    $rows = $tab === 'products' ? ZenxSalesReportManager::byProduct($f)
        : ($tab === 'categories' ? ZenxSalesReportManager::byCategory($f)
        : ZenxSalesReportManager::byManufacturer($f));
    echo zsr_chart_bars('Top ' . $tab . ' — revenue vs profit', $rows, 'label',
        [['revenue', 'Revenue', '#1f6f43'], ['profit', 'Profit', '#2f6fb2']]); ?>
<table class="zsr"><tr><th><?php echo ucfirst(rtrim($tab, 's')); ?></th><th>Orders</th><th>Qty</th>
<th>Revenue</th><th>COGS</th><th>Profit</th><th>Margin</th><th>Cost coverage</th></tr>
<?php foreach ($rows as $row): $low = $row['margin'] !== null && $row['margin'] < $lowMargin; ?>
<tr<?php echo $low ? ' class="low"' : ''; ?>><td><?php echo zsr_e($row['label']); ?></td>
<td><?php echo $row['orders']; ?></td><td><?php echo number_format($row['qty'], 2); ?></td>
<td><?php echo zsr_m($row['revenue']); ?></td><td><?php echo zsr_m($row['cogs']); ?></td>
<td><?php echo zsr_m($row['profit']); ?></td>
<td><?php echo $row['margin'] === null ? '—' : number_format($row['margin'], 1) . '%'; ?></td>
<td><?php echo number_format($row['coverage'], 0); ?>%</td></tr>
<?php endforeach; ?></table>
<p class="zsr-note">Rows highlighted when margin is under <?php echo zsr_e($lowMargin); ?>% (Settings).</p>

<?php elseif ($tab === 'customers'): ?>
<table class="zsr"><tr><th>Customer</th><th>Company</th><th>Email</th><th>Orders</th><th>Gross</th></tr>
<?php foreach (ZenxSalesReportManager::byCustomer($f) as $row): ?>
<tr><td><?php echo zsr_e($row['name']); ?></td><td><?php echo zsr_e($row['company']); ?></td>
<td><?php echo zsr_e($row['email']); ?></td><td><?php echo $row['orders']; ?></td>
<td><?php echo zsr_m($row['gross']); ?></td></tr>
<?php endforeach; ?></table>

<?php elseif ($tab === 'cashiers'):
    $rows = ZenxSalesReportManager::byCashier($f); ?>
<?php if (empty($rows)): ?><p class="zsr-note">No zenX POS transactions in this period. Cashier reporting comes from zenX POS sign-in; legacy POS sales appear under Tenders by payment method.</p><?php endif; ?>
<table class="zsr"><tr><th>Cashier</th><th>Register</th><th>Status</th><th>Sales</th><th>Subtotal</th>
<th>Discount</th><th>Tax</th><th>Total</th></tr>
<?php foreach ($rows as $row): ?>
<tr><td><?php echo zsr_e($row['cashier']); ?></td><td><?php echo zsr_e($row['register']); ?></td>
<td><?php echo zsr_e($row['status']); ?></td><td><?php echo $row['sales']; ?></td>
<td><?php echo zsr_m($row['subtotal']); ?></td><td><?php echo zsr_m($row['discount']); ?></td>
<td><?php echo zsr_m($row['tax']); ?></td><td><?php echo zsr_m($row['total']); ?></td></tr>
<?php endforeach; ?></table>

<?php elseif ($tab === 'tenders'):
    $t = ZenxSalesReportManager::byTender($f); ?>
<h2>By payment method</h2>
<?php echo zsr_chart_bars('Payment method share', $t['methods'], 'method',
    [['gross', 'Gross', '#1f6f43']], 10, true); ?>
<table class="zsr"><tr><th>Method</th><th>Code</th><th>Orders</th><th>Gross</th></tr>
<?php foreach ($t['methods'] as $row): ?>
<tr><td><?php echo zsr_e($row['method']); ?></td><td><?php echo zsr_e($row['code']); ?></td>
<td><?php echo $row['orders']; ?></td><td><?php echo zsr_m($row['gross']); ?></td></tr>
<?php endforeach; ?></table>
<h2>zenX POS tenders (net of change)</h2>
<?php echo zsr_chart_bars('zenX POS tender share', array_map(
    fn($row) => ['method' => ucfirst($row['method']), 'amount' => $row['amount']], $t['pos_tenders']),
    'method', [['amount', 'Amount', '#2f6fb2']], 10, true); ?>
<?php if (empty($t['pos_tenders'])): ?><p class="zsr-note">No zenX POS tender split in this period yet.</p><?php endif; ?>
<table class="zsr"><tr><th>Tender</th><th>Payments</th><th>Amount</th></tr>
<?php foreach ($t['pos_tenders'] as $row): ?>
<tr><td><?php echo zsr_e(ucfirst($row['method'])); ?></td><td><?php echo $row['count']; ?></td>
<td><?php echo zsr_m($row['amount']); ?></td></tr>
<?php endforeach; ?></table>

<?php elseif ($tab === 'orders'): ?>
<table class="zsr"><tr><th>Order</th><th>Date</th><th>Customer</th><th>Status</th><th>Payment</th><th>Total</th></tr>
<?php foreach (ZenxSalesReportManager::ordersList($f) as $row): ?>
<tr><td><a href="<?php echo zen_href_link(FILENAME_ORDERS, 'oID=' . (int)$row['orders_id'] . '&action=edit'); ?>">#<?php echo (int)$row['orders_id']; ?></a></td>
<td><?php echo zsr_e($row['date_purchased']); ?></td>
<td><?php echo zsr_e(trim($row['customers_name'] . ' ' . $row['customers_company'])); ?></td>
<td><?php echo zsr_e($row['orders_status_name']); ?></td>
<td><?php echo zsr_e($row['payment_method']); ?></td>
<td><?php echo zsr_m($row['order_total']); ?></td></tr>
<?php endforeach; ?></table>

<?php elseif ($tab === 'settings'): ?>
<form class="zsr-settings" method="post" action="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT, 'tab=settings&action=settings'); ?>">
<input type="hidden" name="securityToken" value="<?php echo zsr_e($_SESSION['securityToken'] ?? ''); ?>">
<p><label>Enabled <select name="ZENX_SALES_REPORT_ENABLED">
<option value="true"<?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ENABLED', 'true') === 'true' ? ' selected' : ''; ?>>true</option>
<option value="false"<?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ENABLED', 'true') === 'false' ? ' selected' : ''; ?>>false</option>
</select></label></p>
<p><label>Excluded order status IDs (comma separated)
<input type="text" name="ZENX_SALES_REPORT_EXCLUDED_STATUSES" size="30"
value="<?php echo zsr_e(ZenxSalesReportManager::setting('ZENX_SALES_REPORT_EXCLUDED_STATUSES', '8,9,12')); ?>"></label></p>
<p class="zsr-note"><?php foreach (ZenxSalesReportManager::statuses() as $id => $name) echo $id . ' = ' . zsr_e($name) . ' &nbsp; '; ?></p>
<p><label>Low-margin highlight under %
<input type="number" step="0.1" min="0" max="100" name="ZENX_SALES_REPORT_LOW_MARGIN"
value="<?php echo zsr_e($lowMargin); ?>"></label></p>
<h2>Accounting export</h2>
<p class="zsr-note">Account names are used by QuickBooks, Wave and FreshBooks; account codes by
Xero and Sage. Match these to the chart of accounts in the accounting program (ask your
accountant for theirs), then the export imports without re-typing.</p>
<p><label>Journal entries
<select name="ZENX_SALES_REPORT_ACCT_GRANULARITY">
<option value="daily"<?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ACCT_GRANULARITY', 'daily') !== 'period' ? ' selected' : ''; ?>>One per day</option>
<option value="period"<?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ACCT_GRANULARITY', 'daily') === 'period' ? ' selected' : ''; ?>>One for the whole period</option>
</select></label>
<label>Xero tax rate name
<input type="text" name="ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE" size="20"
value="<?php echo zsr_e(ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE', 'Tax Exempt')); ?>"></label></p>
<table class="zsr"><tr><th>Account</th><th>Name</th><th>Code</th></tr>
<?php foreach (ZenxSalesReportManager::accountingAccounts() as $key => $acct): ?>
<tr><td><?php echo zsr_e($acct['label']); ?></td>
<td><input type="text" name="acct_name_<?php echo zsr_e($key); ?>" size="32" value="<?php echo zsr_e($acct['name']); ?>"></td>
<td><input type="text" name="acct_code_<?php echo zsr_e($key); ?>" size="10" value="<?php echo zsr_e($acct['code']); ?>"></td></tr>
<?php endforeach; ?></table>
<button type="submit" class="btn btn-primary">Save settings</button>
</form>
<?php endif; ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
<div id="zsr-tooltip" role="tooltip"></div>
<script>
(function(){
  var tip=document.getElementById('zsr-tooltip');
  function show(el,x,y){tip.textContent=el.getAttribute('data-tip');tip.style.display='block';move(x,y);}
  function move(x,y){var w=tip.offsetWidth;tip.style.left=Math.min(x+14,window.innerWidth-w-8)+'px';tip.style.top=(y-42)+'px';}
  function hide(){tip.style.display='none';}
  document.querySelectorAll('.zsr-tip').forEach(function(el){
    el.addEventListener('mouseenter',function(e){show(el,e.clientX,e.clientY);});
    el.addEventListener('mousemove',function(e){move(e.clientX,e.clientY);});
    el.addEventListener('mouseleave',hide);
    el.addEventListener('click',function(e){show(el,e.clientX,e.clientY);});
    el.addEventListener('touchstart',function(e){var t=e.touches[0];show(el,t.clientX,t.clientY);},{passive:true});
  });
  document.addEventListener('touchstart',function(e){if(!e.target.classList||!e.target.classList.contains('zsr-tip'))hide();},{passive:true});
})();
</script>
</body></html>
