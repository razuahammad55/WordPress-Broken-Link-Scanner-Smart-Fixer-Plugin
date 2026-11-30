# Testing report

## Executed

* PHP files were linted with `@php-wasm/cli`; JavaScript was checked with `node --check`.
* `tests/unit.php` ran against the WordPress 6.8.3 HTML processor in PHP WebAssembly. Tests cover IP filtering, unsafe URL rejection, status classification, HTML and metadata repairs, escaped JSON and serialized arrays, refusal of unsafe objects/references, URL-prefix and JSON-key preservation, conservative suggestion scoring, frontend scope and extraction limits.
* `tests/wordpress-integration.php` ran in WordPress 6.8.3 using WordPress Playground and its SQLite adapter. It activated the plugin; checked schema creation and a simulated upgrade preserving a history record; created a post and metadata; ran discovery batches; checked duplicate/source counts; exercised metadata transformations and SQL compare-and-swap conflict/undo; and rendered six admin pages. All assertions passed.
* SQLite does **not** support the MySQL advisory-lock worker in this setup. The integration probe detected this and invoked the discovery batch directly, so it does not establish that background workers, cron, or concurrency work on MySQL.

## Reproducing the WordPress probe

Use an isolated **disposable** copy of WordPress 6.8.3: the test creates posts and **drops/recreates the plugin's history table**. Never point it at a live or valuable site. Install `@wp-playground/cli` with npm, then run with the WordPress checkout, plugin directory and `tests` mounted, and a writable output directory mounted as `/results`:

```sh
wp-playground-cli run-blueprint \
  --wordpress-install-mode install-from-existing-files \
  --mount-before-install "$WP_CORE:/wordpress" \
  --mount "$PWD/broken-link-smart-fixer:/wordpress/wp-content/plugins/broken-link-smart-fixer" \
  --mount "$PWD/tests:/tests" --mount "$RESULT_DIR:/results" \
  --blueprint "$PWD/tests/wordpress-playground-blueprint.json"
cat "$RESULT_DIR/blsf-integration.json"
```

Focused tests can also be run with `BLSF_WP_CORE=/path/to/wordpress php tests/unit.php`.

## Not executed

No live MySQL/MariaDB WordPress integration, end-to-end admin/AJAX, full replacement/undo workflow, scheduler, mail, network cURL/redirect and frontend crawling, DNS rebinding, concurrency, activation/upgrade on MySQL, large-site, Elementor, WooCommerce, ACF, or browser tests have been run. No independent security audit has been performed. The implemented features are not yet sufficient to claim production readiness.
