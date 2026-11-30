# Requirements review

This is an implementation inventory, not a certification. WordPress integration and scale tests are still required.

| Requirement | Current state |
| --- | --- |
| Dashboard, scanning controls and basic progress | Implemented in the admin; replacement totals count applied locations, not all individual links. |
| Database discovery | Partial: selected post types/content/excerpts/metadata, approved comments, taxonomy descriptions, selected widget/theme options. Relative HTML links in posts are resolved. Many database stores and dynamically generated links are not covered. |
| Public frontend crawl | Opt-in, same-origin and site-path only. Page/depth, 1 MB and 2,000-link limits apply; query strings, administrative/common transactional paths, authentication and JavaScript are excluded. Inaccessible/partial pages are reported. |
| HTTP verification | Sequential HEAD, fallback GET, redirects, public-IP checks and pinned cURL requests. 404/410 distinguished from other errors. Error details and granular classifications are incomplete; concurrency/rate settings are not implemented. |
| Broken/working links | Grouping, occurrence counts, search, basic sorting, filters, pagination, recheck and latest-scan CSV exist. Suggestions filters, all source pagination and full link-type taxonomy are missing. |
| Manual repair/undo | Complete href/src attributes in post content/excerpts and supported exact values in scalar, JSON and serialized-array post metadata can be changed. Other storage, relative links and rendered frontend links are discovery-only. Before/after backups and conflict-aware undo are stored. Post-save hooks and revisions are bypassed. |
| Matching and automatic fixing | URL path/slug and candidate post title/content keyword suggestions; no semantic or taxonomy matching and no automatic fixes. Suggestions must be reviewed by an administrator. |
| History | Basic scan totals/duration and replacement history/undo exist. Full reports, replacement method/occurrence metrics and retention/clear controls are missing. |
| Settings and notifications | Post types, internal/external, timeout, retries, crawl limits, frequency and completion email exist. URL/domain patterns, concurrency, smart-fixer thresholds, retention and other requested settings are missing. |
| Activation/deactivation/uninstall | Schema creation/upgrade and cron scheduling exist; deactivation and uninstall clear scheduled events but intentionally retain all data and backups. Multisite lifecycle handling is not implemented. |
| Security and compatibility | Capability/nonce checks, bounded crawler, validated/pinned destinations and conditional undo exist. A security audit, full MySQL/WordPress integration tests, and Elementor/Gutenberg/WooCommerce/ACF and large-site validation have not been completed. A limited WordPress Playground/SQLite probe has been run. |

Because the matching and repair requirements are not complete and the implementation has not been integration-tested, this plugin remains a staging prototype, not a production-ready deliverable.
