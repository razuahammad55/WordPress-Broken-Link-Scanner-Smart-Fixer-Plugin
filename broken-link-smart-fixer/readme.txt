=== Broken Link Scanner & Smart Fixer ===
Requires at least: 6.2
Requires PHP: 8.0
Stable tag: 0.3.0
License: GPLv2 or later

This is a prototype, not a production-ready release. Test only on a staging site with a current database backup. PHP cURL and a MySQL/MariaDB database with advisory-lock support are required.

== Installation ==
Copy this folder into wp-content/plugins/ and activate it from Plugins. Open Link Scanner in the WordPress admin.

== Usage ==
Choose post types in Settings and start a scan. Review confirmed 404/410 results separately from other HTTP errors. The Smart Fixer offers URL similarity hints requiring human review. Manual repairs modify exact href/src attributes in post content and excerpts and supported exact URL values in post metadata. Relative links and other storage locations are discovery-only. Use History to undo changes when the source has not been edited since. Settings can enable scheduled scans and email notices; these rely on working WP-Cron and WordPress email delivery.

== Limitations ==
Optional frontend crawling has strict page and depth limits, excludes URLs with query strings, and is disabled by default. It uses GET requests that may trigger site actions. Comprehensive storage coverage, automatic repairs and many requested features are not implemented. Some builder metadata can be modified, but cache invalidation and compatibility are not fully tested. JavaScript and authenticated pages are not crawled. Results are snapshots and cannot guarantee complete coverage. The implementation has not undergone an independent security audit or full WordPress integration and scale testing. Repairs bypass post-save hooks and revisions. Do not use in production.
