# zenX Sales Report v1.2.4

Sales reporting for Zen Cart 2.0.0 through 2.2.3, encapsulated, no core edits.

## What it reports
- **Overview:** gross sales, orders, average order, merchandise vs labor/virtual
  revenue, COGS, gross profit, margin, cost coverage, discounts, shipping
  charged, tax collected, fees/surcharges, items, customers — each with
  previous-period comparison, plus a day/week/month trend.
- **Products / Categories / Manufacturers:** revenue, quantity, COGS, profit,
  margin and cost coverage per row; low-margin rows highlighted.
- **Customers:** top customers by gross.
- **Cashiers:** zenX POS sales by cashier and register, including voided.
- **Tenders:** totals by payment method, plus zenX POS tender split
  (cash/card/check/store credit/house/other) net of change given.
- **Orders:** drill list linking into the order editor.
- **Export:** Report CSV of every report; print view hides the controls.
- **Accounting export:** balanced daily (or whole-period) summary journal
  entries — debit clearing/undeposited funds, credit merchandise, labor,
  shipping, sales tax payable and fees, debit discounts/store credit given —
  in QuickBooks Desktop IIF, QuickBooks Online journal CSV, Xero manual
  journal CSV, Wave, FreshBooks, Sage Accounting and Accounting CSV (generic journal)
  layouts. Account names (QuickBooks/Wave/FreshBooks) and codes (Xero/Sage)
  are configurable in Settings to match the accountant's chart of accounts.
  Wave and FreshBooks have no journal-entry CSV import in their own screens;
  those layouts are for Wave Connect / an accountant or importer. Import each
  period once only and back up the accounting file first.

## Profit honesty
Cost is the product's current `products_cost` field when present. Lines with
no cost are excluded from COGS and the report shows **cost coverage** (share
of revenue that had a cost), so margin is never silently overstated. Labor /
virtual lines are reported separately from merchandise profit.

## Filters
Date presets (today, yesterday, week, month, year, all, custom), channel
(online / zenX POS / legacy POS), manufacturer, and order/customer search.
Cancelled, refunded and quote-only statuses are excluded by default
(configurable in Settings).

## Install
Plugin Manager > Install. Admin page registers under Reports.
Uninstall deregisters the page and removes settings; no tables are created
and no order data is touched — reporting is read-only.

## License
GPL-3.0. See LICENSE.


## Graphs

Overview shows a sales trend column chart (gross sales bars with an orders line). Products, Categories and Manufacturers show top-10 revenue vs profit bar charts, and Tenders shows payment-method and zenX POS tender share charts. Charts are self-contained SVG/CSS (no external library), follow the same filters, and print with the report.

## Compatibility and changelog

- **v1.2.4 (2026-12-23):** Zen Cart **2.0.0 through 2.2.3**, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). Installer compatibility for Zen Cart 2.0.0/2.0.1 (ScriptedInstallHelpers arrived in 2.0.1 and the configuration-group signature changed in 2.1.0). No settings, data or feature changes.


## v1.2.5 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
