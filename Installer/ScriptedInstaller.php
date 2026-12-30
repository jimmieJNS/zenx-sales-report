<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Sales Report installer (v1.2.4).
 * Creates Configuration > zenX Sales Report settings and the
 * Reports > zenX Sales Report admin page. No tables: reporting
 * is read-only. Uninstall deregisters the page and settings.
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys)
     *  arrived in Zen Cart 2.0.1; on 2.0.0 do the same work directly. */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration';
        $exists = $db->Execute("SELECT configuration_id FROM " . $configTable
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform($configTable, $data);
    }

    /** addConfigurationGroup() arrived in Zen Cart 2.0.1 with a
     *  (string $title, array $properties) signature; the array-only form
     *  arrived in 2.1.0. On 2.0.0 insert directly (existing group with
     *  the same title is reused, matching 2.1+ behaviour). */
    private function zenxAddConfigurationGroup(array $properties): int
    {
        if (method_exists($this, 'addConfigurationGroup')) {
            $params = (new ReflectionMethod($this, 'addConfigurationGroup'))->getParameters();
            $type = !empty($params) ? $params[0]->getType() : null;
            if ($type instanceof ReflectionNamedType && $type->getName() === 'string') {
                // Zen Cart 2.0.1's addConfigurationGroup() fatals in its
                // sort_order fix-up when no sort_order is supplied, so
                // pass a placeholder and then set sort_order to the new
                // group id, matching 2.1+ behaviour.
                $placeholder = empty($properties['sort_order']);
                if ($placeholder) $properties['sort_order'] = 9999;
                $groupId = (int)$this->addConfigurationGroup(
                    (string)($properties['configuration_group_title'] ?? ''), $properties);
                if ($placeholder && $groupId > 0) {
                    global $db;
                    $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP
                        : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration_group';
                    $db->Execute("UPDATE " . $groupTable . " SET sort_order = " . $groupId
                        . " WHERE configuration_group_id = " . $groupId);
                }
                return $groupId;
            }
            return (int)$this->addConfigurationGroup($properties);
        }
        global $db;
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration_group';
        $title = (string)($properties['configuration_group_title'] ?? '');
        $exists = $db->Execute("SELECT configuration_group_id FROM " . $groupTable
            . " WHERE configuration_group_title = '" . $db->prepare_input($title) . "' LIMIT 1");
        if (!$exists->EOF) return (int)$exists->fields['configuration_group_id'];
        $data = [];
        foreach (['configuration_group_title', 'configuration_group_description',
                  'sort_order', 'visible'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform($groupTable, $data);
        $insertId = (int)$db->insert_ID();
        if (empty($data['sort_order']) && $insertId > 0) {
            $db->Execute("UPDATE " . $groupTable . " SET sort_order = " . $insertId
                . " WHERE configuration_group_id = " . $insertId);
        }
        return $insertId;
    }
    private function installSettings(): void
    {
        $groupId = $this->zenxAddConfigurationGroup([
            'configuration_group_title' => 'zenX Sales Report',
            'configuration_group_description' => 'Sales, profit, cashier and tender reporting settings',
            'visible' => 1,
        ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        $settings = [
            'ZENX_SALES_REPORT_ENABLED' => ['Sales Report Enabled', 'true', 'Enable zenX Sales Report.', $bool],
            'ZENX_SALES_REPORT_EXCLUDED_STATUSES' => ['Excluded Order Status IDs', '8,9,12',
                'Comma-separated order status IDs left out of reports by default (8 Cancelled, 9 Refunded, 12 Quote Only on a standard install).', null],
            'ZENX_SALES_REPORT_LOW_MARGIN' => ['Low Margin Highlight %', '10',
                'Product/category/manufacturer rows with margin under this percent are highlighted.', null],
            'ZENX_SALES_REPORT_ACCT_GRANULARITY' => ['Accounting Journal Granularity', 'daily',
                'Accounting export journal entries: daily (one per day) or period (one for the whole range).',
                "zen_cfg_select_option(['daily', 'period'], "],
            'ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE' => ['Xero Tax Rate Name', 'Tax Exempt',
                'Tax rate name written into the Xero manual-journal export; must match a tax rate in Xero.', null],
            'ZENX_SALES_REPORT_ACCT_CLEARING' => ['Accounting Account: Clearing', 'Undeposited Funds|1000',
                'Name|Code for the clearing/undeposited-funds account debited in accounting exports.', null],
            'ZENX_SALES_REPORT_ACCT_SALES' => ['Accounting Account: Merchandise Sales', 'Merchandise Sales|4000',
                'Name|Code for merchandise sales income.', null],
            'ZENX_SALES_REPORT_ACCT_LABOR' => ['Accounting Account: Labor Income', 'Labor Income|4100',
                'Name|Code for labor/service income.', null],
            'ZENX_SALES_REPORT_ACCT_SHIPPING' => ['Accounting Account: Shipping Income', 'Shipping Income|4200',
                'Name|Code for shipping charged to customers.', null],
            'ZENX_SALES_REPORT_ACCT_TAX' => ['Accounting Account: Sales Tax Payable', 'Sales Tax Payable|2200',
                'Name|Code for sales tax collected, owed to the state.', null],
            'ZENX_SALES_REPORT_ACCT_DISCOUNTS' => ['Accounting Account: Discounts Given', 'Discounts Given|4900',
                'Name|Code for coupons, discounts and store credit given.', null],
            'ZENX_SALES_REPORT_ACCT_FEES' => ['Accounting Account: Fees & Surcharges', 'Fees & Surcharges|4300',
                'Name|Code for card surcharges and other order fees charged.', null],
            'ZENX_SALES_REPORT_ACCT_OTHER' => ['Accounting Account: Other Income', 'Other Income|4400',
                'Name|Code for other order-total adjustments and rounding.', null],
        ];
        $sort = 1;
        foreach ($settings as $key => [$title, $default, $description, $setFunction]) {
            $properties = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $description,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ];
            if ($setFunction !== null) $properties['set_function'] = $setFunction;
            $this->zenxAddConfigurationKey($key, $properties);
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('zenxSalesReport')) {
                zen_register_admin_page('zenxSalesReport', 'BOX_ZENX_SALES_REPORT', 'FILENAME_ZENX_SALES_REPORT', '', 'reports', 'Y', 30);
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('zenxSalesReport','BOX_ZENX_SALES_REPORT','FILENAME_ZENX_SALES_REPORT','','reports','Y',30)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'zenxSalesReport')");
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (2, 'zenxSalesReport')");
    }

    protected function executeInstall()
    {
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['zenxSalesReport']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key = 'zenxSalesReport'");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key = 'zenxSalesReport'");
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'ZENX_SALES_REPORT_%'");
        $db->Execute("DELETE FROM " . $groupTable . " WHERE configuration_group_title = 'zenX Sales Report'");
        parent::executeUninstall();
    }
}
