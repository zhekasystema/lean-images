<?php
defined('ABSPATH') || exit;

/**
 * Пакетная обработка: очередь (картинки, замеченные на страницах) + проход по папкам с курсором.
 * Используется WP-CLI, кнопкой в админке и (если включено) WP-Cron. Одновременно — только один процесс.
 */
final class Lean_Images_Batch {
	const CURSOR = 'lean_images_cursor';
	const QUEUE  = 'lean_images_queue';
	const STATS  = 'lean_images_stats';
	const HOOK   = 'lean_images_cron';
	const QUEUE_MAX = 1000;

	private static $lock;

	public static function init() {
		add_filter('cron_schedules', function ($s) {
			$s['lean_images_5min'] = ['interval' => 300, 'display' => 'Lean Images: каждые 5 минут'];
			return $s;
		});
		add_action(self::HOOK, function () {
			if (Lean_Images_Settings::get('background')) {
				self::run((int) Lean_Images_Settings::get('batch_size'), 20);
			}
		});
		add_action('init', [__CLASS__, 'schedule']);
	}

	public static function schedule() {
		$on = (bool) Lean_Images_Settings::get('background');
		$next = wp_next_scheduled(self::HOOK);
		if ($on && !$next) wp_schedule_event(time() + 60, 'lean_images_5min', self::HOOK);
		if (!$on && $next) self::unschedule();
	}

	public static function unschedule() {
		wp_clear_scheduled_hook(self::HOOK);
	}

	public static function lock() {
		$out = Lean_Images_Settings::out_dir()['path'];
		wp_mkdir_p($out);
		self::$lock = @fopen($out . '/.lock', 'c');
		if (!self::$lock || !flock(self::$lock, LOCK_EX | LOCK_NB)) {
			self::$lock = null;
			return false;
		}
		return true;
	}

	public static function unlock() {
		if (self::$lock) {
			flock(self::$lock, LOCK_UN);
			fclose(self::$lock);
			self::$lock = null;
		}
	}

	/** Добавить в очередь (вызывается с фронта для ещё не обработанных картинок). */
	public static function enqueue(array $paths) {
		if (!$paths) return;
		$q = get_option(self::QUEUE, []);
		if (!is_array($q)) $q = [];
		if (count($q) >= self::QUEUE_MAX) return;
		$n = count($q);
		foreach ($paths as $p) $q[$p] = 1;
		if (count($q) === $n) return;
		update_option(self::QUEUE, array_slice($q, 0, self::QUEUE_MAX, true), false);
	}

	/**
	 * Обработать до $limit картинок за $budget секунд. $sleep_ms — пауза между файлами (бережём общий хостинг).
	 * $log — callable(string $abs, array|WP_Error $res) для CLI.
	 */
	public static function run($limit, $budget = 0, $sleep_ms = 0, $log = null, $force = false) {
		if (!self::lock()) return ['locked' => true];
		$t0 = microtime(true);
		$st = ['done' => 0, 'errors' => 0, 'skipped' => 0, 'src' => 0, 'out' => 0, 'finished' => false, 'locked' => false];
		$over = function () use (&$st, $limit, $budget, $t0) {
			return $st['done'] + $st['errors'] >= $limit || ($budget && microtime(true) - $t0 > $budget);
		};
		$one = function ($abs) use (&$st, $log, $sleep_ms, $force) {
			$r = Lean_Images_Processor::process($abs, $force);
			if (is_wp_error($r)) {
				$r->get_error_code() === 'lean_skip' ? $st['skipped']++ : $st['errors']++;
			} else {
				$st['done']++;
				$st['src'] += (int) $r['sz'];
				$st['out'] += (int) ($r['bytes'] ?? 0);
			}
			if ($log) call_user_func($log, $abs, $r);
			if ($sleep_ms) usleep($sleep_ms * 1000);
		};

		// 1. Очередь.
		$q = get_option(self::QUEUE, []);
		if (is_array($q) && $q) {
			foreach (array_keys($q) as $abs) {
				if ($over()) break;
				unset($q[$abs]);
				if (is_file($abs) && ($force || Lean_Images_Processor::needs($abs))) $one($abs);
			}
			update_option(self::QUEUE, $q, false);
		}

		// 2. Проход по папкам.
		if (!$over()) {
			$cursor = (string) get_option(self::CURSOR, '');
			$last = $cursor;
			$exhausted = true;
			foreach (self::walk(Lean_Images_Settings::source_dirs(), $cursor) as $abs) {
				if ($over()) { $exhausted = false; break; }
				$last = $abs;
				if ($force || Lean_Images_Processor::needs($abs)) $one($abs);
			}
			if ($exhausted) {
				$st['finished'] = true;
				update_option(self::CURSOR, '', false);
			} else {
				update_option(self::CURSOR, $last, false);
			}
		}

		$all = get_option(self::STATS, []);
		if (!is_array($all)) $all = [];
		foreach (['done', 'errors', 'src', 'out'] as $k) $all[$k] = (int) ($all[$k] ?? 0) + $st[$k];
		$all['last_run'] = time();
		if ($st['finished']) $all['pass_finished'] = time();
		update_option(self::STATS, $all, false);

		self::unlock();
		return $st;
	}

