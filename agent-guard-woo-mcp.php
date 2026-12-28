<?php
/**
 * Plugin Name: Agent Guard for WooCommerce MCP
 * Description: Screen agent writes before they reach WooCommerce.
 * Version: 1.0.0
 * Requires PHP: 8.1
 * Requires at least: 6.9
 * Requires Plugins: woocommerce
 * WC requires at least: 11.4
 * WC tested up to: 11.4
 * License: MIT
 */
namespace AGWM;
defined('ABSPATH') || exit();
const PRO_BUILD = false;
if (PRO_BUILD) {
    require_once __DIR__ . '/license.php';
    require_once __DIR__ . '/review.php';
}
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/admin.php';

function pro(): bool
{
    return PRO_BUILD && tier((string) get_option('agwm_license', '')) !== '';
}
function settings(): array
{
    return (array) get_option('agwm_settings', []) + [
        'routes' => '/mcp/*, /wp/v2/mcp/*, /wc-mcp/*, /wp-abilities/v1/abilities/woocommerce/*',
        'users' => '',
        'prefixes' => '',
        'floor' => 0,
        'zero' => 1,
        'drop' => 30,
        'price' => 1,
        'delete' => 1,
        'stock' => 1,
        'units' => 50,
        'cap' => 1,
        'limit' => 100,
        'window' => 60,
    ];
}
function table($name)
{
    global $wpdb;
    return $wpdb->prefix . 'agwm_' . $name;
}
function install()
{
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $schema = [
        'audit' => "event varchar(32) NOT NULL,\n details longtext NOT NULL,\n KEY event (event)",
        'queue' =>
            "status varchar(24) NOT NULL,\n payload longtext NOT NULL,\n applied longtext NULL,\n operations int NOT NULL,\n KEY status (status)",
        'snapshots' =>
            "queue_id bigint unsigned NOT NULL,\n snapshot longtext NOT NULL,\n UNIQUE KEY queue_id (queue_id)",
    ];
    foreach ($schema as $name => $extra) {
        if (!PRO_BUILD && $name !== 'audit') {
            continue;
        }
        dbDelta(
            'CREATE TABLE ' .
                table($name) .
                " (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 batch_id varchar(64) NOT NULL,
 actor bigint unsigned NOT NULL,
 created_at datetime NOT NULL,
 $extra,
 PRIMARY KEY  (id),
 KEY batch_id (batch_id)
) " .
                $wpdb->get_charset_collate() .
                ';',
        );
    }
    update_option('agwm_schema', PRO_BUILD ? '1-pro' : '1-free');
}
add_action('admin_init', static function () {
    if (get_option('agwm_schema') !== (PRO_BUILD ? '1-pro' : '1-free')) {
        install();
    }
});
function record($table, $batch, $values)
{
    global $wpdb;
    if (
        !$wpdb->insert(
            table($table),
            $values + [
                'actor' => get_current_user_id(),
                'batch_id' => $batch,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ],
        )
    ) {
        throw new \Exception('Storage unavailable.');
    }
    return (int) $wpdb->insert_id;
}
function encode($value)
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}
function audit($event, $batch, $details = [])
{
    global $wpdb;
    record('audit', $batch, ['event' => $event, 'details' => encode($details)]);
    if (!PRO_BUILD) {
        $t = table('audit');
        $old = $wpdb->get_var("SELECT id FROM $t ORDER BY id DESC LIMIT 1 OFFSET 50");
        if ($old) {
            $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE id<=%d", $old));
        }
    }
}
register_activation_hook(__FILE__, __NAMESPACE__ . '\\install');
add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true,
        );
    }
});
add_filter('rest_dispatch_request', __NAMESPACE__ . '\\intercept', 1, 2);
