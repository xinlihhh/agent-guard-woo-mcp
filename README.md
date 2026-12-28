# Agent Guard for WooCommerce MCP

The MIT Free edition checks matched WooCommerce writes for zero, invalid or below-minimum prices and keeps the latest 50 audit events. Other writes continue through WooCommerce.

[Try the browser demo](https://xinlihhh.github.io/agent-guard-woo-mcp-demo/). It simulates Free and Pro features without connecting to a store.

## Install Free

1. Download [agent-guard-woo-mcp-free.zip](https://github.com/xinlihhh/agent-guard-woo-mcp/releases/download/v1.0.0/agent-guard-woo-mcp-free.zip).
2. In a staging store, open **Plugins → Add Plugin → Upload Plugin**, install the ZIP and activate it.
3. Open **WooCommerce → Agent Guard → License & Settings**. Add your dedicated agent user IDs. Use the route pattern `/wc/v3/*` only if you want to check every WooCommerce REST v3 client. A client can omit identifying headers.
4. As a matched user, try setting a paid test product's regular price to zero. Expect HTTP 403 with `agent_guard_blocked`. Check that the price is unchanged and the audit log records the block.

## Scope and testing

Requires WordPress 6.9+, WooCommerce 11.4+ and PHP 8.1+. Use the WordPress MCP Adapter for MCP access. REST clients can connect directly.

The WooCommerce 11.4.1 sandbox used legacy order storage. High-Performance Order Storage (HPOS) and live Whop authorization were not verified in Round 1.

The separate Pro review workflow blocks creates and refunds. Free does not provide that blanket restriction, approvals or batch undo.

## License

[MIT](LICENSE)