	/**
	 * Файлы в стабильном порядке (сортировка по компонентам пути), начиная после $after.
	 * Поддеревья целиком до курсора пропускаются, не читаясь.
	 */
	public static function walk(array $dirs, $after = '') {
		$dirs = array_map('wp_normalize_path', $dirs);
		usort($dirs, function ($a, $b) { return self::cmp(explode('/', $a), explode('/', $b), false); });
		$out = wp_normalize_path(Lean_Images_Settings::out_dir()['path']);
		$after_parts = $after === '' ? [] : explode('/', wp_normalize_path($after));
		$seen = [];
		foreach ($dirs as $d) {
			$d = wp_normalize_path($d);
			yield from self::walk_dir($d, $after_parts, $out, $seen);
		}
	}

	private static function walk_dir($dir, $after, $out, &$seen) {
		if ($dir === $out) return;
		$real = realpath($dir);
		if ($real === false || isset($seen[$real])) return; // папка внутри другой источника или петля симлинков
		$seen[$real] = 1;
		$cmp = self::cmp(explode('/', $dir), $after, true);
		if ($cmp < 0) return; // всё поддерево раньше курсора
		$items = @scandir($dir, SCANDIR_SORT_NONE);
		if (!$items) return;
		sort($items, SORT_STRING); // тот же порядок, что в cmp() (strcmp), независимо от локали
		foreach ($items as $name) {
			if ($name === '.' || $name === '..' || $name[0] === '.') continue;
			$p = $dir . '/' . $name;
			if (is_dir($p)) {
				yield from self::walk_dir($p, $after, $out, $seen);
			} elseif (Lean_Images_Processor::supported($p) && self::cmp(explode('/', $p), $after, false) > 0 && !Lean_Images_Settings::is_excluded($p)) {
				yield $p;
			}
		}
	}

	/**
	 * Сравнение путей по компонентам (как идёт обход). Для папки: 1 — папка-предок курсора или после него.
	 */
	private static function cmp(array $a, array $b, $is_dir) {
		if (!$b) return 1;
		$n = min(count($a), count($b));
		for ($i = 0; $i < $n; $i++) {
			$c = strcmp($a[$i], $b[$i]);
			if ($c !== 0) return $c < 0 ? -1 : 1;
		}
		if ($is_dir) return 1;          // папка — префикс курсора (или совпадает)
		return count($a) > count($b) ? 1 : -1; // файл совпал с курсором — уже обработан
	}

	public static function stats() {
		$s = get_option(self::STATS, []);
		$q = get_option(self::QUEUE, []);
		return [
			'done' => (int) ($s['done'] ?? 0), 'errors' => (int) ($s['errors'] ?? 0),
			'src' => (int) ($s['src'] ?? 0), 'out' => (int) ($s['out'] ?? 0),
			'last_run' => (int) ($s['last_run'] ?? 0), 'pass_finished' => (int) ($s['pass_finished'] ?? 0),
			'queue' => is_array($q) ? count($q) : 0, 'cursor' => (string) get_option(self::CURSOR, ''),
		];
	}

	public static function reset_stats() {
		delete_option(self::STATS);
		delete_option(self::CURSOR);
	}
}
