<?php
namespace AGWM;
defined('ABSPATH') || exit();
const TABS = [
    'queue' => 'Approval Queue',
    'rules' => 'Guardrail Rules',
    'history' => 'Batch Undo History',
    'audit' => 'Audit Log',
    'settings' => 'License & Settings',
];
add_action('admin_menu', static function () {
    add_submenu_page(
        'woocommerce',
        'Agent Guard',
        'Agent Guard',
        'manage_woocommerce',
        'agwm',
        __NAMESPACE__ . '\\page',
    );
});
function logs($filter, $offset = 0, $limit = 0)
{
    global $wpdb;
    $sql = 'SELECT * FROM ' . table('audit');
    if ($filter !== '') {
        $sql .= $wpdb->prepare(' WHERE event=%s', $filter);
    }
    return $wpdb->get_results($sql . ' ORDER BY id DESC' . ($limit ? " LIMIT $limit OFFSET $offset" : ''));
}
add_action('admin_post_agwm', static function () {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('Access denied.');
    }
    check_admin_referer('agwm');
    $post = wp_unslash($_POST);
    $act = sanitize_key($post['do'] ?? '');
    $tab = sanitize_key($post['tab'] ?? 'queue');
    $s = settings();
    try {
        if ($act === 'settings') {
            foreach (['routes', 'users', 'prefixes'] as $key) {
                $s[$key] = sanitize_text_field($post[$key]);
            }
            update_option('agwm_settings', $s);
            if (PRO_BUILD && !empty($post['license']) && current_user_can('manage_options')) {
                activate_license(trim($post['license']), trim($post['validator']));
            }
        } elseif ($act === 'rules') {
            $s['floor'] = max(0, (float) $post['floor']);
            if (pro()) {
                foreach (['zero', 'price', 'stock', 'delete', 'cap'] as $key) {
                    $s[$key] = (int) isset($post[$key]);
                }
                foreach (['drop', 'units', 'limit', 'window'] as $key) {
                    $s[$key] = max(1, (int) $post[$key]);
                }
                $s['drop'] = min(100, $s['drop']);
            }
            update_option('agwm_settings', $s);
        } elseif (pro() && in_array($act, ['csv', 'json'], true)) {
            header('Content-Type: ' . ($act === 'csv' ? 'text/csv' : 'application/json') . '; charset=utf-8');
            header("Content-Disposition: attachment; filename=agent-guard.$act");
            export_log(fopen('php://output', 'w'), logs(sanitize_key($post['event'] ?? '')), $act);
            exit();
        } elseif (pro() && in_array($act, ['approve', 'reject', 'undo'], true)) {
            review($act, sanitize_text_field($post['batch']), absint($post['qid'] ?? 0));
        } else {
            throw new \Exception('Action unavailable.');
        }
        $msg = 'Saved.';
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
    }
    wp_safe_redirect(
        add_query_arg(
            ['page' => 'agwm', 'tab' => $tab, 'result' => rawurlencode($msg)],
            admin_url('admin.php'),
        ),
    );
    exit();
});
function form($tab, $batch = '', $id = 0)
{
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('agwm')) . '">';
    foreach (['action' => 'agwm', 'tab' => $tab, 'batch' => $batch, 'qid' => $id] as $name => $value) {
        echo '<input type="hidden" name="' . $name . '" value="' . esc_attr($value) . '">';
    }
}
function button($action, $text, $primary = false)
{
    echo '<button class="button ' .
        ($primary ? 'button-primary' : '') .
        '" name="do" value="' .
        esc_attr($action) .
        '">' .
        esc_html($text) .
        '</button> ';
}
function field($s, $key, $label, $type = 'number')
{
    echo '<p><label>' .
        esc_html($label) .
        ' <input type="' .
        $type .
        '" name="' .
        $key .
        '" ' .
        ($type === 'number' ? 'min="0" step="any"' : 'class="large-text"') .
        ' value="' .
        esc_attr($s[$key]) .
        '"></label></p>';
}
function page()
{
    global $wpdb;
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    $paid = pro();
    $s = settings();
    $tab = sanitize_key($_GET['tab'] ?? 'queue');
    $offset = max(0, absint($_GET['pg'] ?? 0)) * 25;
    echo '<div class="wrap"><h1>Agent Guard · ' .
        ($paid ? 'Pro / ' . esc_html(tier(get_option('agwm_license'))) : 'Free') .
        '</h1><nav class="nav-tab-wrapper">';
    foreach (TABS as $key => $label) {
        echo '<a class="nav-tab ' .
            ($tab === $key ? 'nav-tab-active' : '') .
            '" href="?page=agwm&amp;tab=' .
            $key .
            '">' .
            $label .
            '</a>';
    }
    echo '</nav><div style="background:white;padding:22px;margin-top:18px;max-width:1100px">';
    if (isset($_GET['result'])) {
        echo '<p role="status">' . esc_html(wp_unslash($_GET['result'])) . '</p>';
    }
    if (!$paid) {
        echo '<p><strong>Pro adds approvals, batch undo and unlimited audit exports.</strong> <a href="https://whop.com/agent-guard/agent-guard-for-woocommerce-mcp-pro/" target="_blank" rel="noopener noreferrer">View Pro on Whop</a> · One-time · $49 Solo · $129 Studio · $199 Agency</p>';
    }
    if ($tab === 'settings') {
        form($tab);
        field($s, 'routes', 'Agent route patterns (comma separated, * matches any path)', 'text');
        field($s, 'users', 'Agent user IDs', 'text');
        field($s, 'prefixes', 'Consumer key prefixes only', 'text');
        if (PRO_BUILD && current_user_can('manage_options')) {
            field(['license' => ''], 'license', 'Signed license (leave blank to keep current)', 'password');
            field(
                ['validator' => get_option('agwm_validator', '')],
                'validator',
                'Optional Whop validation bridge (HTTPS, checked on activation)',
                'url',
            );
        } elseif (!PRO_BUILD) {
            echo '<p>Install the Pro ZIP to activate a signed license.</p>';
        }
        button('settings', 'Save settings', true);
        echo '</form>';
    } elseif ($tab === 'rules') {
        form($tab);
        foreach (
            [
                'zero' => 'Anti-$0 Price Guard',
                'price' => 'Max Price Drop · require approval',
                'delete' => 'Delete Protection · block',
                'stock' => 'Bulk Stock-Zero · require approval',
                'cap' => 'Batch Write Cap · block',
            ]
            as $k => $label
        ) {
            if (!$paid && $k !== 'zero') {
                continue;
            }
            echo '<p><label><input type="checkbox" name="' .
                $k .
                '" ' .
                checked(!$paid || $s[$k], true, false) .
                disabled(!$paid, true, false) .
                '> <strong>' .
                $label .
                '</strong></label></p>';
            if ($k === 'zero') {
                field($s, 'floor', 'Minimum price');
            }
            if ($k === 'price') {
                field($s, 'drop', 'Drop above (%)');
            }
            if ($k === 'stock') {
                field($s, 'units', 'Stock decrease above (units)');
            }
            if ($k === 'cap') {
                field($s, 'limit', 'Maximum writes');
                field($s, 'window', 'Window (seconds)');
            }
        }
        button('rules', 'Save rules', true);
        echo '</form>';
    } elseif ($tab === 'audit') {
        $filter = sanitize_key($_GET['event'] ?? '');
        echo '<form><input type="hidden" name="page" value="agwm"><input type="hidden" name="tab" value="audit"><select name="event">';
        foreach (
            ['', 'intercepted', 'blocked', 'queued', 'approved', 'rejected', 'rolled_back', 'failed']
            as $e
        ) {
            echo '<option value="' .
                $e .
                '" ' .
                selected($filter, $e, false) .
                '>' .
                ($e ?: 'All events') .
                '</option>';
        }
        echo '</select> <button class="button">Filter</button></form>';
        if ($paid) {
            form($tab);
            echo '<input type="hidden" name="event" value="' . esc_attr($filter) . '">';
            button('csv', 'Export CSV');
            button('json', 'Export JSON');
            echo '</form>';
        }
        $rows = logs($filter, $offset, 26);
        echo '<table class="widefat striped"><tr><th>UTC</th><th>User</th><th>Event</th><th>Batch</th><th>Details</th></tr>';
        foreach (array_slice($rows, 0, 25) as $r) {
            echo '<tr>';
            foreach (['created_at', 'actor', 'event', 'batch_id', 'details'] as $key) {
                echo '<td style="overflow-wrap:anywhere">' . esc_html($r->$key) . '</td>';
            }
            echo '</tr>';
        }
        echo '</table>';
    } elseif ($paid && in_array($tab, ['queue', 'history'], true)) {
        $history = $tab === 'history';
        $q = table('queue');
        $st = table('snapshots');
        $sql = $history
            ? "SELECT q.*,s.snapshot FROM $q q JOIN $st s ON s.queue_id=q.id WHERE q.status IN ('approved','rolled_back','failed')"
            : "SELECT * FROM $q WHERE status='pending'";
        $rows = $wpdb->get_results("$sql ORDER BY id DESC LIMIT 26 OFFSET $offset");
        if (!$rows) {
            echo '<p>' . ($history ? 'No executed batches yet.' : 'No changes awaiting approval.') . '</p>';
        }
        $shown = [];
        foreach (array_slice($rows, 0, 25) as $r) {
            $payload = json_decode($r->payload, true);
            echo '<section id="item-' .
                (int) $r->id .
                '"><hr><h3>#' .
                (int) $r->id .
                ' · ' .
                esc_html($r->batch_id) .
                ' · ' .
                esc_html($r->status) .
                '</h3><p>' .
                esc_html("$r->created_at UTC · User $r->actor · " . implode(', ', $payload['rules'])) .
                '</p>';
            echo '<details><summary>' .
                (int) $r->operations .
                ' changes · ' .
                ($history ? 'Pre-change snapshot' : 'Review diff') .
                '</summary>';
            if ($history) {
                echo '<pre style="overflow:auto">' .
                    esc_html(json_encode(json_decode($r->snapshot), JSON_PRETTY_PRINT)) .
                    '</pre>';
            } else {
                echo '<table class="widefat striped"><tr><th>Object</th><th>Field</th><th>Before</th><th>After</th></tr>';
                foreach ($payload['ops'] as $op) {
                    foreach ($op['diff'] as $key => $v) {
                        echo '<tr><td>' .
                            esc_html($op['kind'] . ' #' . $op['id']) .
                            '</td><td>' .
                            esc_html($key) .
                            '</td><td style="color:#a00">' .
                            esc_html(encode($v['before'])) .
                            '</td><td style="color:#065">' .
                            esc_html(encode($v['after'])) .
                            '</td></tr>';
                    };
                }
                echo '</table>';
            }
            echo '</details>';
            if (!$history) {
                form($tab, $r->batch_id, $r->id);
                button('approve', 'Approve', true);
                button('reject', 'Reject');
                echo '</form>';
            }
            if (!isset($shown[$r->batch_id]) && in_array($r->status, ['pending', 'approved'], true)) {
                form($tab, $r->batch_id);
                if ($history) {
                    button('undo', 'Undo Batch', true);
                } else {
                    button('approve', 'Approve Batch');
                    button('reject', 'Reject Batch');
                }
                echo '</form>';
                $shown[$r->batch_id] = true;
            }
            echo '</section>';
        }
    }
    if ($offset) {
        echo '<a href="' . esc_url(add_query_arg('pg', $offset / 25 - 1)) . '">Newer</a> ';
    }
    if (isset($rows) && count($rows) > 25) {
        echo '<a href="' . esc_url(add_query_arg('pg', $offset / 25 + 1)) . '">Older</a>';
    }
    echo '</div></div>';
}
