<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Sales Report — reporting engine.
 * Original code. Reads orders / orders_products / orders_total,
 * product cost (products_cost when present), manufacturers,
 * categories, and zenX POS transactions (cashier + tenders)
 * when that table exists. Nothing is written.
 *
 * Profit note: cost is the product's CURRENT cost field, not a
 * historical cost snapshot, and lines with no cost are excluded
 * from COGS with a coverage percentage reported alongside, so
 * margin is never silently overstated. Labor/virtual lines are
 * reported separately from merchandise profit.
 */
class ZenxSalesReportManager
{
    public static function e($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }

    public static function money($v): string
    {
        return '$' . number_format((float)$v, 2);
    }

    public static function setting(string $key, string $default = ''): string
    {
        return defined($key) ? (string)constant($key) : $default;
    }

    public static function tableExists(string $table): bool
    {
        global $db;
        $r = $db->Execute("SHOW TABLES LIKE '" . zen_db_input($table) . "'");
        return !$r->EOF;
    }

    public static function hasColumn(string $table, string $column): bool
    {
        global $db;
        $r = $db->Execute("SHOW COLUMNS FROM " . $table . " LIKE '" . zen_db_input($column) . "'");
        return !$r->EOF;
    }

    /** Date range for each named period preset. */
    public static function presetRanges(): array
    {
        $today = date('Y-m-d');
        return [
            'today' => [$today, $today],
            'yesterday' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
            'week' => [date('Y-m-d', strtotime('monday this week')), $today],
            'lastweek' => [date('Y-m-d', strtotime('monday last week')),
                date('Y-m-d', strtotime('sunday last week'))],
            'month' => [date('Y-m-01'), $today],
            'lastmonth' => [date('Y-m-01', strtotime('first day of last month')),
                date('Y-m-t', strtotime('last month'))],
            'year' => [date('Y-01-01'), $today],
            'all' => ['2000-01-01', $today],
        ];
    }

    /** Normalise filter input from GET. */
    public static function filters(array $in): array
    {
        $preset = (string)($in['preset'] ?? 'month');
        $today = date('Y-m-d');
        $ranges = self::presetRanges();
        if (!isset($ranges[$preset]) && $preset !== 'custom') $preset = 'month';
        if ($preset === 'custom') {
            $from = self::validDate((string)($in['from'] ?? ''), date('Y-m-01'));
            $to = self::validDate((string)($in['to'] ?? ''), $today);
        } else {
            [$from, $to] = $ranges[$preset];
            // Typed From/To dates always win over the period dropdown:
            // if they don't match the preset's own range, the user
            // edited them, so treat the range as Custom. This lets
            // From/To be changed without touching Period first.
            $inFrom = self::validDate((string)($in['from'] ?? ''), '');
            $inTo = self::validDate((string)($in['to'] ?? ''), '');
            if ($inFrom !== '' && $inTo !== '' && ($inFrom !== $from || $inTo !== $to)) {
                $preset = 'custom';
                $from = $inFrom;
                $to = $inTo;
            }
        }
        if ($from > $to) [$from, $to] = [$to, $from];
        $excluded = self::setting('ZENX_SALES_REPORT_EXCLUDED_STATUSES', '8,9,12');
        $statuses = [];
        if (isset($in['statuses']) && is_array($in['statuses'])) {
            foreach ($in['statuses'] as $s) $statuses[] = (int)$s;
        }
        return [
            'preset' => $preset, 'from' => $from, 'to' => $to,
            'channel' => in_array(($in['channel'] ?? 'all'), ['all', 'online', 'zenx_pos', 'legacy_pos'], true) ? ($in['channel'] ?? 'all') : 'all',
            'statuses' => $statuses,
            'excluded' => array_filter(array_map('intval', explode(',', $excluded))),
            'manufacturer_id' => (int)($in['manufacturer_id'] ?? 0),
            'category_id' => (int)($in['category_id'] ?? 0),
            'search' => trim((string)($in['search'] ?? '')),
            'group' => in_array(($in['group'] ?? 'day'), ['day', 'week', 'month'], true) ? ($in['group'] ?? 'day') : 'day',
        ];
    }

    private static function validDate(string $d, string $fallback): string
    {
        $dt = DateTime::createFromFormat('Y-m-d', $d);
        return ($dt && $dt->format('Y-m-d') === $d) ? $d : $fallback;
    }

    private static function orderWhere(array $f, string $alias = 'o'): string
    {
        $w = ["$alias.date_purchased >= '" . $f['from'] . " 00:00:00'",
              "$alias.date_purchased <= '" . $f['to'] . " 23:59:59'"];
        if (!empty($f['statuses'])) {
            $w[] = "$alias.orders_status IN (" . implode(',', $f['statuses']) . ")";
        } elseif (!empty($f['excluded'])) {
            $w[] = "$alias.orders_status NOT IN (" . implode(',', $f['excluded']) . ")";
        }
        if ($f['channel'] === 'zenx_pos') {
            $w[] = "$alias.payment_module_code = 'zenx_pos'";
        } elseif ($f['channel'] === 'legacy_pos') {
            $w[] = "$alias.payment_module_code LIKE 'posinstore%'";
        } elseif ($f['channel'] === 'online') {
            $w[] = "$alias.payment_module_code NOT LIKE 'posinstore%' AND $alias.payment_module_code <> 'zenx_pos'";
        }
        if ($f['search'] !== '') {
            $s = zen_db_input($f['search']);
            $w[] = "($alias.orders_id = " . (int)$f['search'] . " OR $alias.customers_name LIKE '%$s%'"
                 . " OR $alias.customers_email_address LIKE '%$s%' OR $alias.customers_company LIKE '%$s%')";
        }
        return implode(' AND ', $w);
    }

