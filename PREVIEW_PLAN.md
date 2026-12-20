# Admin File Preview Plan

Status: all iterations implemented (native media, text, ZIP index + entry previews, DDS->PNG, MUX->OGG + audio tags).

Goal: let the admin reviewer preview uploaded files from the admin review page on iPhone. Preview opens in the same tab from a `Preview` column placed second-to-last, immediately before `Download`; review radio/checkbox state is saved to `sessionStorage` before navigating and restored on return.

## Confirmed decisions

- Preview navigation is same-tab, not a new tab. `templates/admin/review/index.html.twig` saves `block[...]`/`delete[...]` state to `sessionStorage` on Preview click and restores it when `/admin/review` reloads.
- No persistent cache for converted artifacts. Convert in memory per request; only use system temp streams if a library requires a seekable resource.
- `ext-zip` is installed locally and on the host; use `ZipArchive` for ZIP previews. Declare it in `composer.json`.
- Use `askuri/muxconvert` for MUX -> OGG and `james-heinrich/getid3` for audio tags/tech info.
- Use `ext-imagick` for DDS -> PNG. Declare it in `composer.json`.
- iPhone uses newest iOS, so Ogg Vorbis and WebM playback are acceptable.
- Unsupported types get no Preview button.
- Keep it simple: escaped text viewer only for text-like files; no Markdown rendering, no font specimens, no PSD/TGA conversion for now.

## Format matrix

| Preview type | Extensions | Implementation |
|---|---|---|
| Native image | `jpg jpeg png gif webp svg ico` | `<img>` via preview asset endpoint |
| Native video | `mp4 webm` | `<video controls playsinline preload="metadata">` |
| Native audio + tags | `mp3 wav ogg` | `<audio controls>` + getID3 tags |
| Converted audio + tags | `mux` | MuxConvert -> OGG string; getID3 via `php://temp` |
| Converted image | `dds` | Imagick `readImageBlob()` -> PNG blob |
| ZIP index | `zip` | `ZipArchive` directory listing |
| Simple text | `js json less txt html css xml csv md xmp map loc` and similar | escaped `<pre>` viewer, truncated |
| No preview | `gbx bik pdn psd tga rar` and font extensions `eot ttf woff woff2 otf` | no button |

Notes:
- `mp3`/`mp4` are included because browsers play them natively; `mp3` also gets tags because the audio service already exists.
- `rar` gets no preview.
- ZIP listing should be directory-oriented with `zip_path` navigation; no per-directory file limit. Supported files inside the archive can be previewed individually via `?entry=` (same preview types as regular uploads), except nested `.zip` entries which are not previewable to avoid recursion.

## Proposed architecture

- Routes:
  - `GET /admin/review/preview?file=...` -> HTML preview page.
  - `GET /admin/review/preview/asset?file=...` -> inline binary/text asset for `<img>`, `<audio>`, `<video>`, converted output, or text.
- Controller: `App\Controller\Admin\PreviewController` with `show()` and `asset()`.
- Always validate with `App\Entity\Path` (`Path::fromString()`, `is_file()`, etc.); do not concatenate paths manually.
- Access control: existing `^/admin` `ROLE_ADMIN` rule applies.
- Asset responses: `Content-Disposition: inline`, correct MIME type, `X-Content-Type-Options: nosniff`, private/no-store caching.
- Keep converted output out of `public/uploads`; if any temp file is needed, use PHP temp streams (`php://temp`) rather than project cache.

Likely service split:

- `PreviewTypeResolver` — extension -> preview type.
- `PreviewController` — thin controller, delegates to services.
- `ImagePreviewService` / asset handling for native + converted images.
- `AudioPreviewService` — getID3 tag normalization; MUX conversion via MuxConvert.
- `ZipPreviewService` — `ZipArchive` listing/tree building.
- `TextPreviewService` — escaped/truncated text output.

## Iterations

1. Framework + free previews: **implemented** (`AdminPreviewTest`: 13 tests passing; full suite 35 tests passing; phpstan shows only pre-existing findings).
   - Routes, controller, resolver, preview template, review-table `Preview` column.
   - Native images, native video (`mp4/webm`), native audio playback (`mp3/wav/ogg`), simple escaped text viewer.
2. ZIP index + entry previews: **implemented** (`AdminZipPreviewTest`).
   - `ZipPreviewService` (`ZipArchive` RDONLY) returns a per-request directory listing; `PreviewController::show()` renders it for `TYPE_ZIP`. Immediate subdirectories first, then files, natural case-insensitive sort; no file limit.
   - `?zip_path=` navigation with normalization (backslashes, duplicate slashes) and rejection of absolute paths / `..` segments; implicit and explicit directory entries supported; corrupt archives yield a 404.
   - Supported files inside the archive link to `?entry=<path>` and render the same preview types as regular uploads (image/video/audio/text); `?entry=` is normalized like `zip_path`, directories and unsupported types 404, and text entries are read capped at 256 KiB.
   - `preview/asset?entry=` streams entry bytes via `ZipArchive::getStream()` without loading the whole entry into memory; the entry is spooled to a temp file (auto-deleted after send) because `StreamedResponse` cannot be asserted under `KernelBrowser`, and Content-Type is sniffed via `finfo` like regular assets.
   - Limitation: `.zip` entries inside an archive are never previewable (no nested-archive recursion); they render as plain text in the listing.
3. DDS -> PNG: **implemented** (`AdminConvertedImagePreviewTest`).
   - `dds` resolves to `TYPE_IMAGE`; `ImagePreviewConverter` (Imagick `readImage()` -> PNG blob, in memory) converts on asset request for both standalone files and ZIP entries.
   - `ext-imagick` declared in `composer.json`; corrupt DDS yields a 404 on the asset endpoint.
4. MUX -> OGG + audio tags: **implemented** (`AdminAudioPreviewTest`).
   - `mux` resolves to `TYPE_AUDIO`; `AudioPreviewService` converts via `askuri/muxconvert` (`MuxConvert::mux2ogg()`) and extracts normalized tags/tech info via `james-heinrich/getid3` for `mux/ogg/wav/mp3`.
   - `getID3::analyze()` accepts a stream resource but needs an explicit filesize argument for streams; converted MUX is analyzed through `php://temp`.
   - Works for ZIP entries too: entry streams are copied to `php://temp` for analysis, and `mux` entries are converted on the asset endpoint like standalone files.

## Key existing files

- Review UI/controller: `src/Controller/Admin/ReviewController.php`, `templates/admin/review/index.html.twig`
- Path validation: `src/Entity/Path.php`
- Routes: `config/routes.yaml`
- Composer requirements: `composer.json`
- Test base/helpers: `tests/Integration/IntegrationTestCase.php`, `tests/Support/ZipReader.php` (test-only), `AGENTS.md`
- Existing ZIP write usage: `src/Controller/BrowseController.php` (`maennchen/zipstream-php`, output only)

## Test/verification commands

- `vendor/bin/phpunit`
- `vendor/bin/phpunit --filter TestName`
- `vendor/bin/phpstan analyse`
- `bin/console cache:clear`

## Inventory context

From the locator analysis (~17k `.loc` files): native images ~9k, archives ~2.8k, video ~1.36k, audio ~740, text/code ~900, convertible images ~1.07k, unsupported ~1.3k. DDS is the main converted image type in current use.
