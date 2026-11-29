# Changelog

All notable changes to this extension are documented here. The format
is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [1.3.1] - 2026-11-29

### Fixed
- Unit tests no longer call `setAccessible()` on reflection objects, which has had no effect since PHP 8.1 and is deprecated in PHP 8.5.

## [1.3.0] - 2026-11-03

### Upgrade notes
- Run `bin/magento setup:upgrade`. It adds one table, `panth_aiv_agent_daily` (browser agent tool calls per day, store view and tool). Existing data is kept.
- Everything new in this release is experimental and switched off by default. Nothing changes for shoppers or for browsers without WebMCP until you turn it on under Stores > Configuration > Panth Infotech > AI Visibility > Browser AI Agents (WebMCP, Experimental).
- Saving the WebMCP settings, the module switch, "Track Visits from AI Assistants" or the landing sample rate now refreshes the page cache automatically, so cached pages follow the new settings at once.

### Added
- Shop tools for browser AI agents through WebMCP (experimental). When switched on, the storefront registers tools that a browser agent can call on the shopper's behalf: search products, product details, view cart and, only when you also select it, add to cart. Add to cart uses the store's normal cart form, adds to the shopper's own cart, never checks out and reports success only when the item really reached the cart. Tool results contain catalogue and cart lines only, never customer data, and catalogue text is returned as plain text.
- The tools file is loaded only by browsers that support WebMCP, asynchronously; the storefront snippet grows by about 200 bytes and other browsers download nothing. An optional origin trial token can be printed per store view.
- Counting of browser agent use: tool calls, read-tool error share, agent sessions, items added and not added to the cart, stored per day and store view.
- Orders placed in a browser session that used the tools get their own channel "Browser agent (WebMCP)" (a confirmed AI referral still takes precedence). These orders are shown separately in the order grid and order view and are never counted as confirmed AI orders or as probable AI orders.
- "Browser agents (WebMCP)" card on the dashboard with status, calls per tool, error share, sessions, items added, orders and revenue for the selected period; CSV export "agent_daily"; a short WebMCP block in the weekly email when there was activity.
- Simulator option `--webmcp-sessions=N` for test data.

### Changed
- Confirmed AI order figures everywhere (dashboard, CSV, weekly email, fix verification and recommendations) count only orders with a confirmed AI referral.
- The signed browser agent cookie is refreshed at most once an hour while an agent is active and is deleted when the customer logs out.
