<?php
/**
 * Plugin Name: Broken Link Scanner & Smart Fixer
 * Description: Scan post content and metadata for links and safely review repairs.
 * Version: 0.4.0
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * License: GPL-2.0-or-later
 * Text Domain: broken-link-smart-fixer
 */
if (!defined('ABSPATH')) { exit; }
define('BLSF_FILE', __FILE__);
define('BLSF_VERSION', '0.4.0');
require_once __DIR__ . '/includes/class-blsf-http.php';
require_once __DIR__ . '/includes/class-blsf-repair.php';
require_once __DIR__ . '/includes/class-blsf-discovery.php';
require_once __DIR__ . '/includes/class-blsf-matcher.php';
require_once __DIR__ . '/includes/class-blsf.php';
register_activation_hook(__FILE__, array('BLSF', 'activate'));
register_deactivation_hook(__FILE__, array('BLSF', 'deactivate'));
BLSF::init();
