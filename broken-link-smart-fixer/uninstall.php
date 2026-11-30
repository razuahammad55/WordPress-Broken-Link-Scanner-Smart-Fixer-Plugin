<?php
if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }
// Keep scans and backups by default to prevent accidental data loss.
wp_clear_scheduled_hook('blsf_tick');
wp_clear_scheduled_hook('blsf_scheduled_scan');
