<?php
namespace AGWM;
defined('ABSPATH') || exit();

function items($value)
{
    return preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
}
function matched($r, $s)
{
    $path = strtolower($r->get_route());
    foreach (items($s['routes']) as $pattern) {
        $pattern = str_replace('/wp-json/', '/', strtolower($pattern));
        if (preg_match('~^' . str_replace('\*', '.*', preg_quote($pattern, '~')) . '$~D', $path)) {
            return true;
        }
    }
    if (!str_starts_with($path, '/wc/v3/')) {
        return false;
    }
    if (
        $r->get_header('x-agent-guard-source') ||
        preg_match(
            '/mcp|agent|openai|claude|gpt|anthropic|gemini|copilot/i',
            (string) $r->get_header('user-agent'),
        ) ||
        in_array((string) get_current_user_id(), items($s['users']), true)
    ) {
        return true;
    }
    $basic = base64_decode(substr((string) $r->get_header('authorization'), 6), true);
    foreach (items($s['prefixes']) as $prefix) {
        foreach (
            [$_SERVER['PHP_AUTH_USER'] ?? '', $r->get_param('consumer_key'), explode(':', (string) $basic)[0]]
            as $key
        ) {
            if (is_string($key) && str_starts_with($key, $prefix)) {
                return true;
            }
        };
    }
    return false;
}
function object_for($kind, $id)
{
    $o = match ($kind) {
        'orders' => wc_get_order($id),
        'coupons' => new \WC_Coupon($id),
        default => wc_get_product($id),
    };
    if (!$o || $id <= 0 || $o->get_id() != $id || ($kind === 'variations' && !$o->is_type('variation'))) {
        throw new \Exception('Unknown object.');
    }
    return $o;
}
const FIELDS = [
    'products' => [
        'name',
        'sku',
        'status',
        'regular_price',
        'sale_price',
        'manage_stock',
        'stock_quantity',
        'stock_status',
        'description',
        'short_description',
        'weight',
        'featured',
    ],
    'variations' => [
        'sku',
        'status',
        'regular_price',
        'sale_price',
        'manage_stock',
        'stock_quantity',
        'stock_status',
        'description',
        'weight',
    ],
    'orders' => ['status', 'customer_note'],
    'coupons' => [
        'code',
        'amount',
        'discount_type',
        'description',
        'usage_limit',
        'free_shipping',
        'individual_use',
        'minimum_amount',
        'maximum_amount',
        'status',
    ],
];
function parse_ops($path, $method, $p)
{
    $parent = 0;
    $routeId = 0;
    $tool = '';
    if (
        preg_match(
            '~^/wc/v3/(?:products/(\d+)/)?(products|variations|orders|coupons)(?:/(\d+|batch))?/?$~iD',
            $path,
            $m,
        )
    ) {
        $kind = strtolower($m[2]);
        $parent = (int) $m[1];
        $routeId = (int) ($m[3] ?? 0);
    } else {
        $args = $p['params']['arguments'] ?? ($p['arguments'] ?? $p);
        $tool = $args['ability_name'] ?? ($p['params']['name'] ?? ($p['tool'] ?? $path));
        $p = $args['parameters'] ?? ($args['input'] ?? $args);
        if (!preg_match('~(?:^|[/_.-])(product|variation|order|coupon)s?(?:[/_.-]|$)~i', $tool, $m)) {
            throw new \Exception();
        }
        $kind = strtolower($m[1]) . 's';
        if (preg_match('~delete|remove~i', $tool)) {
            $method = 'DELETE';
        }
        if (isset($args['ability_name']) && function_exists('wp_get_ability')) {
            $ability = wp_get_ability($tool);
            if (!$ability || $ability->check_permissions($p) !== true) {
                throw new \Exception();
            }
        }
    }
    $ops = [];
    $append = static function ($kind, $id, $data, $delete, $parent = 0) use (&$ops) {
        if (!is_array($data) || !$id) {
            throw new \Exception();
        }
        $delete = $delete || ($data['status'] ?? '') === 'trash' || !empty($data['delete']);
        unset($data['id'], $data['force'], $data['delete'], $data['batch_id']);
        if ($delete) {
            $data = ['status' => 'trash'];
        }
        $keys = FIELDS[$kind];
        if (!$data || array_diff(array_keys($data), $keys)) {
            throw new \Exception();
        }
        $cap = match ($kind) {
            'orders' => 'shop_orders',
            'coupons' => 'shop_coupons',
            default => 'products',
        };
        if (!wc_rest_check_post_permissions(rtrim($cap, 's'), $delete ? 'delete' : 'edit', $parent ?: $id)) {
            throw new \Exception();
        }
        $o = object_for($kind, $id);
        if ($o->get_status('edit') === 'trash' || ($parent && $o->get_parent_id() != $parent)) {
            throw new \Exception();
        }
        $diff = [];
        foreach ($data as $key => $after) {
            if ($key === 'stock_quantity' && $after !== null && !is_numeric($after)) {
                throw new \Exception();
            }
            if (in_array($key, ['manage_stock', 'featured', 'free_shipping', 'individual_use'], true)) {
                $after = filter_var($after, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($after === null) {
                    throw new \Exception();
                }
            }
            if (!is_scalar($after) && !($key === 'stock_quantity' && is_null($after))) {
                throw new \Exception();
            }
            $diff[$key] = ['before' => $o->{"get_$key"}('edit'), 'after' => $after];
        }
        $ops[] = compact('kind', 'id', 'diff', 'delete');
    };
    if (isset($p['update']) || isset($p['delete']) || isset($p['create'])) {
        if (array_diff(array_keys($p), ['create', 'update', 'delete', 'batch_id']) || !empty($p['create'])) {
            throw new \Exception();
        }
        foreach ($p['update'] ?? [] as $row) {
            $append($kind, (int) $row['id'], $row, false, $parent);
        }
        foreach ($p['delete'] ?? [] as $id) {
            $append($kind, (int) (is_array($id) ? $id['id'] : $id), [], true, $parent);
        }
    } else {
        $id = $routeId ?: (int) ($p['id'] ?? ($p['product_id'] ?? 0));
        unset($p['product_id']);
        $children = $p['variations'] ?? [];
        unset($p['variations']);
        if ($children && (!$id || $kind !== 'products')) {
            throw new \Exception();
        }
        if (!$children || array_diff(array_keys($p), ['id']) || $method === 'DELETE') {
            $append($kind, $id, $p, $method === 'DELETE', $parent);
        }
        foreach ($children as $row) {
            $append('variations', (int) $row['id'], $row, false, $id);
        }
    }
    if (!$ops) {
        throw new \Exception();
    }
    return $ops;
}
function zero_price($data, $floor)
{
    foreach ($data as $key => $value) {
        if (is_array($value) && zero_price($value, $floor)) {
            return true;
        }
        if (
            in_array($key, ['regular_price', 'sale_price'], true) &&
            !($key === 'sale_price' && $value === '') &&
            (!is_numeric($value) ||
                (float) $value <= 0 ||
                (float) $value < $floor ||
                (float) wc_format_decimal($value, wc_get_price_decimals()) <= 0)
        ) {
            return true;
        }
    }
    return false;
}
function blocked($batch, $rule, $reason, $diff)
{
    $code = 'agent_guard_blocked';
    $body = compact('code', 'rule', 'reason', 'diff');
    audit('blocked', $batch, $body);
    return new \WP_REST_Response($body, 403);
}
function intercept($result, $r)
{
    if ($result !== null || !in_array($r->get_method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        return $result;
    }
    $s = settings();
    if (!matched($r, $s)) {
        return null;
    }
    $path = $r->get_route();
    $method = $r->get_method();
    $json = $r->get_json_params();
    $p = array_replace($r->get_query_params(), $r->get_body_params(), is_array($json) ? $json : []);
    unset($p['consumer_key'], $p['consumer_secret'], $p['_wpnonce'], $p['rest_route'], $p['_method']);
    if (
        !str_starts_with(strtolower($path), '/wc/v3/') &&
        $method === 'POST' &&
        !str_starts_with(strtolower($path), '/wp-abilities/')
    ) {
        $rpc = $p['method'] ?? '';
        $tool = $p['params']['arguments']['ability_name'] ?? ($p['params']['name'] ?? '');
        if (
            in_array(
                $rpc,
                [
                    'initialize',
                    'notifications/initialized',
                    'ping',
                    'tools/list',
                    'resources/list',
                    'resources/read',
                    'prompts/list',
                    'prompts/get',
                ],
                true,
            ) ||
            ($rpc === 'tools/call' &&
                (in_array($tool, ['mcp-adapter-discover-abilities', 'mcp-adapter-get-ability-info'], true) ||
                    (is_string($tool) &&
                        preg_match('~^woocommerce[/\-][a-z-]+-(query|get|lookup)$~D', $tool))))
        ) {
            return null;
        }
    }
    $client = $r->get_header('x-agent-guard-batch') ?: $p['batch_id'] ?? '';
    $batch =
        $client && is_string($client)
            ? substr(hash('sha256', get_current_user_id() . '|' . $client), 0, 24)
            : wp_generate_uuid4();
    try {
        $paid = pro();
        audit('intercepted', $batch, compact('path', 'method'));
        $ops = [];
        try {
            $ops = parse_ops($path, $method, $p);
        } catch (\Throwable $e) {
        }
        if ((!$paid || $s['zero']) && zero_price($p, $s['floor'])) {
            return blocked($batch, 'anti_zero', 'Price is zero, invalid or below the floor.', $ops);
        }
        if (!$paid) {
            return null;
        }
        if (!$ops) {
            return blocked(
                $batch,
                'unsupported',
                'Cannot safely review this operation or verify access.',
                $ops,
            );
        }
        return enqueue($batch, $s, $ops, compact('method', 'path', 'p', 'ops'));
    } catch (\Throwable $e) {
        return new \WP_REST_Response(
            [
                'code' => 'agent_guard_blocked',
                'rule' => 'storage',
                'reason' => 'Review service unavailable. Retry later.',
                'diff' => [],
            ],
            403,
        );
    }
}
