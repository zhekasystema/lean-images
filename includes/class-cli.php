<?php
defined('ABSPATH') || exit;

/**
 * Lean Images: пакетная обработка картинок.
 */
class Lean_Images_CLI {
	/**
	 * Обработать картинки (очередь, затем папки по курсору). Повторный запуск продолжает с места остановки.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Сколько файлов обработать (0 — до конца прохода).
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--sleep=<ms>]
	 * : Пауза между файлами, мс (бережём общий хостинг).
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--force]
	 * : Пересоздать и уже готовые файлы.
	 *
	 * [--verbose]
	 * : Печатать каждый файл.
	 *
	 * ## EXAMPLES
	 *
	 *     wp lean-images run --limit=500 --sleep=100
	 *     nohup wp lean-images run --sleep=50 > lean.log 2>&1 &
	 */
	public function run($args, $assoc) {
		if (function_exists('proc_nice')) @proc_nice(10);
		$limit   = (int) ($assoc['limit'] ?? 0);
		$sleep   = (int) ($assoc['sleep'] ?? 0);
		$force   = !empty($assoc['force']);
		$verbose = !empty($assoc['verbose']);
		$t0 = microtime(true);
		$tot = ['done' => 0, 'errors' => 0, 'skipped' => 0, 'src' => 0, 'out' => 0];
		$log = function ($abs, $r) use ($verbose, &$tot, $t0) {
			if (is_wp_error($r)) {
				if ($r->get_error_code() !== 'lean_skip') WP_CLI::warning(Lean_Images_Processor::key($abs) . ': ' . $r->get_error_message());
				return;
			}
			if ($verbose) {
				WP_CLI::log(sprintf('%s  %d → %d КБ  [%s]', Lean_Images_Processor::key($abs), $r['sz'] >> 10, ($r['bytes'] ?? 0) >> 10, implode(',', $r['webp'])));
			}
		};
		do {
			$step = $limit ? min(200, $limit - $tot['done'] - $tot['errors']) : 200;
			if ($step <= 0) break;
			$st = Lean_Images_Batch::run($step, 0, $sleep, $log, $force);
			if (!empty($st['locked'])) WP_CLI::error('Уже идёт другая обработка (lock). Дождитесь её окончания.');
			foreach ($tot as $k => $v) $tot[$k] += $st[$k];
			WP_CLI::log(sprintf('[%s] готово %d, ошибок %d, %s → %s (%.0f%%), %.0f с',
				date('H:i:s'), $tot['done'], $tot['errors'], size_format($tot['src']), size_format($tot['out']),
				$tot['src'] ? 100 * $tot['out'] / $tot['src'] : 0, microtime(true) - $t0));
			wp_cache_flush_runtime();
		} while (!$st['finished'] && $st['done'] + $st['errors'] > 0);
		WP_CLI::success($st['finished'] ? 'Проход по папкам завершён.' : 'Остановлено по лимиту; следующий запуск продолжит.');
	}

	/**
	 * Обработать один файл (путь от корня сайта или абсолютный).
	 *
	 * <path>
	 * : Файл.
	 */
	public function file($args) {
		$abs = $args[0][0] === '/' ? $args[0] : ABSPATH . $args[0];
		$r = Lean_Images_Processor::process($abs, true);
		if (is_wp_error($r)) WP_CLI::error($r->get_error_message());
		WP_CLI::success(sprintf('%dx%d, %d → %d КБ, webp [%s] avif [%s] → %s', $r['w'], $r['h'], $r['sz'] >> 10, $r['bytes'] >> 10,
			implode(',', $r['webp']), implode(',', $r['avif']), $r['_t']['url']));
	}

	/**
	 * Состояние: настройки, кодировщики, счётчики.
	 */
	public function status() {
		$s = Lean_Images_Settings::get();
		$e = Lean_Images_Processor::encoders();
		$st = Lean_Images_Batch::stats();
		WP_CLI::log('Кодировщики: webp=' . ($e['webp'] ?: 'нет') . ', avif=' . ($e['avif'] ?: 'нет'));
		WP_CLI::log("Качество: webp {$s['webp_quality']}, avif " . ($s['avif'] ? $s['avif_quality'] : 'выкл') . "; ширины {$s['widths']}; макс. {$s['max_width']}");
		WP_CLI::log('Папки: ' . implode(', ', Lean_Images_Settings::source_dirs()));
		WP_CLI::log('Вывод: ' . Lean_Images_Settings::out_dir()['path']);
		WP_CLI::log(sprintf('Обработано %d (ошибок %d), %s → %s; очередь %d; курсор %s; последний запуск %s; проход завершён %s',
			$st['done'], $st['errors'], size_format($st['src']), size_format($st['out']), $st['queue'], $st['cursor'] ?: '—',
			$st['last_run'] ? date('Y-m-d H:i', $st['last_run']) : '—', $st['pass_finished'] ? date('Y-m-d H:i', $st['pass_finished']) : '—'));
	}

	/**
	 * Сбросить курсор и счётчики (готовые файлы остаются; уже обработанные будут пропущены).
	 */
	public function reset() {
		Lean_Images_Batch::reset_stats();
		WP_CLI::success('Курсор и счётчики сброшены.');
	}
}
