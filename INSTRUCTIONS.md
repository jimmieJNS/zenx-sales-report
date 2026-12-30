# zenX Sales Report — instructions

1. Install via Plugin Manager, then open **Reports > zenX Sales Report**.
2. Pick a period, or just type From/To dates (Period switches to Custom automatically), channel and manufacturer, then
   **Run report**. Every tab uses the same filters.
3. **Overview** shows profit and margin. Watch **cost coverage**: below
   100% means some sold lines have no cost on the product, so profit only
   covers the lines that do. Fill in product costs to raise coverage.
4. **Products / Categories / Manufacturers** highlight rows under the
   low-margin threshold (Settings tab, default 10%).
5. **Cashiers** and the POS tender split fill in once zenX POS sales exist;
   legacy POS and online sales appear under **Tenders** by payment method.
6. **Report CSV** downloads the current tab with the current filters.
   **Print** gives a clean paper/PDF copy.
7. **Accounting export** downloads a balanced summary journal for the dates
   shown (one entry per day, or one for the whole period — Settings):
   QuickBooks Desktop (IIF), QuickBooks Online (CSV), Xero, Wave,
   FreshBooks, Sage or Accounting CSV. Sales tax goes to the Sales Tax Payable
   account, so an accountant can import the month instead of re-typing it.
   Set the account names/codes in Settings to match the accounting program's
   chart of accounts first. Import each period once only, and back up the
   accounting file before importing. Wave and FreshBooks cannot import
   journal entries from CSV in their own screens — those files are for
   Wave Connect / an accountant or importer.
8. Settings: excluded order statuses (default Cancelled, Refunded,
   Quote Only), the low-margin threshold, and the accounting account mapping.


## Graphs

Overview shows a sales trend column chart (gross sales bars with an orders line). Products, Categories and Manufacturers show top-10 revenue vs profit bar charts, and Tenders shows payment-method and zenX POS tender share charts. Charts are self-contained SVG/CSS (no external library), follow the same filters, and print with the report.

## Compatibility and changelog

- **v1.2.4 (2026-12-23):** Zen Cart **2.0.0 through 2.2.3**, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). Installer compatibility for Zen Cart 2.0.0/2.0.1 (ScriptedInstallHelpers arrived in 2.0.1 and the configuration-group signature changed in 2.1.0). No settings, data or feature changes.


## v1.2.5 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
