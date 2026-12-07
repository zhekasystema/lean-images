<?php
defined('ABSPATH') || exit;

/**
 * Страница «Настройки → Картинки».
 */
final class Lean_Images_Admin {
	const PAGE = 'lean-images';

	public static function init() {
		add_action('admin_menu', function () {
			add_options_page('Lean Images', 'Картинки', 'manage_options', self::PAGE, [__CLASS__, 'render']);
		});
		add_action('admin_init', function () {
			register_setting(self::PAGE, Lean_Images_Settings::OPTION, ['sanitize_callback' => ['Lean_Images_Settings', 'sanitize']]);
		});
		add_action('update_option_' . Lean_Images_Settings::OPTION, function () {
			Lean_Images_Settings::flush();
			Lean_Images_Batch::schedule();
		});
		add_action('admin_post_lean_images_batch', [__CLASS__, 'action_batch']);
		add_action('admin_post_lean_images_reset', [__CLASS__, 'action_reset']);
		add_filter('plugin_action_links_' . plugin_basename(LEAN_IMAGES_FILE), function ($l) {
			array_unshift($l, '<a href="' . esc_url(admin_url('options-general.php?page=' . self::PAGE)) . '">Настройки</a>');
			return $l;
		});
	}

	public static function action_batch() {
		if (!current_user_can('manage_options')) wp_die('Недостаточно прав');
		check_admin_referer('lean_images_batch');
		$st = Lean_Images_Batch::run((int) Lean_Images_Settings::get('batch_size'), 20);
		$msg = !empty($st['locked']) ? 'locked' : sprintf('%d|%d|%d|%d', $st['done'], $st['errors'], $st['src'], $st['out']);
		wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'lean_msg' => rawurlencode($msg)], admin_url('options-general.php')));
		exit;
	}

	public static function action_reset() {
		if (!current_user_can('manage_options')) wp_die('Недостаточно прав');
		check_admin_referer('lean_images_reset');
		Lean_Images_Batch::reset_stats();
		wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'lean_msg' => 'reset'], admin_url('options-general.php')));
		exit;
	}

	private static function field($type, $key, $s, $extra = '') {
		$name = Lean_Images_Settings::OPTION . '[' . $key . ']';
		if ($type === 'checkbox') {
			return '<input type="hidden" name="' . esc_attr($name) . '" value="0"><input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked($s[$key], 1, false) . $extra . '>';
		}
		if ($type === 'textarea') {
			return '<textarea name="' . esc_attr($name) . '" rows="3" class="large-text code"' . $extra . '>' . esc_textarea($s[$key]) . '</textarea>';
		}
		return '<input type="' . $type . '" name="' . esc_attr($name) . '" value="' . esc_attr($s[$key]) . '"' . $extra . '>';
	}

	public static function render() {
		if (!current_user_can('manage_options')) return;
		$s  = Lean_Images_Settings::get();
		$e  = Lean_Images_Processor::encoders();
		$st = Lean_Images_Batch::stats();
		$labels = [
			'max'      => 'Максимальное качество (WebP 90)',
			'quality'  => 'Качественно (WebP 80) — рекомендуется',
			'balanced' => 'Сбалансировано (WebP 72)',
			'small'    => 'Максимальное сжатие (WebP 60)',
			'custom'   => 'Своё значение',
		];
		echo '<div class="wrap"><h1>Lean Images — лёгкие картинки</h1>';

		if (isset($_GET['lean_msg'])) {
			$m = sanitize_text_field(wp_unslash($_GET['lean_msg']));
			if ($m === 'locked') {
				echo '<div class="notice notice-warning"><p>Сейчас идёт другая обработка — попробуйте позже.</p></div>';
			} elseif ($m === 'reset') {
				echo '<div class="notice notice-success"><p>Курсор и счётчики сброшены.</p></div>';
			} else {
				[$d, $er, $src, $out] = array_map('intval', explode('|', $m) + [0, 0, 0, 0]);
				printf('<div class="notice notice-success"><p>Обработано %d, ошибок %d: %s → %s.</p></div>', $d, $er, esc_html(size_format($src)), esc_html(size_format($out)));
			}
		}

		if (!$e['webp']) {
			echo '<div class="notice notice-error"><p>На сервере нет кодировщика WebP (Imagick или GD с WebP). Плагин ничего не сделает.</p></div>';
		}

		echo '<form method="post" action="options.php">';
		settings_fields(self::PAGE);
		echo '<table class="form-table" role="presentation">';

		echo '<tr><th scope="row">Степень сжатия</th><td><select name="' . esc_attr(Lean_Images_Settings::OPTION) . '[preset]" id="lean-preset">';
		foreach ($labels as $k => $l) echo '<option value="' . esc_attr($k) . '"' . selected($s['preset'], $k, false) . '>' . esc_html($l) . '</option>';
		echo '</select><p class="description">Чем меньше число — тем легче файл и заметнее потери. 80 на глаз не отличить от оригинала, файл в 2–4 раза легче.</p>';
		echo '<p id="lean-custom">WebP: ' . self::field('number', 'webp_quality', $s, ' min="30" max="100" class="small-text"')
			. ' &nbsp; AVIF: ' . self::field('number', 'avif_quality', $s, ' min="20" max="100" class="small-text"') . '</p></td></tr>';

		echo '<tr><th scope="row">AVIF</th><td><label>' . self::field('checkbox', 'avif', $s, $e['avif'] ? '' : ' disabled') . ' Делать ещё и AVIF</label>'
			. '<p class="description">' . ($e['avif'] ? 'Поддерживается (' . esc_html($e['avif']) . '). ' : 'Сервер не умеет AVIF. ')
			. 'Чуть легче WebP, но кодируется в десятки раз дольше — на слабом хостинге не включать.</p></td></tr>';

		echo '<tr><th scope="row">Ширины, px</th><td>' . self::field('text', 'widths', $s, ' class="regular-text"')
			. '<p class="description">Уменьшенные копии для srcset; браузер сам берёт подходящую. Больше оригинала не делаются.</p></td></tr>';
		echo '<tr><th scope="row">Максимальная ширина, px</th><td>' . self::field('number', 'max_width', $s, ' min="200" max="8000" class="small-text"') . '</td></tr>';
		echo '<tr><th scope="row">Атрибут sizes по умолчанию</th><td>' . self::field('text', 'sizes', $s, ' class="regular-text code"')
			. '<p class="description">Для &lt;img&gt; без sizes и width. Пусто (рекомендуется) — по ширине самой картинки. Своё значение, например: <code>(max-width: 860px) 100vw, 860px</code>.</p></td></tr>';

		echo '<tr><th scope="row">Дополнительные папки</th><td>' . self::field('textarea', 'extra_dirs', $s)
			. '<p class="description">Медиатека (uploads) обрабатывается всегда. Здесь — другие папки с картинками, от корня сайта, по одной в строке (например <code>images</code>).</p></td></tr>';
		echo '<tr><th scope="row">Свои домены</th><td>' . self::field('textarea', 'extra_hosts', $s)
			. '<p class="description">Адреса картинок с этих доменов тоже считать своими (старый домен, www). По одному в строке.</p></td></tr>';
		echo '<tr><th scope="row">Исключить</th><td>' . self::field('textarea', 'exclude', $s)
			. '<p class="description">Пропускать файлы, в пути которых есть эта подстрока. По одной в строке. Отдельную картинку — атрибутом <code>data-lean="off"</code>.</p></td></tr>';

		echo '<tr><th scope="row">Вывод на сайте</th><td>'
			. '<label>' . self::field('checkbox', 'rewrite', $s) . ' Подменять &lt;img&gt; на &lt;picture&gt; с WebP</label><br>'
			. '<label>' . self::field('checkbox', 'add_dims', $s) . ' Дописывать width/height, если их нет (меньше «прыжков» вёрстки)</label>'
			. '<p class="description">Проверить разницу: добавьте к адресу страницы <code>?lean=off</code>.</p></td></tr>';
		echo '<tr><th scope="row">Обработка</th><td>'
			. '<label>' . self::field('checkbox', 'on_upload', $s) . ' Сразу при загрузке в медиатеку</label><br>'
			. '<label>' . self::field('checkbox', 'background', $s) . ' В фоне через WP-Cron, по </label>'
			. self::field('number', 'batch_size', $s, ' min="1" max="200" class="small-text"') . ' шт. каждые 5 минут'
			. '<p class="description">Для большой библиотеки быстрее WP-CLI: <code>wp lean-images run --sleep=50</code> (продолжает с места остановки).</p></td></tr>';

		echo '</table>';
		submit_button();
		echo '</form>';

		echo '<h2>Состояние</h2><table class="widefat striped" style="max-width:760px"><tbody>';
		$rows = [
			'Кодировщики'        => 'WebP: ' . ($e['webp'] ?: 'нет') . ', AVIF: ' . ($e['avif'] ?: 'нет'),
			'Обработано файлов'  => number_format_i18n($st['done']) . ($st['errors'] ? ' (ошибок ' . number_format_i18n($st['errors']) . ')' : ''),
			'Вес'                => size_format($st['src']) . ' → ' . size_format($st['out']) . ($st['src'] ? ' (' . round(100 * $st['out'] / $st['src']) . '%)' : ''),
			'Очередь'            => number_format_i18n($st['queue']),
			'Проход по папкам'   => $st['cursor'] ? 'идёт, дошли до ' . esc_html(Lean_Images_Processor::key($st['cursor'])) : ($st['pass_finished'] ? 'завершён ' . date_i18n('j M Y H:i', $st['pass_finished']) : 'не начат'),
			'Последний запуск'   => $st['last_run'] ? date_i18n('j M Y H:i', $st['last_run']) : '—',
			'Папки'              => esc_html(implode(', ', array_map(function ($d) { return Lean_Images_Processor::key($d . '/x') ? dirname(Lean_Images_Processor::key($d . '/x')) : $d; }, Lean_Images_Settings::source_dirs()))),
		];
		foreach ($rows as $k => $v) echo '<tr><th style="width:200px">' . esc_html($k) . '</th><td>' . $v . '</td></tr>';
		echo '</tbody></table><p>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
		wp_nonce_field('lean_images_batch');
		echo '<input type="hidden" name="action" value="lean_images_batch">';
		submit_button('Обработать пачку сейчас', 'secondary', 'submit', false);
		echo '</form> ';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
		wp_nonce_field('lean_images_reset');
		echo '<input type="hidden" name="action" value="lean_images_reset">';
		submit_button('Сбросить счётчики', 'link', 'submit', false);
		echo '</form></p>';
		echo '<script>(function(){var s=document.getElementById("lean-preset"),c=document.getElementById("lean-custom");function u(){c.style.display=s.value==="custom"?"":"none";}s.addEventListener("change",u);u();})();</script>';
		echo '</div>';
	}
}
