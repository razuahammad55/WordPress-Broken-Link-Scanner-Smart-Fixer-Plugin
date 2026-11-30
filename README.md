# Broken Link Scanner & Smart Fixer

An early, **not production-ready** WordPress plugin implementation. It is not a complete implementation of the requested specification; see [architecture and limitations](docs/ARCHITECTURE.md) and [test report](docs/TESTING.md) before use. Do not deploy on a production site.

## Installation

Copy the `broken-link-smart-fixer` directory into `wp-content/plugins/`. Activate and visit **Link Scanner**. Requires WordPress 6.2+, PHP 8.0+, PHP cURL, and MySQL/MariaDB advisory-lock support. Test on a disposable staging site first and back up the database.

## Guide

1. Select public post types and internal/external link options in Settings.
2. Start a scan on Scan Website. Keep the page open for AJAX progress or configure a reliable WP-Cron runner. Pause, resume or cancel as needed. Each new scan creates a separate snapshot.
3. Review confirmed 404/410 results on Broken Links. Other errors are counted separately. Suggestions on Smart Fixer are URL-similarity hints, not semantic validation.
4. Open Manual edit, choose a verified replacement and a scope, then confirm. Only exact `href` and `src` attributes in post content and excerpts and supported exact URL values in post metadata are modified. Serialized arrays and JSON are handled conservatively; objects and references are refused. Review all sources and rescan after changes.
5. Use History to undo an edit. Undo refuses to overwrite content changed since the repair. Deactivation and uninstall preserve data and backups.

## Important gaps

This version does not implement comprehensive site-wide storage coverage, automatic fixes, all requested filters, data retention, large-scale bulk operations, or many requested statistics. Some Elementor/ACF metadata can be edited, but format and integration coverage is incomplete and builder cache invalidation is not implemented. Redirects are tracked but redirect chains are not displayed. Repairs bypass post-save hooks and revisions and are not appropriate for production. Security has not been independently audited. The HTTP checker pins resolved public addresses per redirect and rejects private networks, but it has not undergone an independent security audit. Ports other than 80 and 443 are blocked, and requests bypass WordPress HTTP filters and configured proxies. Matching uses URL, title and content keyword evidence where a public destination post can be resolved; it cannot prove semantic relevance.

The scanner also discovers absolute URLs in approved comments, taxonomy descriptions and selected widget/theme options, and relative href/src values in post content and excerpts. These additional sources are discovery-only. Scan scheduling and administrator email notices are configurable; delivery requires a functioning WP-Cron and WordPress mail setup. CSV export downloads the latest complete or partial scan. Checks are sequential, one URL per worker invocation; long scans require reliable WP-Cron. Bulk repair is capped at 100 editable locations per operation. Repairs use the WordPress HTML parser and do not modify arbitrary plain text, block JSON attributes in post content, CSS, or script content.

Optional frontend crawling is disabled by default. When enabled, it makes unauthenticated GET requests to public same-origin pages under the site path, with configurable page/depth caps and a 1 MB response limit. Query URLs, administrative and common transactional paths are not crawled; GET requests can still trigger actions in third-party code. Links in rendered HTML are discovery-only, and JavaScript is not executed. Inaccessible and partial pages are shown on the overview.
