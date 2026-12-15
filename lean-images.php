<?php
/**
 * Plugin Name: Lean Images
 * Description: Лёгкие картинки без потери вида: WebP (и при желании AVIF) в нескольких ширинах рядом с оригиналом, вывод через &lt;picture&gt; + srcset. Оригиналы не трогаются. Степень сжатия настраивается.
 * Version: 1.1.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Евгений Федь
 * Author URI: https://github.com/zhekasystema
 * Plugin URI: https://github.com/zhekasystema/wp-lean-images
 * License: GPL-2.0-or-later
 * Text Domain: lean-images
 * Update URI: false
 */
defined('ABSPATH') || exit;

define('LEAN_IMAGES_VERSION', '1.1.0');
define('LEAN_IMAGES_FILE', __FILE__);
define('LEAN_IMAGES_DIR', __DIR__);

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-processor.php';
require_once __DIR__ . '/includes/class-batch.php';
require_once __DIR__ . '/includes/class-rewriter.php';
require_once __DIR__ . '/includes/class-media.php';

Lean_Images_Rewriter::init();
Lean_Images_Media::init();
Lean_Images_Batch::init();

if (is_admin()) {
	require_once __DIR__ . '/includes/class-admin.php';
	Lean_Images_Admin::init();
}

if (defined('WP_CLI') && WP_CLI) {
	require_once __DIR__ . '/includes/class-cli.php';
	WP_CLI::add_command('lean-images', 'Lean_Images_CLI');
}

register_deactivation_hook(__FILE__, ['Lean_Images_Batch', 'unschedule']);

/**
 * Обработать произвольный HTML (для ответов REST/AJAX, которые не проходят через буфер страницы).
 * Пример: $html = apply_filters('lean_images_html', $html);
 */
add_filter('lean_images_html', ['Lean_Images_Rewriter', 'filter_html']);
