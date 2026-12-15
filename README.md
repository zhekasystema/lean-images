<div align="center">

# Lean Images

**Лёгкие картинки без заметной потери качества: WebP и AVIF в нескольких ширинах, вывод через `<picture>` и `srcset`. Оригиналы не меняются.**<br>
**Lighter images with no visible quality loss: WebP and AVIF in several widths, served via `<picture>` and `srcset`. Originals stay untouched.**

![WordPress 6.0+](https://img.shields.io/badge/WordPress-6.0%2B-21759b?logo=wordpress)
![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php)
![WebP + AVIF](https://img.shields.io/badge/WebP%20%2B%20AVIF-yes-blue)
![WP-CLI](https://img.shields.io/badge/WP--CLI-supported-green)
![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-lightgrey)

[Русский](#русский) · [English](#english)

</div>

---

## Русский

### Что умеет

- Рядом с оригиналом создаёт WebP (по желанию ещё AVIF) в нескольких ширинах: `uploads/lean-images/…`. **Оригиналы не меняются**, отключение плагина возвращает всё как было.
- На сайте `<img>` заменяется на `<picture>` с `srcset`: браузер берёт нужный формат и ширину. Превью на 200 px получает файл на 400 px, а не оригинал на 1200.
- Подменяются только картинки, для которых файлы уже готовы. Остальные выводятся как есть и встают в очередь.
- Степень сжатия: пресеты 90, 80, 72, 60 или своё значение («Настройки → Картинки»).
- Обрабатывает медиатеку и дополнительные папки, например `images/` после переноса сайта с другой CMS.
- Понимает картинки с CDN или S3-зеркала: добавьте домен в «Свои домены», и адреса вида `https://cdn.example.com/uploads/…` будут сопоставлены с локальной папкой uploads.
- Галереи WordPress с обрезкой (`.is-cropped`) остаются ровными: плагин добавляет пару CSS-правил для `<picture>` (отключить — фильтр `lean_images_gallery_css`).

### Требования

PHP 7.4+, WordPress 6.0+, Imagick или GD с поддержкой WebP. Для AVIF нужен Imagick с AVIF или GD с AVIF (PHP 8.1+).

### Установка

1. Скачайте zip из [Releases](https://github.com/zhekasystema/wp-lean-images/releases) и установите через «Плагины → Добавить новый → Загрузить», или скопируйте папку `lean-images` в `wp-content/plugins/`.
2. Активируйте и выберите степень сжатия в «Настройки → Картинки».
3. Обработайте существующие картинки: WP-CLI, кнопка «Обработать пачку» или фоновая обработка через WP-Cron.

### Обработка существующих картинок (WP-CLI)

```bash
wp lean-images status
wp lean-images run --limit=100 --verbose        # проба
nohup wp lean-images run --sleep=50 > lean.log 2>&1 &   # всё, пауза 50 мс между файлами
wp lean-images file wp-content/uploads/2026/10/foto.jpg
```

Повторный запуск продолжает с места остановки. При смене качества или ширин файлы пересоздаются.

### Для разработчиков темы

- `sizes` у `<img>` сохраняется. Если его нет, он строится из `width`, иначе берётся из настроек. Укажите `sizes` у карточек, чтобы превью брали маленькую ширину.
- `data-lean="off"` или класс `lean-off` — не трогать картинку.
- HTML вне страницы (REST, AJAX): `$html = apply_filters('lean_images_html', $html);`.
- Фильтры: `lean_images_rewrite_enabled`, `lean_images_sizes`.
- Сравнить «до/после»: добавьте `?lean=off` к адресу страницы.

### Удаление

Удаляются настройки, очередь и счётчики. Готовые файлы в `uploads/lean-images` остаются, их можно удалить вручную.

### История версий

- **1.1.0** — картинки с CDN/S3-зеркала uploads; исправлена обрезка галерей WordPress с `<picture>`.
- **1.0.0** — первая версия.

### Лицензия

[GPL-2.0-or-later](LICENSE) © 2026 Евгений Федь

---

## English

### Features

- Generates WebP (and optionally AVIF) copies in several widths next to the original, under `uploads/lean-images/…`. **Originals are never modified**; deactivating the plugin restores the previous output.
- Rewrites `<img>` into `<picture>` with `srcset`, so browsers pick the right format and width.
- Only images whose files are ready are rewritten; the rest are queued.
- Quality presets 90 / 80 / 72 / 60 or a custom value (Settings → Картинки).
- Processes the media library and extra folders (e.g. `images/` after migrating from another CMS).
- Works with a CDN/S3 mirror of uploads: add its host to the extra hosts setting and `https://cdn.example.com/uploads/…` maps to local files.
- Keeps cropped WordPress galleries (`.is-cropped`) tidy with a tiny CSS fix for `<picture>` (filter `lean_images_gallery_css`).
- WP-CLI: `wp lean-images status | run | file`, resumable; or batch button / WP-Cron in the admin.
- Theme hooks: `lean_images_html`, `lean_images_rewrite_enabled`, `lean_images_sizes`; opt out with `data-lean="off"` or class `lean-off`; compare with `?lean=off`.

Requires PHP 7.4+, WordPress 6.0+, Imagick or GD with WebP (AVIF needs Imagick with AVIF or GD with AVIF on PHP 8.1+). The admin interface is in Russian.

### Installation

Download the zip from [Releases](https://github.com/zhekasystema/wp-lean-images/releases) and upload it in Plugins → Add New, or copy the `lean-images` folder to `wp-content/plugins/`, then activate.

### License

[GPL-2.0-or-later](LICENSE) © 2026 Евгений Федь