    /** Order-level totals by orders_total class. */
    public static function overview(array $f): array
    {
        global $db;
        $where = self::orderWhere($f);
        $r = $db->Execute("SELECT COUNT(*) AS orders_count, COALESCE(SUM(o.order_total),0) AS gross,"
            . " COUNT(DISTINCT o.customers_id) AS customers FROM " . TABLE_ORDERS . " o WHERE $where");
        $out = ['orders' => (int)$r->fields['orders_count'], 'gross' => (float)$r->fields['gross'],
                'customers' => (int)$r->fields['customers']];
        $classes = [];
        $r = $db->Execute("SELECT ot.class, COALESCE(SUM(ot.value),0) AS v FROM " . TABLE_ORDERS_TOTAL . " ot"
            . " JOIN " . TABLE_ORDERS . " o ON o.orders_id = ot.orders_id WHERE $where GROUP BY ot.class");
        while (!$r->EOF) { $classes[$r->fields['class']] = (float)$r->fields['v']; $r->MoveNext(); }
        $out['classes'] = $classes;
        $out['subtotal'] = $classes['ot_subtotal'] ?? 0;
        $out['shipping'] = $classes['ot_shipping'] ?? 0;
        $out['tax'] = $classes['ot_tax'] ?? 0;
        $out['discounts'] = abs($classes['ot_coupon'] ?? 0) + abs($classes['ot_discount'] ?? 0)
            + abs($classes['ot_group_pricing'] ?? 0);
        $out['fees'] = 0;
        foreach ($classes as $class => $v) {
            if (strpos($class, 'fee') !== false || strpos($class, 'surcharge') !== false
                || $class === 'ot_insurance') $out['fees'] += $v;
        }
        $out['avg_order'] = $out['orders'] > 0 ? $out['gross'] / $out['orders'] : 0;
        $line = self::lineTotals($f);
        return array_merge($out, $line);
    }

    /** Line-level merchandise / labor / COGS / profit aggregates. */
    public static function lineTotals(array $f): array
    {
        global $db;
        $where = self::orderWhere($f);
        $costExpr = self::hasColumn(TABLE_PRODUCTS, 'products_cost')
            ? "CAST(NULLIF(p.products_cost,'') AS DECIMAL(14,4))" : "NULL";
        $extra = '';
        if ($f['manufacturer_id'] > 0) $extra .= " AND p.manufacturers_id = " . $f['manufacturer_id'];
        if ($f['category_id'] > 0) $extra .= " AND p.master_categories_id = " . $f['category_id'];
        $r = $db->Execute("SELECT COALESCE(SUM(op.products_quantity),0) AS qty,"
            . " COALESCE(SUM(op.final_price * op.products_quantity),0) AS revenue,"
            . " COALESCE(SUM(CASE WHEN COALESCE(op.products_virtual,0)=1 THEN op.final_price*op.products_quantity ELSE 0 END),0) AS labor_revenue,"
            . " COALESCE(SUM(CASE WHEN $costExpr > 0 THEN $costExpr * op.products_quantity ELSE 0 END),0) AS cogs,"
            . " COALESCE(SUM(CASE WHEN $costExpr > 0 THEN op.final_price*op.products_quantity ELSE 0 END),0) AS revenue_with_cost,"
            . " COALESCE(SUM(CASE WHEN $costExpr > 0 AND COALESCE(op.products_virtual,0)=0 THEN op.final_price*op.products_quantity ELSE 0 END),0) AS merch_revenue_with_cost,"
            . " COALESCE(SUM(CASE WHEN $costExpr > 0 AND COALESCE(op.products_virtual,0)=0 THEN $costExpr*op.products_quantity ELSE 0 END),0) AS merch_cogs,"
            . " COUNT(*) AS lines_count"
            . " FROM " . TABLE_ORDERS_PRODUCTS . " op JOIN " . TABLE_ORDERS . " o ON o.orders_id = op.orders_id"
            . " LEFT JOIN " . TABLE_PRODUCTS . " p ON p.products_id = op.products_id WHERE $where $extra");
        $revenue = (float)$r->fields['revenue'];
        $labor = (float)$r->fields['labor_revenue'];
        $merchRevCost = (float)$r->fields['merch_revenue_with_cost'];
        $merchCogs = (float)$r->fields['merch_cogs'];
        $profit = $merchRevCost - $merchCogs;
        return [
            'items' => (float)$r->fields['qty'], 'lines' => (int)$r->fields['lines_count'],
            'line_revenue' => $revenue, 'labor_revenue' => $labor,
            'merch_revenue' => $revenue - $labor,
            'cogs' => (float)$r->fields['cogs'], 'merch_cogs' => $merchCogs,
            'revenue_with_cost' => (float)$r->fields['revenue_with_cost'],
            'cost_coverage' => $revenue > 0 ? 100 * (float)$r->fields['revenue_with_cost'] / $revenue : 0,
            'gross_profit' => $profit,
            'margin' => $merchRevCost > 0 ? 100 * $profit / $merchRevCost : 0,
        ];
    }

