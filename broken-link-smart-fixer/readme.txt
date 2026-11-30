=== Broken Link Scanner & Smart Fixer ===
Requires at least: 6.2
Requires PHP: 8.0
Stable tag: 0.4.0
License: GPLv2 or later

Scan WordPress content for links, review their HTTP status and repair eligible links with backups and undo. Requires PHP cURL and MySQL/MariaDB advisory-lock support.

== Installation ==
Copy this folder into wp-content/plugins/ and activate it from Plugins. Open Link Scanner in the WordPress admin.

== Usage ==
Choose post types in Settings and start a scan. After the scan completes, open Smart Fixer and select Find & Automatically Fix High-Confidence Matches. Confirm the operation and keep the page open while it runs; an interrupted job can be resumed. Results are grouped into replaced, review and still broken. Review the History screen to undo changes and run a new scan to refresh results.

Automatic changes require a verified, high-confidence, same-origin old/legacy suffix match and one supported editable source. Ambiguous, external, unsupported or multi-source links are left for review. Replacement destinations are checked before and after modification. The administrator may configure the confidence threshold or disable automatic fixing.

Manual repairs support exact href/src attributes in post content and excerpts and supported exact URL values in post metadata. Relative links and other storage locations are discovery-only. Scheduled scans and email notices depend on working WP-Cron and WordPress email delivery.

== Coverage and limitations ==
Frontend crawling is optional and excludes JavaScript, authenticated pages, query URLs and administrative or common transactional paths. GET requests may trigger actions in site code. Scans are snapshots and cannot guarantee complete coverage. Builder cache invalidation and comprehensive storage compatibility are not implemented. Repairs bypass post-save hooks and revisions. Full MySQL integration, scale, and independent security testing have not been completed; test on staging with a current backup before deployment.
