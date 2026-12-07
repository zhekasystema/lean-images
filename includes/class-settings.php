<?php
defined('ABSPATH') || exit;

/**
 * Настройки плагина (одна опция-массив) и общие пути.
 */
final class Lean_Images_Settings {
	const OPTION = 'lean_images_settings';

	/** Пресеты степени сжатия: качество WebP / AVIF. */
	const PRESETS = [
		'max'      => ['webp' => 90, 'avif' => 72],
		'quality'  => ['webp' => 80, 'avif' => 62],
		'balanced' => ['webp' => 72, 'avif' => 55],
		'small'    => ['webp' => 60, 'avif' => 45],
	];

	private static $cache;

	public static function defaults() {
		return [
			'preset'        => 'quality',
			'webp_quality'  => 80,
			'avif'          => 0,
			'avif_quality'  => 62,
			'widths'        => '400, 800, 1200, 1600',
			'max_width'     => 2000,
			'extra_dirs'    => '',          // папки вне uploads, относительно корня сайта, по одной в строке
			'extra_hosts'   => '',          // другие домены, чьи адреса картинок считать своими
			'exclude'       => '',          // подстроки пути, по одной в строке
			'rewrite'       => 1,           // подменять <img> на <picture> на сайте
			'add_dims'      => 1,           // дописывать width/height, если их нет
			'sizes'         => '',          // sizes для <img> без sizes и width; пусто — по ширине самой картинки
			'on_upload'     => 1,           // обрабатывать новые загрузки сразу
			'background'    => 0,           // дообрабатывать через WP-Cron
			'batch_size'    => 20,
		];
	}

	public static function get($key = null) {
		if (self::$cache === null) {
			$saved = get_option(self::OPTION, []);
			self::$cache = array_merge(self::defaults(), is_array($saved) ? $saved : []);
		}
		return $key === null ? self::$cache : (self::$cache[$key] ?? null);
	}

	public static function flush() {
		self::$cache = null;
	}

	public static function sanitize($in) {
		$d = self::defaults();
		$o = [];
		$o['preset'] = isset($in['preset']) && (isset(self::PRESETS[$in['preset']]) || $in['preset'] === 'custom') ? $in['preset'] : $d['preset'];
		if ($o['preset'] !== 'custom') {
			$o['webp_quality'] = self::PRESETS[$o['preset']]['webp'];
			$o['avif_quality'] = self::PRESETS[$o['preset']]['avif'];
		} else {
			$o['webp_quality'] = self::clamp($in['webp_quality'] ?? $d['webp_quality'], 30, 100);
			$o['avif_quality'] = self::clamp($in['avif_quality'] ?? $d['avif_quality'], 20, 100);
		}
		$o['avif']        = empty($in['avif']) ? 0 : 1;
		$o['widths']      = implode(', ', self::parse_widths($in['widths'] ?? $d['widths']));
		$o['max_width']   = self::clamp($in['max_width'] ?? $d['max_width'], 200, 8000);
		$o['extra_dirs']  = implode("\n", self::lines($in['extra_dirs'] ?? '', true));
		$o['extra_hosts'] = implode("\n", array_map('strtolower', self::lines($in['extra_hosts'] ?? '')));
		$o['exclude']     = implode("\n", self::lines($in['exclude'] ?? ''));
		foreach (['rewrite', 'add_dims', 'on_upload', 'background'] as $k) {
			$o[$k] = empty($in[$k]) ? 0 : 1;
		}
		$o['sizes']      = trim(wp_strip_all_tags($in['sizes'] ?? ''));
		$o['batch_size'] = self::clamp($in['batch_size'] ?? $d['batch_size'], 1, 200);
		self::$cache = null;
		return $o;
	}

	private static function clamp($v, $min, $max) {
		return max($min, min($max, (int) $v));
	}

	public static function parse_widths($s) {
		$w = array_filter(array_map('intval', preg_split('~[\s,;]+~', (string) $s)), function ($x) { return $x >= 100 && $x <= 8000; });
		$w = array_values(array_unique($w));
		sort($w);
		return $w ?: [400, 800, 1200, 1600];
	}

	public static function lines($s, $paths = false) {
		$out = [];
		foreach (preg_split('~\R~', (string) $s) as $l) {
			$l = trim($l);
			if ($paths) $l = trim(str_replace('\\', '/', $l), '/');
			if ($l !== '' && strpos($l, '..') === false) $out[] = $l;
		}
		return array_values(array_unique($out));
	}

	public static function widths() {
		return self::parse_widths(self::get('widths'));
	}

	/** Хэш настроек, влияющих на файлы: при смене — файлы считаются устаревшими. */
	public static function signature() {
		return substr(md5(implode('|', [
			self::get('webp_quality'), self::get('avif') ? self::get('avif_quality') : 0,
			implode(',', self::widths()), self::get('max_width'),
		])), 0, 8);
	}

	/** Папки-источники: uploads + дополнительные. Абсолютные пути без завершающего слэша. */
	public static function source_dirs() {
		$up = wp_get_upload_dir();
		$dirs = [untrailingslashit($up['basedir'])];
		foreach (self::lines(self::get('extra_dirs'), true) as $rel) {
			$abs = ABSPATH . $rel;
			if (is_dir($abs)) $dirs[] = untrailingslashit($abs);
		}
		return array_values(array_unique($dirs));
	}

	/** Куда складываются готовые файлы. */
	public static function out_dir() {
		$up = wp_get_upload_dir();
		return [
			'path' => trailingslashit($up['basedir']) . 'lean-images',
			'url'  => trailingslashit($up['baseurl']) . 'lean-images',
		];
	}

	public static function is_excluded($abs) {
		if (strpos($abs, '/lean-images/') !== false) return true;
		foreach (self::lines(self::get('exclude')) as $needle) {
			if (strpos($abs, $needle) !== false) return true;
		}
		return false;
	}
}