    /** Previous equal-length period overview for comparison. */
    public static function previousOverview(array $f): array
    {
        $days = (int)((strtotime($f['to']) - strtotime($f['from'])) / 86400) + 1;
        $pf = $f;
        $pf['to'] = date('Y-m-d', strtotime($f['from'] . ' -1 day'));
        $pf['from'] = date('Y-m-d', strtotime($pf['to'] . ' -' . ($days - 1) . ' days'));
        $pf['preset'] = 'custom';
        return ['from' => $pf['from'], 'to' => $pf['to'], 'data' => self::overview($pf)];
    }

    public static function trend(array $f): array
    {
        global $db;
        $where = self::orderWhere($f);
        $fmt = $f['group'] === 'month' ? '%Y-%m' : ($f['group'] === 'week' ? '%x-W%v' : '%Y-%m-%d');
        $rows = [];
        $r = $db->Execute("SELECT DATE_FORMAT(o.date_purchased,'$fmt') AS bucket, COUNT(*) AS orders_count,"
            . " COALESCE(SUM(o.order_total),0) AS gross FROM " . TABLE_ORDERS . " o WHERE $where"
            . " GROUP BY bucket ORDER BY bucket");
        while (!$r->EOF) {
            $rows[] = ['bucket' => $r->fields['bucket'], 'orders' => (int)$r->fields['orders_count'],
                       'gross' => (float)$r->fields['gross']];
            $r->MoveNext();
        }
        return $rows;
    }

    private static function groupedLines(array $f, string $keyExpr, string $labelExpr, string $join, int $limit = 100): array
    {
        global $db;
        $where = self::orderWhere($f);
        $costExpr = self::hasColumn(TABLE_PRODUCTS, 'products_cost')
            ? "CAST(NULLIF(p.products_cost,'') AS DECIMAL(14,4))" : "NULL";
        $extra = '';
        if ($f['manufacturer_id'] > 0) $extra .= " AND p.manufacturers_id = " . $f['manufacturer_id'];
        if ($f['category_id'] > 0) $extra .= " AND p.master_categories_id = " . $f['category_id'];
        $rows = [];
        $r = $db->Execute("SELECT $keyExpr AS k, $labelExpr AS label,"
            . " COUNT(DISTINCT op.orders_id) AS orders_count,"
            . " COALESCE(SUM(op.products_quantity),0) AS qty,"
            . " COALESCE(SUM(op.final_price*op.products_quantity),0) AS revenue,"
            . " COALESCE(SUM(CASE WHEN $costExpr>0 THEN $costExpr*op.products_quantity ELSE 0 END),0) AS cogs,"
            . " COALESCE(SUM(CASE WHEN $costExpr>0 THEN op.final_price*op.products_quantity ELSE 0 END),0) AS revenue_with_cost"
            . " FROM " . TABLE_ORDERS_PRODUCTS . " op JOIN " . TABLE_ORDERS . " o ON o.orders_id=op.orders_id"
            . " LEFT JOIN " . TABLE_PRODUCTS . " p ON p.products_id=op.products_id $join"
            . " WHERE $where $extra GROUP BY k, label ORDER BY revenue DESC LIMIT $limit");
        while (!$r->EOF) {
            $revCost = (float)$r->fields['revenue_with_cost'];
            $profit = $revCost - (float)$r->fields['cogs'];
            $rows[] = ['key' => $r->fields['k'], 'label' => (string)$r->fields['label'],
                'orders' => (int)$r->fields['orders_count'], 'qty' => (float)$r->fields['qty'],
                'revenue' => (float)$r->fields['revenue'], 'cogs' => (float)$r->fields['cogs'],
                'profit' => $profit, 'margin' => $revCost > 0 ? 100 * $profit / $revCost : null,
                'coverage' => (float)$r->fields['revenue'] > 0 ? 100 * $revCost / (float)$r->fields['revenue'] : 0];
            $r->MoveNext();
        }
        return $rows;
    }

    public static function byProduct(array $f, int $limit = 100): array
    {
        return self::groupedLines($f, 'op.products_id',
            "CONCAT(op.products_name, IF(op.products_model<>'', CONCAT(' [', op.products_model, ']'), ''))", '', $limit);
    }

    public static function byManufacturer(array $f): array
    {
        return self::groupedLines($f, 'COALESCE(p.manufacturers_id,0)',
            "COALESCE(NULLIF(m.manufacturers_name,''),'(no manufacturer)')",
            "LEFT JOIN " . TABLE_MANUFACTURERS . " m ON m.manufacturers_id = p.manufacturers_id", 200);
    }

