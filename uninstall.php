<?php
// Удаление плагина: только настройки и счётчики. Готовые файлы (uploads/lean-images) остаются — их можно удалить вручную.
defined('WP_UNINSTALL_PLUGIN') || exit;
foreach (['lean_images_settings', 'lean_images_cursor', 'lean_images_queue', 'lean_images_stats'] as $o) delete_option($o);
wp_clear_scheduled_hook('lean_images_cron');
