# Database schema

All tables use the WordPress site prefix and are installed by `dbDelta`.

* `blsf_scans`: scan ID, UTC start/end, status, phase, and a phase-specific cursor (post, comment, term-taxonomy or option ID).
* `blsf_urls`: scan ID, URL and SHA-256 unique key, internal flag, classification, response code, final URL, UTC check time, error and ignore flag. Indexed by scan/status.
* `blsf_occurrences`: scan and URL IDs, source ID (post, comment, term-taxonomy or option), field, metadata ID and count; indexed by source and scan.
* `blsf_crawl`: per-scan frontend page queue with URL hash, crawl depth, status, response code and failure reason; indexed by scan/status. Frontend occurrence source IDs reference this table.
* `blsf_history`: UTC timestamp, post ID, field and source ID (metadata ID for postmeta), original/replacement URLs, full before/after field values, and prepared/applied/failed/undone state.

History backups and scan results are retained on uninstall. This early version provides no data management UI. An administrator must handle deletion manually if desired. Backups can contain sensitive content and inherit the security and retention properties of the WordPress database.
