<?php
defined('ABSPATH') || exit;

/**
 * Кодирование одной картинки: WebP (+AVIF) в нескольких ширинах + манифест.
 * Готовые файлы: uploads/lean-images/<ключ>/<имя>-<расш>-<ширина>.<формат>, манифест — <имя>-<расш>.json.
 * Оригинал не изменяется.
 */
final class Lean_Images_Processor {
	const EXT = ['jpg', 'jpeg', 'png'];

	/** Ключ файла: 'uploads/…' для медиатеки, 'site/…' для прочих папок сайта. null — файл не наш. */
	public static function key($abs) {
		$abs = wp_normalize_path($abs);
		$up  = wp_normalize_path(trailingslashit(wp_get_upload_dir()['basedir']));
		if (strpos($abs, $up) === 0) return 'uploads/' . substr($abs, strlen($up));
		$root = wp_normalize_path(ABSPATH);
		if (strpos($abs, $root) === 0) return 'site/' . substr($abs, strlen($root));
		return null;
	}

	public static function supported($abs) {
		return in_array(strtolower(pathinfo($abs, PATHINFO_EXTENSION)), self::EXT, true);
	}

	/** Пути готовых файлов для исходника. */
	public static function target($abs) {
		$key = self::key($abs);
		if ($key === null) return null;
		$out  = Lean_Images_Settings::out_dir();
		$info = pathinfo($key);
		$stem = ($info['dirname'] === '.' ? '' : $info['dirname'] . '/') . $info['filename'] . '-' . strtolower($info['extension']);
		return [
			'manifest' => $out['path'] . '/' . $stem . '.json',
			'path'     => $out['path'] . '/' . $stem,
			'url'      => $out['url'] . '/' . implode('/', array_map('rawurlencode', explode('/', $stem))),
		];
	}

	/** Манифест, если он соответствует текущему исходнику (размер и время). */
	public static function manifest($abs) {
		$t = self::target($abs);
		if (!$t || !is_file($t['manifest'])) return null;
		$m = json_decode((string) @file_get_contents($t['manifest']), true);
		if (!is_array($m) || ($m['v'] ?? 0) !== 1) return null;
		clearstatcache(true, $abs);
		if (!is_file($abs) || (int) $m['mt'] !== (int) filemtime($abs) || (int) $m['sz'] !== (int) filesize($abs)) return null;
		$m['_t'] = $t;
		return $m;
	}

	/** Нужна ли (пере)обработка. */
	public static function needs($abs) {
		$m = self::manifest($abs);
		return !$m || ($m['sig'] ?? '') !== Lean_Images_Settings::signature();
	}

	public static function encoders() {
		static $e;
		if ($e !== null) return $e;
		$e = ['webp' => null, 'avif' => null];
		if (extension_loaded('imagick') && class_exists('Imagick')) {
			$f = Imagick::queryFormats();
			if (in_array('WEBP', $f, true)) $e['webp'] = 'imagick';
			if (in_array('AVIF', $f, true)) $e['avif'] = 'imagick';
		}
		if (!$e['webp'] && function_exists('imagewebp')) $e['webp'] = 'gd';
		if (!$e['avif'] && function_exists('imageavif') && (gd_info()['AVIF Support'] ?? false)) $e['avif'] = 'gd';
		return $e;
	}

	/**
	 * Обработать файл. $only_own_width — только исходная ширина (для промежуточных размеров WP).
	 * Возвращает манифест или WP_Error.
	 */
	public static function process($abs, $force = false, $only_own_width = false) {
		if (!is_file($abs) || !self::supported($abs) || Lean_Images_Settings::is_excluded($abs)) {
			return new WP_Error('lean_skip', 'не поддерживается или исключён');
		}
		if (!$force && !self::needs($abs)) return self::manifest($abs);
		$t = self::target($abs);
		if (!$t) return new WP_Error('lean_skip', 'файл вне сайта');

		$size = @getimagesize($abs);
		if (!$size || $size[0] < 1) return new WP_Error('lean_bad', 'не читается как картинка');
		[$w, $h] = $size;
		// EXIF-поворот: ширина и высота меняются местами.
		if (function_exists('exif_read_data') && $size[2] === IMAGETYPE_JPEG) {
			$exif = @exif_read_data($abs);
			if (!empty($exif['Orientation']) && in_array((int) $exif['Orientation'], [5, 6, 7, 8], true)) [$w, $h] = [$h, $w];
		}

		$max = (int) Lean_Images_Settings::get('max_width');
		$top = min($w, $max);
		$widths = $only_own_width ? [$top] : array_filter(Lean_Images_Settings::widths(), function ($x) use ($top) { return $x < $top * 0.9; }); // 800 при оригинале 802 не нужен
		$widths[] = $top;
		$widths = array_values(array_unique($widths));
		sort($widths);

		$enc = self::encoders();
		if (!$enc['webp']) return new WP_Error('lean_noenc', 'нет кодировщика WebP (Imagick или GD)');
		$formats = ['webp' => (int) Lean_Images_Settings::get('webp_quality')];
		if (Lean_Images_Settings::get('avif') && $enc['avif']) $formats['avif'] = (int) Lean_Images_Settings::get('avif_quality');

		wp_mkdir_p(dirname($t['path']));
		$png = $size[2] === IMAGETYPE_PNG;
		$done = [];
		foreach ($formats as $fmt => $q) {
			$r = $enc[$fmt] === 'imagick'
				? self::encode_imagick($abs, $t['path'], $widths, $fmt, $q, $png)
				: self::encode_gd($abs, $t['path'], $widths, $fmt, $q, $size[2]);
			if (is_wp_error($r)) {
				if ($fmt === 'webp') return $r;
				continue; // AVIF не обязателен
			}
			$done[$fmt] = $r;
		}

		// Старые ширины от прежних настроек — удалить.
		$old = self::manifest_raw($t['manifest']);
		if ($old) {
			foreach (['webp', 'avif'] as $fmt) {
				foreach (array_diff($old[$fmt] ?? [], $done[$fmt] ?? []) as $ow) @unlink($t['path'] . '-' . $ow . '.' . $fmt);
			}
		}

		$m = [
			'v' => 1, 'w' => $w, 'h' => $h,
			'mt' => filemtime($abs), 'sz' => filesize($abs),
			'sig' => Lean_Images_Settings::signature(),
			'webp' => $done['webp'] ?? [], 'avif' => $done['avif'] ?? [],
			// Вес WebP той же ширины, что оригинал (с чем честно сравнивать), и всех копий вместе.
			'bytes' => (int) @filesize($t['path'] . '-' . max($done['webp']) . '.webp'),
			'bytes_all' => self::bytes($t['path'], $done),
		];
		self::put($t['manifest'], wp_json_encode($m));
		$m['_t'] = $t;
		return $m;
	}

