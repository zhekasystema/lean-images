<?php
defined('ABSPATH') || exit;

/**
 * Вывод: <img src="x.jpg"> → <picture><source type="image/webp" srcset="… 400w, … 800w" sizes="…"><img …></picture>.
 * Работает на всём HTML страницы (буфер), поэтому подхватывает картинки темы, текста, виджетов.
 * Только для картинок, у которых уже есть готовые файлы; остальные ставятся в очередь и выводятся как есть.
 */
final class Lean_Images_Rewriter {
	private static $missing = [];
	private static $memo = [];

	public static function init() {
		add_action('template_redirect', [__CLASS__, 'start'], 1);
		add_action('shutdown', [__CLASS__, 'shutdown_flush'], 20); // для filter_html() вне буфера (REST и т. п.)
	}

	public static function start() {
		if (!Lean_Images_Settings::get('rewrite')) return;
		if (is_admin() || is_feed() || is_embed() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) return;
		if (isset($_GET['lean']) && $_GET['lean'] === 'off') return; // сравнение «до/после»
		if (!apply_filters('lean_images_rewrite_enabled', true)) return;
		ob_start([__CLASS__, 'buffer']);
		add_action('wp_head', [__CLASS__, 'gallery_css'], 99);
	}

	/**
	 * <picture> внутри галереи WordPress с обрезкой (.is-cropped) не растягивается на клетку:
	 * горизонтальные фото висят с пустотой. Возвращаем растяжку. Отключить: фильтр lean_images_gallery_css → false.
	 */
	public static function gallery_css() {
		if (!apply_filters('lean_images_gallery_css', true)) return;
		echo '<style id="lean-images-gallery">.wp-block-gallery.is-cropped .wp-block-image picture{flex:1 0 0%;display:flex;width:100%;min-height:0}'
			. '.wp-block-gallery.is-cropped .wp-block-image picture img{width:100%;height:100%;object-fit:cover}</style>' . "\n";
	}

	public static function buffer($html) {
		if (!is_string($html) || $html === '' || stripos($html, '<html') === false) return $html;
		$out = self::filter_html($html);
		self::flush_queue();
		return $out;
	}

	public static function filter_html($html) {
		if (!is_string($html) || stripos($html, '<img') === false) return $html;
		try {
			$masks = [];
			$masked = preg_replace_callback('~<(script|style|textarea|picture|svg|template)\b.*?</\1\s*>|<!--.*?-->~is', function ($m) use (&$masks) {
				$masks[] = $m[0];
				return "\x01LEAN" . (count($masks) - 1) . "\x01";
			}, $html);
			if ($masked === null) return $html;
			$res = preg_replace_callback('~<img\b[^>]*>~i', [__CLASS__, 'img'], $masked);
			if ($res === null) return $html;
			if ($masks) {
				$res = preg_replace_callback("~\x01LEAN(\d+)\x01~", function ($m) use ($masks) { return $masks[(int) $m[1]]; }, $res);
			}
			return $res === null || $res === '' ? $html : $res;
		} catch (Throwable $e) {
			return $html; // страница важнее картинок
		}
	}

