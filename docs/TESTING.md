# Testing report

## Executed

* Linted the PHP files with PHP compiled to WebAssembly (`@php-wasm/cli`) and checked JavaScript with `node --check`.
* Ran `tests/unit.php` using PHP WebAssembly and WordPress 6.8.3's actual HTML tag processor. The tests cover public/private IP checks, unsafe URL rejection, HTML-attribute replacement, HTML entity escaping, URL-prefix preservation, data attributes, plain text, JavaScript text, relative URL discovery, crawl-scope restrictions, rendered HTML extraction and limits, and HTTP status classification.

To rerun the focused tests with a native PHP CLI and a WordPress 6.8.3 checkout: `BLSF_WP_CORE=/path/to/wordpress php tests/unit.php`. The tests use small stubs for a few WordPress functions; they are not full integration tests.

## Not executed

No live WordPress database/site, end-to-end admin, network cURL/redirect and frontend crawling, DNS rebinding, concurrent worker, activation, upgrade, scale, Elementor, WooCommerce, replacement/undo, browser, scheduler, mail, or new source-phase tests were run. The requested small/large-site and end-to-end test matrix remains outstanding. The focused tests do not establish production correctness or security. This remains a prototype and must not be considered production-ready.