	private static function manifest_raw($file) {
		if (!is_file($file)) return null;
		$m = json_decode((string) @file_get_contents($file), true);
		return is_array($m) ? $m : null;
	}

	private static function bytes($base, $done) {
		$b = 0;
		foreach ($done as $fmt => $ws) foreach ($ws as $x) $b += (int) @filesize("$base-$x.$fmt");
		return $b;
	}

	private static function put($file, $data) {
		$tmp = $file . '.' . getmypid() . '.tmp';
		if (@file_put_contents($tmp, $data) === false) return false;
		return @rename($tmp, $file);
	}

	private static function encode_imagick($src, $base, $widths, $fmt, $q, $png) {
		try {
			$im = new Imagick();
			$im->readImage($src . '[0]');
			if (method_exists($im, 'autoOrient')) {
				$im->autoOrient();
			} else {
				self::orient_imagick($im);
			}
			if ($im->getImageColorspace() === Imagick::COLORSPACE_CMYK) $im->transformImageColorspace(Imagick::COLORSPACE_SRGB);
			$out = [];
			foreach ($widths as $w) {
				$c = clone $im;
				if ($c->getImageWidth() > $w) $c->resizeImage($w, 0, Imagick::FILTER_LANCZOS, 1);
				$c->stripImage();
				$c->setImageFormat($fmt);
				$c->setImageCompressionQuality($q);
				if ($fmt === 'webp') {
					// 4 — вдвое быстрее 6 при файле больше на ~3 %.
					$c->setOption('webp:method', (string) (int) apply_filters('lean_images_webp_method', 4));
					if ($png) $c->setOption('webp:alpha-quality', '100');
				}
				$file = "$base-$w.$fmt";
				$tmp  = $file . '.' . getmypid() . '.tmp';
				$c->writeImage($fmt . ':' . $tmp);
				$c->clear();
				if (!@filesize($tmp) || !@rename($tmp, $file)) {
					@unlink($tmp);
					return new WP_Error('lean_write', "не записан $file");
				}
				$out[] = $w;
			}
			$im->clear();
			return $out;
		} catch (Throwable $e) {
			return new WP_Error('lean_imagick', $e->getMessage());
		}
	}

	private static function orient_imagick($im) {
		switch ($im->getImageOrientation()) {
			case Imagick::ORIENTATION_BOTTOMRIGHT: $im->rotateImage('#000', 180); break;
			case Imagick::ORIENTATION_RIGHTTOP:    $im->rotateImage('#000', 90); break;
			case Imagick::ORIENTATION_LEFTBOTTOM:  $im->rotateImage('#000', -90); break;
		}
		$im->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
	}

	private static function encode_gd($src, $base, $widths, $fmt, $q, $type) {
		$im = $type === IMAGETYPE_PNG ? @imagecreatefrompng($src) : @imagecreatefromjpeg($src);
		if (!$im) return new WP_Error('lean_gd', 'GD не прочитал файл');
		if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
			$o = (int) (@exif_read_data($src)['Orientation'] ?? 1);
			$rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
			if ($rot) $im = imagerotate($im, $rot, 0);
		}
		if (!imageistruecolor($im)) imagepalettetotruecolor($im);
		$out = [];
		foreach ($widths as $w) {
			$c = imagesx($im) > $w ? imagescale($im, $w, -1, IMG_BICUBIC) : $im;
			imagealphablending($c, false);
			imagesavealpha($c, true);
			$file = "$base-$w.$fmt";
			$tmp  = $file . '.' . getmypid() . '.tmp';
			$ok = $fmt === 'avif' ? imageavif($c, $tmp, $q) : imagewebp($c, $tmp, $q);
			if ($c !== $im) imagedestroy($c);
			if (!$ok || !@filesize($tmp) || !@rename($tmp, $file)) {
				@unlink($tmp);
				imagedestroy($im);
				return new WP_Error('lean_write', "не записан $file");
			}
			$out[] = $w;
		}
		imagedestroy($im);
		return $out;
	}

	/** Удалить готовые файлы исходника. */
	public static function purge($abs) {
		$t = self::target($abs);
		if (!$t) return;
		$name = basename($t['path']);
		foreach (glob($t['path'] . '-*') ?: [] as $f) {
			// Только свои ширины: у «foo-jpg-1.jpg» стем «foo-jpg-1-jpg», его файлы не трогаем.
			if (preg_match('~^' . preg_quote($name, '~') . '-\d+\.(webp|avif)$~', basename($f))) @unlink($f);
		}
		@unlink($t['manifest']);
	}
}
