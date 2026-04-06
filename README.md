# 📷 Photo Sorter

A web-based tool for sorting photos and videos by date into `YYYY/YYYY.MM.DD` folder structures, with duplicate detection, rename conflict handling, and optional folder label support via the EXIF `Artist` field.

Built with Symfony and run via PHP's built-in web server.

---

## Requirements

- PHP 8.1+
- Composer ([getcomposer.org](https://getcomposer.org))
- Node.js + npm
- PHP extensions: `exif`, `gd`, `json`, `mbstring`, `tokenizer`, `xml`, `ctype`

Verify your extensions:

```bash
php -m | grep -E "exif|gd|json|mbstring|tokenizer|xml|ctype"
```

On Ubuntu/Debian, install any missing ones:

```bash
sudo apt install php-gd php-exif php-mbstring php-xml
```

---

## Installation

### 1. Install PHP dependencies

```bash
composer install --no-dev --optimize-autoloader
```

### 2. Install JS dependencies and build assets

```bash
npm install
npm run dev
```

### 3. Clear the cache

```bash
php bin/console cache:clear
```

---

## Usage

```bash
# Point at a directory containing photos/videos
php bin/console app:serve /path/to/your/photos

# With a custom output root
php bin/console app:serve /path/to/your/photos --output /path/to/output
php bin/console app:serve /path/to/your/photos -o /path/to/output
```

Your browser will open automatically at `http://127.0.0.1:8765`.
Press `Ctrl+C` in the terminal to stop the server.

The console will print three paths when starting:

```
Source directory : /path/to/your/photos      ← where it reads from
Output root      : /path/to/output           ← where sorted folders are created
Web UI           : http://127.0.0.1:8765
```

### Output folder location

Sorted files are written to the output root in a `YYYY/YYYY.MM.DD [label]` structure:

```
output/
├── 2024/
│   ├── 2024.11.05 Sinterklaas/
│   └── 2024.12.25/
└── 2025/
    └── 2025.03.14 Birthday/
```

> ⚠️ Nothing is moved or deleted until you select folders and click **Process Selected** in the web UI and confirm the prompt.

---

## Configuration

Create a `.env.local` file in the project root to override defaults:

```bash
# Port the built-in web server listens on
SERVER_PORT=8765

# Number of thumbnails shown per folder before "show more"
THUMBS_INITIAL=10

# Number of additional thumbnails loaded per "show more" click
THUMBS_LOAD_MORE=20

# Thumbnail size in pixels (square, used for GD fallback)
THUMB_SIZE=120
```

---

## How It Works

1. **Scan** — The app collects all supported files in the source directory (recursively) and reads their dates.
2. **Date resolution** — For images: EXIF `DateTimeOriginal`. For videos and other files: date extracted from the filename (e.g. `20260307_163554.mp4`). Files with no determinable date are skipped and left untouched.
3. **Group** — Files are grouped by date into target folders named `YYYY.MM.DD`.
4. **Label** — If a file has a meaningful EXIF `Artist` field set, the folder is labelled `YYYY.MM.DD [Artist]` instead.
5. **Preview** — The web UI shows files grouped by target folder, newest first. Duplicates and rename conflicts are highlighted with icons.
6. **Select** — Check the folders you want to process. You can rename any folder before processing.
7. **Process** — Clicking **Process Selected** moves files to their target folders and deletes any duplicates. Unselected folders are left untouched.

### Supported file types

| Type | Thumbnail | Date source |
|---|---|---|
| `.jpg`, `.jpeg` | ✅ EXIF embedded or GD | EXIF or filename |
| `.png`, `.webp` | ✅ GD | EXIF or filename |
| `.mp4`, `.mov`, `.avi`, `.mkv`, `.3gp`, `.wmv`, `.m4v`, `.mts`, `.m2ts` | ❌ icon (clickable video player) | Filename |
| `.heic`, `.heif`, `.raw`, `.dng`, `.cr2`, `.nef` | ❌ icon | Filename |
| `.gif`, `.bmp`, `.tiff`, `.tif` | ❌ icon | Filename |

### Duplicate handling

- If a file with the same name **and identical content** (MD5) already exists in the target, the source file is **deleted**.
- If a file with the same name but **different content** exists, the incoming file is **renamed** with a unique suffix (e.g. `photo-a3f2c1b0.jpg`).

---

## Setting a Folder Label from Your Phone

The recommended workflow uses **[Open Camera](https://opencamera.org.uk/)** by Mark Harman (free, open source, no ads — available on [Google Play](https://play.google.com/store/apps/details?id=net.sourceforge.opencamera) and [F-Droid](https://f-droid.org/en/packages/net.sourceforge.opencamera/)).

Before a shoot, set the **Artist** field in Open Camera:

> Settings → Photo settings → Artist → `Sinterklaas 2024`

All photos taken in that session will carry the label in their EXIF data. Change it before the next session. The sorter will automatically use it as the folder name suffix.

The `Artist` EXIF field is the only supported label source. Camera-generated content in other EXIF fields is ignored.

---

## Troubleshooting

| Problem | Fix |
|---|---|
| Blank page in browser | Run `php bin/console cache:clear` |
| Thumbnails not showing | Check GD is enabled: `php -m \| grep gd` |
| Port already in use | Set `SERVER_PORT` in `.env.local` |
| Browser doesn't open automatically | Visit the URL printed in the console manually |
| Permission error on `var/` | Run `mkdir -p var/cache var/log var/thumbs && chmod -R 777 var` |
| "No supported images found" | Delete `var/sort_state.json` and `var/sort_pending.json` and retry |

---

## License

MIT
