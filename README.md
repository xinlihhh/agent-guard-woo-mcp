# Agent Guard for WooCommerce MCP

The MIT Free edition checks matched WooCommerce writes for zero, invalid or below-minimum prices and keeps the latest 50 audit events. Other writes continue through WooCommerce.

[Try the browser demo](https://xinlihhh.github.io/agent-guard-woo-mcp-demo/). It simulates Free and Pro features without connecting to a store.

## Install Free

1. Download [agent-guard-woo-mcp-free.zip](https://github.com/xinlihhh/agent-guard-woo-mcp/releases/download/v1.0.1/agent-guard-woo-mcp-free.zip).
2. In a staging store, open **Plugins → Add Plugin → Upload Plugin**, install the ZIP and activate it.
3. Open **WooCommerce → Agent Guard → License & Settings**. Add your dedicated agent user IDs. Use the route pattern `/wc/v3/*` only if you want to check every WooCommerce REST v3 client. A client can omit identifying headers.
4. As a matched user, try setting a paid test product's regular price to zero. Expect HTTP 403 with `agent_guard_blocked`. Check that the price is unchanged and the audit log records the block.

## Scope and testing

Requires WordPress 6.9+, WooCommerce 11.4+ and PHP 8.1+. Use the WordPress MCP Adapter for MCP access. REST clients can connect directly.

The WooCommerce 11.4.1 sandbox used legacy order storage. High-Performance Order Storage (HPOS) and live Whop authorization were not verified in Round 1.

The separate Pro review workflow blocks creates and refunds. Free does not provide that blanket restriction, approvals or batch undo.

## [Agent Guard Pro](https://whop.com/agent-guard/agent-guard-for-woocommerce-mcp-pro/)

Pay once for the approval queue, before/after diffs, guardrail rules, batch undo and CSV/JSON audit exports.

- [Solo $49](https://whop.com/checkout/plan_3zvusCLo2j6Oq) covers one WooCommerce site and includes lifetime updates for v1.x.
- [Studio $129](https://whop.com/checkout/plan_CYksZBlC1BUSS) covers up to five sites and adds priority email support.
- [Agency $199](https://whop.com/checkout/plan_zHKJUTRtU3ABD) covers unlimited client sites and adds agency transfer rights.

Download the Pro ZIP on Whop and message the seller there for a signed license. Enter it in **WooCommerce → Agent Guard → License & Settings**.

## License

[MIT](LICENSE)
