# 📷 Photo Sorter

A web-based tool for sorting photos by EXIF date into `YYYY/YYYY.MM.DD` folder structures, with duplicate detection, rename conflict handling, and optional folder label support via the EXIF `Artist` or `UserComment` field.

Built with Symfony and distributed as a single `sort.phar` file.

---

## Requirements

- PHP 8.1+
- Composer ([getcomposer.org](https://getcomposer.org))
- PHP extensions: `exif`, `gd`, `json`, `mbstring`, `tokenizer`, `xml`, `ctype`, `phar`

Verify your extensions:
```bash
php -m | grep -E "exif|gd|json|mbstring|tokenizer|xml|ctype|phar"
```

On Ubuntu/Debian, install any missing ones:
```bash
sudo apt install php-gd php-exif php-mbstring php-xml
```

---

## Installation & First Run

### 1. Install dependencies
```bash
cd photo-sorter
composer install --no-dev --optimize-autoloader
```

### 2. Test without the phar first
```bash
php bin/console cache:clear
php bin/console app:serve /path/to/your/photos
```

If your browser opens and shows the UI, everything is working.

### 3. Build the phar
```bash
php -d phar.readonly=0 build/build.php
```

Output:
```
Added files...
Built sort.phar with XXXX files.
Run with: php sort.phar [/path/to/photos]
```

---

## Usage

```bash
# Basic — source directory as argument
php sort.phar /path/to/your/photos

# With a custom output root
php sort.phar /path/to/your/photos --output /path/to/output
php sort.phar /path/to/your/photos -o /path/to/output

# Or run from inside the photo directory
cd /path/to/your/photos
php /wherever/sort.phar
```

Your browser will open automatically at `http://127.0.0.1:8765`.  
Press `Ctrl+C` in the terminal to stop the server.

The console will print three paths when starting:

```
Source directory : /path/to/your/photos      ← where it reads from
Output root      : /path/to/sort.phar/dir    ← where sorted folders are created
Web UI           : http://127.0.0.1:8765
```

### Output folder location

Sorted photos are written to the **same directory as `sort.phar`**, in a `YYYY/YYYY.MM.DD [label]` structure:

```
/where/sort.phar/lives/
├── sort.phar
├── 2024/
│   ├── 2024.11.05 Sinterklaas/
│   └── 2024.12.25/
└── 2025/
    └── 2025.03.14 Birthday/
```

When running from source (without a phar), output goes to the project root instead.

> ⚠️ Nothing is moved or deleted until you click **Process All** in the web UI and confirm the prompt.

---

## Making it Globally Callable

**Linux / macOS:**
```bash
cp sort.phar /usr/local/bin/sort-photos
chmod +x /usr/local/bin/sort-photos

# Then from anywhere:
sort-photos /path/to/photos
```

**Windows** — create a `sort-photos.bat` file somewhere on your PATH:
```bat
@echo off
php C:\path\to\sort.phar %*
```

---

## Configuration

Create a `.env.local` file next to `sort.phar` (or in the project root) to override defaults:

```bash
# Port the built-in web server listens on
SERVER_PORT=8765

# Number of thumbnails shown per folder before "show more"
THUMBS_INITIAL=10

# Number of additional thumbnails loaded per "show more" click
THUMBS_LOAD_MORE=20

# Thumbnail size in pixels (square)
THUMB_SIZE=120
```

---

## How It Works

1. **Scan** — The app reads EXIF data from all `.jpg`/`.jpeg` files in the source directory (recursively).
2. **Group** — Files are grouped by their `DateTimeOriginal` (or `FileDateTime` as fallback) into target folders named `YYYY.MM.DD`.
3. **Label** — If a file has a meaningful `Artist` or `UserComment` EXIF field set, the folder is labelled `YYYY.MM.DD [label]` instead.
4. **Preview** — The web UI shows thumbnails grouped by target folder. Duplicates and rename conflicts are highlighted.
5. **Rename** — You can rename any target folder via the UI before processing (changes are saved instantly via AJAX).
6. **Process** — Clicking **Process All** moves files to their target folders (under the same directory as `sort.phar`) and deletes any duplicates.

### Target folder structure
```
/where/sort.phar/lives/
├── sort.phar
├── 2024/
│   ├── 2024.11.05 Sinterklaas/   ← labelled via EXIF Artist field
│   └── 2024.12.25/
└── 2025/
    └── 2025.03.14 Birthday/
```

### Duplicate handling
- If a file with the same name **and identical content** (MD5) already exists in the target, the source file is **deleted**.
- If a file with the same name but **different content** exists, the incoming file is **renamed** with a unique suffix (e.g. `photo-a3f2c1b0.jpg`).

---

## Setting a Folder Label from Your Phone

The recommended workflow uses **[Open Camera](https://opencamera.org.uk/)** by Mark Harman (free, open source, no ads — available on [Google Play](https://play.google.com/store/apps/details?id=net.sourceforge.opencamera) and [F-Droid](https://f-droid.org/en/packages/net.sourceforge.opencamera/)).

Before a shoot, set the **Artist** field in Open Camera:

> Settings → Photo settings → Artist → `Sinterklaas 2024`

All photos taken in that session will carry the label in their EXIF data. Change it before the next session. The sorter will automatically use it as the folder name suffix.

The `UserComment` EXIF field is also supported as a fallback (e.g. if set via **Photo EXIF Editor** by Banana Studio). Camera-generated binary garbage in `UserComment` (common on Samsung devices) is automatically discarded.

---

## Troubleshooting

| Problem | Fix |
|---|---|
| `phar.readonly` error when building | Run `php -d phar.readonly=0 build/build.php` |
| Blank page in browser | Run `php bin/console cache:clear` before building |
| Thumbnails not showing | Check GD is enabled: `php -m \| grep gd` |
| Port already in use | Set `SERVER_PORT` in `.env.local` |
| Browser doesn't open automatically | Visit the URL printed in the console manually |
| Permission error on `var/` | Run `mkdir -p var/cache var/log var/thumbs && chmod -R 777 var` |

---

## License

MIT