	private static function attr($tag, $name) {
		if (preg_match('~\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $tag, $m)) {
			return html_entity_decode($m[1] !== '' ? $m[1] : ($m[2] ?? '') . ($m[3] ?? ''), ENT_QUOTES, 'UTF-8');
		}
		return null;
	}

	public static function img($m) {
		$tag = $m[0];
		if (preg_match('~\sdata-lean\s*=\s*["\']?off~i', $tag) || preg_match('~\sclass\s*=\s*["\'][^"\']*\blean-off\b~i', $tag)) return $tag;
		$src = self::attr($tag, 'src');
		if ($src === null || $src === '' || strncmp($src, 'data:', 5) === 0) return $tag;

		$set = ['webp' => [], 'avif' => []];
		$dims = null;
		$srcset = self::attr($tag, 'srcset');
		if ($srcset) {
			// Готовый srcset (медиатека WP): каждому кандидату — его WebP в исходной ширине.
			foreach (explode(',', $srcset) as $cand) {
				$parts = preg_split('~\s+~', trim($cand));
				if (empty($parts[0])) continue;
				$man = self::lookup($parts[0]);
				if (!$man) continue;
				$desc = $parts[1] ?? '';
				foreach (['webp', 'avif'] as $fmt) {
					if (!$man[$fmt]) continue;
					$w = max($man[$fmt]);
					$set[$fmt][] = $man['_t']['url'] . "-$w.$fmt" . ($desc !== '' ? " $desc" : " {$w}w");
				}
			}
			$dims = self::lookup($src);
		} else {
			$man = self::lookup($src);
			if (!$man) return $tag;
			$dims = $man;
			foreach (['webp', 'avif'] as $fmt) {
				foreach ($man[$fmt] as $w) $set[$fmt][] = $man['_t']['url'] . "-$w.$fmt {$w}w";
			}
		}
		if (!$set['webp'] && !$set['avif']) return $tag;

		$sizes = self::attr($tag, 'sizes');
		if (!$sizes) {
			$wa = self::attr($tag, 'width');
			$def = trim((string) Lean_Images_Settings::get('sizes'));
			if ($wa !== null && ctype_digit($wa)) {
				$sizes = "(max-width: {$wa}px) 100vw, {$wa}px";
			} elseif ($def === '' && $dims && !empty($dims['w'])) {
				// По умолчанию — собственная ширина картинки: шире неё на странице картинка обычно не бывает.
				$iw = min((int) $dims['w'], (int) Lean_Images_Settings::get('max_width'));
				$sizes = "(max-width: {$iw}px) 100vw, {$iw}px";
			} else {
				$sizes = $def !== '' ? $def : '100vw';
			}
		}
		$sizes = apply_filters('lean_images_sizes', $sizes, $tag);

		if ($dims && Lean_Images_Settings::get('add_dims')) $tag = self::dims($tag, $dims);

		$sources = '';
		foreach (['avif', 'webp'] as $fmt) {
			if ($set[$fmt]) {
				$sources .= '<source type="image/' . $fmt . '" srcset="' . esc_attr(implode(', ', $set[$fmt])) . '" sizes="' . esc_attr($sizes) . '">';
			}
		}
		return '<picture>' . $sources . $tag . '</picture>';
	}

	/** width/height против прыжков вёрстки — только если их нет; при одной ширине высота считается по пропорции. */
	private static function dims($tag, $man) {
		if (empty($man['w']) || empty($man['h'])) return $tag;
		$w = self::attr($tag, 'width');
		$h = self::attr($tag, 'height');
		if ($w !== null && $h !== null) return $tag;
		if ($w === null && $h === null) {
			$add = ' width="' . (int) $man['w'] . '" height="' . (int) $man['h'] . '"';
		} elseif ($w !== null && ctype_digit($w)) {
			$add = ' height="' . (int) round($w * $man['h'] / $man['w']) . '"';
		} elseif ($h !== null && ctype_digit($h)) {
			$add = ' width="' . (int) round($h * $man['w'] / $man['h']) . '"';
		} else {
			return $tag;
		}
		return preg_replace('~\s*/?>$~', $add . '$0', $tag, 1);
	}

	/** Адрес картинки → манифест (с кэшем на запрос). Нет готовых файлов — в очередь. */
	private static function lookup($url) {
		if (array_key_exists($url, self::$memo)) return self::$memo[$url];
		$abs = self::url_to_path($url);
		$man = null;
		if ($abs !== null) {
			$man = Lean_Images_Processor::manifest($abs);
			if (!$man && is_file($abs)) self::$missing[$abs] = 1;
		}
		return self::$memo[$url] = $man;
	}

	/** Свой адрес → абсолютный путь внутри папок-источников, иначе null. */
	public static function url_to_path($url) {
		$url = trim($url);
		if (strncmp($url, '//', 2) === 0) $url = 'https:' . $url;
		$p = wp_parse_url($url);
		if (!$p || empty($p['path'])) return null;
		if (!empty($p['host'])) {
			$host = strtolower($p['host']);
			$own = array_merge([strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)), strtolower((string) wp_parse_url(site_url(), PHP_URL_HOST))],
				Lean_Images_Settings::lines(Lean_Images_Settings::get('extra_hosts')));
			if (!in_array($host, $own, true)) return null;
		}
		$path = rawurldecode($p['path']);
		if (strpos($path, '..') !== false || strpos($path, "\0") !== false) return null;
		if (!Lean_Images_Processor::supported($path)) return null;
		if ($path[0] !== '/') $path = '/' . $path; // относительные адреса (наследие Joomla) — от корня сайта

		$up = wp_get_upload_dir();
		$up_path = (string) wp_parse_url($up['baseurl'], PHP_URL_PATH);
		if ($up_path !== '' && strpos($path, trailingslashit($up_path)) === 0) {
			$abs = $up['basedir'] . substr($path, strlen($up_path));
		} elseif (!empty($host) && !in_array($host, array_slice($own, 0, 2), true) && strpos($path, '/uploads/') === 0) {
			// Зеркало uploads на CDN/S3 из «Своих доменов»: https://cdn.example.com/uploads/ГГГГ/ММ/файл → локальная папка uploads.
			$abs = $up['basedir'] . substr($path, strlen('/uploads'));
		} else {
			$site_path = untrailingslashit((string) wp_parse_url(site_url(), PHP_URL_PATH));
			if ($site_path !== '' && strpos($path, $site_path . '/') === 0) $path = substr($path, strlen($site_path));
			$abs = ABSPATH . ltrim($path, '/');
		}
		$abs = wp_normalize_path($abs);
		foreach (Lean_Images_Settings::source_dirs() as $d) {
			if (strpos($abs, wp_normalize_path($d) . '/') === 0) return Lean_Images_Settings::is_excluded($abs) ? null : $abs;
		}
		return null;
	}

	private static function flush_queue() {
		if (self::$missing) {
			Lean_Images_Batch::enqueue(array_keys(self::$missing));
			self::$missing = [];
		}
	}

	public static function shutdown_flush() {
		self::flush_queue();
	}
}
