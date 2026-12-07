<?php
defined('ABSPATH') || exit;

/**
 * Медиатека: новые загрузки обрабатываются сразу, при удалении вложения удаляются и его файлы.
 */
final class Lean_Images_Media {
	public static function init() {
		add_filter('wp_generate_attachment_metadata', [__CLASS__, 'on_generate'], 20, 2);
		add_action('delete_attachment', [__CLASS__, 'on_delete']);
	}

	/** Файлы вложения: оригинал (полный набор ширин) и промежуточные размеры WP (только своя ширина). */
	private static function files($id, $meta = null) {
		$file = get_attached_file($id);
		if (!$file) return [];
		$meta = is_array($meta) ? $meta : wp_get_attachment_metadata($id);
		$dir = trailingslashit(dirname($file));
		$out = [$file => false];
		if (!empty($meta['original_image'])) $out[$dir . $meta['original_image']] = false;
		foreach ((array) ($meta['sizes'] ?? []) as $s) {
			if (!empty($s['file'])) $out[$dir . $s['file']] = true;
		}
		return $out;
	}

	public static function on_generate($meta, $id) {
		if (!Lean_Images_Settings::get('on_upload') || !wp_attachment_is_image($id)) return $meta;
		foreach (self::files($id, $meta) as $f => $own) {
			if (Lean_Images_Processor::supported($f)) Lean_Images_Processor::process($f, true, $own);
		}
		return $meta;
	}

	public static function on_delete($id) {
		foreach (array_keys(self::files($id)) as $f) Lean_Images_Processor::purge($f);
	}
}