    /** Category rollup to top-level parent. */
    public static function byCategory(array $f): array
    {
        global $db;
        $cats = [];
        $r = $db->Execute("SELECT c.categories_id, c.parent_id, cd.categories_name FROM " . TABLE_CATEGORIES . " c"
            . " LEFT JOIN " . TABLE_CATEGORIES_DESCRIPTION . " cd ON cd.categories_id=c.categories_id AND cd.language_id=1");
        while (!$r->EOF) {
            $cats[(int)$r->fields['categories_id']] = ['parent' => (int)$r->fields['parent_id'],
                'name' => (string)$r->fields['categories_name']];
            $r->MoveNext();
        }
        $top = function (int $id) use ($cats): array {
            $seen = 0;
            while (isset($cats[$id]) && $cats[$id]['parent'] > 0 && $seen++ < 20) $id = $cats[$id]['parent'];
            return [$id, $cats[$id]['name'] ?? '(uncategorised)'];
        };
        $raw = self::groupedLines($f, 'COALESCE(p.master_categories_id,0)',
            "COALESCE(p.master_categories_id,0)", '', 5000);
        $agg = [];
        foreach ($raw as $row) {
            [$tid, $name] = $top((int)$row['key']);
            if (!isset($agg[$tid])) $agg[$tid] = ['key' => $tid, 'label' => $name, 'orders' => 0,
                'qty' => 0, 'revenue' => 0, 'cogs' => 0, 'profit' => 0, '_revCost' => 0];
            $agg[$tid]['orders'] += $row['orders']; $agg[$tid]['qty'] += $row['qty'];
            $agg[$tid]['revenue'] += $row['revenue']; $agg[$tid]['cogs'] += $row['cogs'];
            $agg[$tid]['profit'] += $row['profit'];
            $agg[$tid]['_revCost'] += $row['revenue'] * $row['coverage'] / 100;
        }
        foreach ($agg as &$row) {
            $row['margin'] = $row['_revCost'] > 0 ? 100 * $row['profit'] / $row['_revCost'] : null;
            $row['coverage'] = $row['revenue'] > 0 ? 100 * $row['_revCost'] / $row['revenue'] : 0;
            unset($row['_revCost']);
        }
        unset($row);
        $agg = array_values($agg);
        usort($agg, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
        return $agg;
    }

    public static function byCustomer(array $f, int $limit = 100): array
    {
        global $db;
        $where = self::orderWhere($f);
        $rows = [];
        $r = $db->Execute("SELECT o.customers_id, MAX(o.customers_name) AS name, MAX(o.customers_company) AS company,"
            . " MAX(o.customers_email_address) AS email, COUNT(*) AS orders_count,"
            . " COALESCE(SUM(o.order_total),0) AS gross FROM " . TABLE_ORDERS . " o WHERE $where"
            . " GROUP BY o.customers_id ORDER BY gross DESC LIMIT $limit");
        while (!$r->EOF) {
            $rows[] = ['id' => (int)$r->fields['customers_id'], 'name' => (string)$r->fields['name'],
                'company' => (string)$r->fields['company'], 'email' => (string)$r->fields['email'],
                'orders' => (int)$r->fields['orders_count'], 'gross' => (float)$r->fields['gross']];
            $r->MoveNext();
        }
        return $rows;
    }

    /** Payment method totals + zenX POS tender split. */
    public static function byTender(array $f): array
    {
        global $db;
        $where = self::orderWhere($f);
        $methods = [];
        $r = $db->Execute("SELECT o.payment_module_code AS code, MAX(o.payment_method) AS method,"
            . " COUNT(*) AS orders_count, COALESCE(SUM(o.order_total),0) AS gross FROM " . TABLE_ORDERS . " o"
            . " WHERE $where GROUP BY o.payment_module_code ORDER BY gross DESC");
        while (!$r->EOF) {
            $methods[] = ['code' => (string)$r->fields['code'], 'method' => (string)$r->fields['method'],
                'orders' => (int)$r->fields['orders_count'], 'gross' => (float)$r->fields['gross']];
            $r->MoveNext();
        }
        $tenders = [];
        if (self::tableExists(DB_PREFIX . 'zenx_pos_transactions')) {
            $r = $db->Execute("SELECT payments_json, change_due FROM " . DB_PREFIX . "zenx_pos_transactions"
                . " WHERE status='completed' AND date_added >= '" . $f['from'] . " 00:00:00'"
                . " AND date_added <= '" . $f['to'] . " 23:59:59'");
            while (!$r->EOF) {
                $payments = json_decode((string)$r->fields['payments_json'], true);
                if (is_array($payments)) {
                    foreach ($payments as $p) {
                        $method = strtolower((string)($p['method'] ?? 'other'));
                        $amount = (float)($p['amount'] ?? 0);
                        if ($method === 'cash') $amount -= (float)$r->fields['change_due'];
                        if (!isset($tenders[$method])) $tenders[$method] = ['method' => $method, 'count' => 0, 'amount' => 0];
                        $tenders[$method]['count']++;
                        $tenders[$method]['amount'] += $amount;
                    }
                }
                $r->MoveNext();
            }
        }
        return ['methods' => $methods, 'pos_tenders' => array_values($tenders)];
    }

    /** Cashier report from zenX POS transactions. */
    public static function byCashier(array $f): array
    {
        global $db;
        if (!self::tableExists(DB_PREFIX . 'zenx_pos_transactions')) return [];
        $rows = [];
        $r = $db->Execute("SELECT cashier_name, register_name, status, COUNT(*) AS sales,"
            . " COALESCE(SUM(subtotal),0) AS subtotal, COALESCE(SUM(discount),0) AS discount,"
            . " COALESCE(SUM(tax),0) AS tax, COALESCE(SUM(total),0) AS total"
            . " FROM " . DB_PREFIX . "zenx_pos_transactions"
            . " WHERE date_added >= '" . $f['from'] . " 00:00:00' AND date_added <= '" . $f['to'] . " 23:59:59'"
            . " GROUP BY cashier_name, register_name, status ORDER BY total DESC");
        while (!$r->EOF) {
            $rows[] = ['cashier' => (string)($r->fields['cashier_name'] ?: '(no cashier)'),
                'register' => (string)$r->fields['register_name'], 'status' => (string)$r->fields['status'],
                'sales' => (int)$r->fields['sales'], 'subtotal' => (float)$r->fields['subtotal'],
                'discount' => (float)$r->fields['discount'], 'tax' => (float)$r->fields['tax'],
                'total' => (float)$r->fields['total']];
            $r->MoveNext();
        }
        return $rows;
    }

    public static function ordersList(array $f, int $limit = 200): array
    {
        global $db;
        $where = self::orderWhere($f);
        $rows = [];
        $r = $db->Execute("SELECT o.orders_id, o.date_purchased, o.customers_name, o.customers_company,"
            . " o.payment_method, o.payment_module_code, o.order_total, os.orders_status_name"
            . " FROM " . TABLE_ORDERS . " o LEFT JOIN " . TABLE_ORDERS_STATUS . " os"
            . " ON os.orders_status_id=o.orders_status AND os.language_id=1 WHERE $where"
            . " ORDER BY o.date_purchased DESC LIMIT $limit");
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return $rows;
    }

    public static function statuses(): array
    {
        global $db;
        $rows = [];
        $r = $db->Execute("SELECT orders_status_id, orders_status_name FROM " . TABLE_ORDERS_STATUS
            . " WHERE language_id=1 ORDER BY orders_status_id");
        while (!$r->EOF) { $rows[(int)$r->fields['orders_status_id']] = $r->fields['orders_status_name']; $r->MoveNext(); }
        return $rows;
    }

    public static function manufacturers(): array
    {
        global $db;
        $rows = [];
        $r = $db->Execute("SELECT manufacturers_id, manufacturers_name FROM " . TABLE_MANUFACTURERS
            . " ORDER BY manufacturers_name");
        while (!$r->EOF) { $rows[(int)$r->fields['manufacturers_id']] = $r->fields['manufacturers_name']; $r->MoveNext(); }
        return $rows;
    }

    /**
     * Accounting account mapping: key => [label, default name, default code, QuickBooks type].
     * Settings store "Name|Code" per account so the shop/accountant can
     * match their own chart of accounts (names for QuickBooks/Wave/
     * FreshBooks, codes for Xero/Sage).
     */
    public static function accountingAccountDefaults(): array
    {
        return [
            'clearing'  => ['Clearing / undeposited funds', 'Undeposited Funds', '1000', 'OCASSET'],
            'sales'     => ['Merchandise sales', 'Merchandise Sales', '4000', 'INC'],
            'labor'     => ['Labor / service income', 'Labor Income', '4100', 'INC'],
            'shipping'  => ['Shipping income', 'Shipping Income', '4200', 'INC'],
            'tax'       => ['Sales tax payable', 'Sales Tax Payable', '2200', 'OCLIAB'],
            'discounts' => ['Discounts / store credit given', 'Discounts Given', '4900', 'INC'],
            'fees'      => ['Fees / surcharges income', 'Fees & Surcharges', '4300', 'INC'],
            'other'     => ['Other income / adjustments', 'Other Income', '4400', 'INC'],
        ];
    }

    public static function accountingAccounts(): array
    {
        $out = [];
        foreach (self::accountingAccountDefaults() as $key => [$label, $name, $code, $type]) {
            $raw = self::setting('ZENX_SALES_REPORT_ACCT_' . strtoupper($key), '');
            if ($raw !== '' && strpos($raw, '|') !== false) {
                [$n, $c] = array_map('trim', explode('|', $raw, 2));
                if ($n !== '') $name = $n;
                if ($c !== '') $code = $c;
            } elseif ($raw !== '') {
                $name = $raw;
            }
            $out[$key] = ['label' => $label, 'name' => $name, 'code' => $code, 'qb_type' => $type];
        }
        return $out;
    }

    /**
     * Balanced summary journal entries for accounting import.
     * One entry per day (default) or one for the whole period
     * (Settings). Debit clearing for the order total; credit
     * merchandise, labor, shipping, sales tax payable and fees;
     * debit discounts/store credit given. Coupon and store-credit
     * order totals are stored positive but subtract from the order
     * total, so they are treated as deductions whatever their sign.
     * Every entry balances to the cent (integer-cent math; any
     * residual lands on Other income/adjustments).
     */
    public static function accountingJournal(array $f): array
    {
        global $db;
        $where = self::orderWhere($f);
        $daily = self::setting('ZENX_SALES_REPORT_ACCT_GRANULARITY', 'daily') !== 'period';
        $bucket = $daily ? "DATE(o.date_purchased)" : "'" . $f['to'] . "'";
        $buckets = [];
        $ensure = function ($date) use (&$buckets) {
            if (!isset($buckets[$date])) {
                $buckets[$date] = ['orders' => 0, 'gross' => 0.0, 'classes' => [], 'labor' => 0.0];
            }
        };
        $r = $db->Execute("SELECT $bucket AS d, COUNT(*) AS c, COALESCE(SUM(o.order_total),0) AS gross"
            . " FROM " . TABLE_ORDERS . " o WHERE $where GROUP BY d ORDER BY d");
        while (!$r->EOF) {
            $ensure($r->fields['d']);
            $buckets[$r->fields['d']]['orders'] = (int)$r->fields['c'];
            $buckets[$r->fields['d']]['gross'] = (float)$r->fields['gross'];
            $r->MoveNext();
        }
        $r = $db->Execute("SELECT $bucket AS d, ot.class, COALESCE(SUM(ot.value),0) AS v"
            . " FROM " . TABLE_ORDERS_TOTAL . " ot JOIN " . TABLE_ORDERS . " o ON o.orders_id=ot.orders_id"
            . " WHERE $where GROUP BY d, ot.class");
        while (!$r->EOF) {
            $ensure($r->fields['d']);
            $buckets[$r->fields['d']]['classes'][$r->fields['class']] = (float)$r->fields['v'];
            $r->MoveNext();
        }
        $r = $db->Execute("SELECT $bucket AS d,"
            . " COALESCE(SUM(CASE WHEN COALESCE(op.products_virtual,0)=1"
            . " THEN op.final_price*op.products_quantity ELSE 0 END),0) AS labor"
            . " FROM " . TABLE_ORDERS_PRODUCTS . " op JOIN " . TABLE_ORDERS . " o ON o.orders_id=op.orders_id"
            . " WHERE $where GROUP BY d");
        while (!$r->EOF) {
            $ensure($r->fields['d']);
            $buckets[$r->fields['d']]['labor'] = (float)$r->fields['labor'];
            $r->MoveNext();
        }
        ksort($buckets);
        $accounts = self::accountingAccounts();
        $entries = [];
        $rawTotals = ['clearing' => 0.0, 'sales' => 0.0, 'labor' => 0.0, 'shipping' => 0.0,
            'tax' => 0.0, 'fees' => 0.0, 'discounts' => 0.0];
        foreach ($buckets as $date => $b) {
            $cl = $b['classes'];
            $subtotal = $cl['ot_subtotal'] ?? 0;
            $labor = max(0.0, min($b['labor'], max($subtotal, 0.0)));
            $fees = 0.0; $discounts = 0.0; $other = 0.0;
            foreach ($cl as $class => $v) {
                if (in_array($class, ['ot_subtotal', 'ot_shipping', 'ot_tax', 'ot_total'], true)) continue;
                if (in_array($class, ['ot_coupon', 'ot_discount', 'ot_group_pricing', 'ot_sc'], true)) {
                    $discounts += abs($v);
                } elseif (strpos($class, 'fee') !== false || strpos($class, 'surcharge') !== false
                    || $class === 'ot_insurance') {
                    $fees += $v;
                } else {
                    $other += $v;
                }
            }
            // key => signed cents, debit positive / credit negative
            $signed = [
                'clearing' => (int)round($b['gross'] * 100),
                'sales' => -(int)round(($subtotal - $labor) * 100),
                'labor' => -(int)round($labor * 100),
                'shipping' => -(int)round(($cl['ot_shipping'] ?? 0) * 100),
                'tax' => -(int)round(($cl['ot_tax'] ?? 0) * 100),
                'fees' => -(int)round($fees * 100),
                'discounts' => (int)round($discounts * 100),
                'other' => -(int)round($other * 100),
            ];
            $diff = array_sum($signed);
            if ($diff !== 0) $signed['other'] -= $diff; // balance to the cent
            $ref = 'ZSR-' . str_replace('-', '', $date);
            $memo = 'zenX sales summary ' . ($daily ? $date : $f['from'] . ' to ' . $f['to'])
                . ' (' . $b['orders'] . ' orders)';
            $lines = [];
            foreach ($signed as $key => $cents) {
                if ($cents === 0) continue;
                $lines[] = [
                    'key' => $key, 'account' => $accounts[$key]['name'], 'code' => $accounts[$key]['code'],
                    'qb_type' => $accounts[$key]['qb_type'],
                    'debit' => $cents > 0 ? $cents / 100 : 0.0,
                    'credit' => $cents < 0 ? -$cents / 100 : 0.0,
                    'description' => $accounts[$key]['label'],
                ];
            }
            if (count($lines) >= 2) {
                $entries[] = ['date' => $date, 'ref' => $ref, 'memo' => $memo,
                    'orders' => $b['orders'], 'gross' => $b['gross'], 'lines' => $lines];
                $rawTotals['clearing'] += $b['gross'];
                $rawTotals['sales'] += $subtotal - $labor;
                $rawTotals['labor'] += $labor;
                $rawTotals['shipping'] += $cl['ot_shipping'] ?? 0;
                $rawTotals['tax'] += $cl['ot_tax'] ?? 0;
                $rawTotals['fees'] += $fees;
                $rawTotals['discounts'] += $discounts;
            }
        }
        // Daily rounding can drift a cent from the period total (e.g.
        // sales tax for the month). Reconcile the last entry so each
        // account's period total matches the report to the cent; the
        // Other line absorbs the net so the entry still balances.
        if (!empty($entries)) {
            $last = count($entries) - 1;
            $signedOf = function (array $entry, string $key): int {
                foreach ($entry['lines'] as $l) {
                    if ($l['key'] === $key) return (int)round(($l['debit'] - $l['credit']) * 100);
                }
                return 0;
            };
            $setSigned = function (array &$entry, string $key, int $cents) use ($accounts) {
                foreach ($entry['lines'] as $i => $l) {
                    if ($l['key'] === $key) {
                        if ($cents === 0) { array_splice($entry['lines'], $i, 1); return; }
                        $entry['lines'][$i]['debit'] = $cents > 0 ? $cents / 100 : 0.0;
                        $entry['lines'][$i]['credit'] = $cents < 0 ? -$cents / 100 : 0.0;
                        return;
                    }
                }
                if ($cents !== 0) {
                    $entry['lines'][] = ['key' => $key, 'account' => $accounts[$key]['name'],
                        'code' => $accounts[$key]['code'], 'qb_type' => $accounts[$key]['qb_type'],
                        'debit' => $cents > 0 ? $cents / 100 : 0.0,
                        'credit' => $cents < 0 ? -$cents / 100 : 0.0,
                        'description' => $accounts[$key]['label']];
                }
            };
            $applied = 0;
            foreach ($rawTotals as $key => $raw) {
                $isDebit = in_array($key, ['clearing', 'discounts'], true);
                $target = (int)round($raw * 100) * ($isDebit ? 1 : -1);
                $current = 0;
                foreach ($entries as $e) $current += $signedOf($e, $key);
                $diff = $target - $current;
                if ($diff !== 0) {
                    $setSigned($entries[$last], $key, $signedOf($entries[$last], $key) + $diff);
                    $applied += $diff;
                }
            }
            if ($applied !== 0) {
                $setSigned($entries[$last], 'other', $signedOf($entries[$last], 'other') - $applied);
            }
            $order = array_flip(array_keys(self::accountingAccountDefaults()));
            usort($entries[$last]['lines'], fn($a, $b) => $order[$a['key']] <=> $order[$b['key']]);
        }
        return $entries;
    }

    private static function csvString(array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        foreach ($rows as $row) fputcsv($out, $row);
        rewind($out);
        $s = stream_get_contents($out);
        fclose($out);
        return $s;
    }

    private static function amt($v): string
    {
        return $v > 0 ? number_format((float)$v, 2, '.', '') : '';
    }

    /**
     * Render journal entries in an accounting platform's import format.
     * Returns [extension, content-type, contents].
     * Formats: quickbooks_iif (Desktop), quickbooks_csv (Online),
     * xero, wave, freshbooks, sage (Sage Accounting NA), generic.
     */
    public static function formatAccounting(string $format, array $entries, array $f): array
    {
        $us = fn($d) => date('m/d/Y', strtotime($d));
        switch ($format) {
            case 'quickbooks_iif':
                $lines = ["!ACCNT\tNAME\tACCNTTYPE\tDESC"];
                $seen = [];
                foreach ($entries as $e) {
                    foreach ($e['lines'] as $l) {
                        if (isset($seen[$l['account']])) continue;
                        $seen[$l['account']] = true;
                        $lines[] = "ACCNT\t" . $l['account'] . "\t" . $l['qb_type'] . "\tzenX Sales Report";
                    }
                }
                $lines[] = "!TRNS\tTRNSID\tTRNSTYPE\tDATE\tACCNT\tNAME\tAMOUNT\tDOCNUM\tMEMO";
                $lines[] = "!SPL\tSPLID\tTRNSTYPE\tDATE\tACCNT\tNAME\tAMOUNT\tDOCNUM\tMEMO";
                $lines[] = "!ENDTRNS";
                foreach ($entries as $e) {
                    $first = true;
                    foreach ($e['lines'] as $l) {
                        $amount = number_format($l['debit'] - $l['credit'], 2, '.', '');
                        $lines[] = implode("\t", [$first ? 'TRNS' : 'SPL', '', 'GENERAL JOURNAL',
                            $us($e['date']), $l['account'], '', $amount, $e['ref'], $e['memo']]);
                        $first = false;
                    }
                    $lines[] = "ENDTRNS";
                }
                return ['iif', 'text/plain; charset=utf-8', implode("\r\n", $lines) . "\r\n"];
            case 'quickbooks_csv':
                $rows = [['Journal No.', 'Journal Date', 'Account Name', 'Journal/Description', 'Debits', 'Credits', 'Name']];
                foreach ($entries as $e) foreach ($e['lines'] as $l) {
                    $rows[] = [$e['ref'], $us($e['date']), $l['account'], $e['memo'],
                        self::amt($l['debit']), self::amt($l['credit']), ''];
                }
                return ['csv', 'text/csv; charset=utf-8', self::csvString($rows)];
            case 'xero':
                $taxRate = self::setting('ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE', 'Tax Exempt');
                $rows = [['*Narration', '*Date', 'Description', '*AccountCode', '*TaxRate', '*Amount',
                    'TrackingName1', 'TrackingOption1', 'TrackingName2', 'TrackingOption2']];
                foreach ($entries as $e) {
                    $first = true;
                    foreach ($e['lines'] as $l) {
                        $rows[] = [$first ? $e['memo'] : '', $first ? $us($e['date']) : '',
                            $l['description'], $l['code'], $taxRate,
                            number_format($l['debit'] - $l['credit'], 2, '.', ''), '', '', '', ''];
                        $first = false;
                    }
                }
                return ['csv', 'text/csv; charset=utf-8', self::csvString($rows)];
            case 'wave':
                // Wave has no journal-entry CSV import; this is the journal
                // layout for Wave Connect / manual journal transaction entry.
                $rows = [['Date', 'Account', 'Description', 'Debit', 'Credit', 'Notes']];
                foreach ($entries as $e) foreach ($e['lines'] as $l) {
                    $rows[] = [$e['date'], $l['account'], $l['description'],
                        self::amt($l['debit']), self::amt($l['credit']), $e['memo'] . ' ' . $e['ref']];
                }
                return ['csv', 'text/csv; charset=utf-8', self::csvString($rows)];
            case 'freshbooks':
                // FreshBooks has no journal CSV import in the UI; this is
                // its journal-entry layout for an accountant / importer.
                $rows = [['Journal Entry #', 'Date', 'Account Number', 'Account Name', 'Description', 'Debit', 'Credit']];
                foreach ($entries as $e) foreach ($e['lines'] as $l) {
                    $rows[] = [$e['ref'], $us($e['date']), $l['code'], $l['account'],
                        $e['memo'], self::amt($l['debit']), self::amt($l['credit'])];
                }
                return ['csv', 'text/csv; charset=utf-8', self::csvString($rows)];
            case 'sage':
                // Sage Accounting (North America) journal import template:
                // Reference/Date/Description once per journal, account number only.
                $rows = [['Reference', 'Date', 'Description', 'Ledger Account Number', 'Details',
                    'Analysis Type 1', 'Analysis Type 2', 'Analysis Type 3', 'Include on Tax Return',
                    'Debit', 'Credit', 'Exchange rate']];
                foreach ($entries as $e) {
                    $first = true;
                    foreach ($e['lines'] as $l) {
                        $rows[] = [$first ? $e['ref'] : '', $first ? $us($e['date']) : '',
                            $first ? $e['memo'] : '', $l['code'], $l['description'],
                            '', '', '', 'No',
                            number_format($l['debit'], 2, '.', ''), number_format($l['credit'], 2, '.', ''), ''];
                        $first = false;
                    }
                }
                return ['csv', 'text/csv; charset=utf-8', self::csvString($rows)];
            default: // generic
                $rows = [['Date', 'Journal No.', 'Account Code', 'Account Name', 'Description', 'Debit', 'Credit', 'Memo']];
                foreach ($entries as $e) foreach ($e['lines'] as $l) {
                    $rows[] = [$e['date'], $e['ref'], $l['code'], $l['account'], $l['description'],
                        self::amt($l['debit']), self::amt($l['credit']), $e['memo']];
                }
                return ['csv', 'text/csv; charset=utf-8', self::csvString($rows)];
        }
    }

    /** Rows for CSV export of a named report. */
    public static function exportRows(string $report, array $f): array
    {
        switch ($report) {
            case 'products': $data = self::byProduct($f, 5000); break;
            case 'categories': $data = self::byCategory($f); break;
            case 'manufacturers': $data = self::byManufacturer($f); break;
            case 'customers': $data = self::byCustomer($f, 5000); break;
            case 'cashiers': $data = self::byCashier($f); break;
            case 'orders': $data = self::ordersList($f, 5000); break;
            case 'trend': $data = self::trend($f); break;
            case 'tenders':
                $t = self::byTender($f);
                $data = array_merge(
                    array_map(fn($m) => ['type' => 'payment_method'] + $m, $t['methods']),
                    array_map(fn($m) => ['type' => 'pos_tender'] + $m, $t['pos_tenders']));
                break;
            default:
                $o = self::overview($f);
                unset($o['classes']);
                $data = [$o];
        }
        return $data;
    }
}
