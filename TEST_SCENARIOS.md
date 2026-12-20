# Test Scenarios Overview

## ✅ COMPLETED

### 1. File Browsing Tests (`FileBrowsingTest.php`)
- User can view their own files
- User cannot see other users' files
- Subfolder navigation
- File listing functionality

### 2. File Upload Workflow Tests (`FileUploadTest.php`)
- ✅ Basic file upload scenario covered
- ✅ `oneup/uploader-bundle` integration tested
- ✅ `blocked_files` file creation verified
- ✅ vfsStream filesystem isolation working

### 3. Admin Review Workflow Tests (`AdminReviewTest.php`, `MailerTest.php`)
- Email notifications when files are approved (`symfony/swiftmailer-bundle`)
- File unblocking (approve) functionality
- File rejection (stays blocked)
- File deletion from filesystem and blocked list
- Admin review interface (only blocked files listed)
- Admin-only file download via `/admin/review/download`
- CSRF protection on review form
- Access restriction for non-admin users
- Admin file preview (iteration 1): `Preview` column before `Download`, preview page for image/video/audio/text, inline asset endpoint with nosniff/no-store headers, unsupported types get no button (`AdminPreviewTest.php`)
- Admin file preview (iteration 4): audio tags/tech info via getID3 for `mp3/wav/ogg/mux`, MUX -> OGG conversion via `askuri/muxconvert` for playback, tag table on the preview page, ZIP audio entries supported (`AdminAudioPreviewTest.php`; real temp dir + fixtures in `tests/Resources/audio/`)
- Admin file preview (iteration 3): DDS -> PNG conversion via Imagick (`ImagePreviewConverter`) for standalone files and ZIP entries; converted asset served as `image/png`, corrupt DDS 404s (`AdminConvertedImagePreviewTest.php`; real temp dir required for Imagick/ZipArchive)
- Admin file preview (iteration 2): ZIP index preview via `ZipArchive` — root/subdirectory listing, implicit + explicit directory entries, `zip_path` navigation, traversal/absolute-path rejection, corrupt archive 404, non-admin forbidden; supported entries previewable via `?entry=` (image/video/audio/text, streamed asset endpoint, 256 KiB text cap), nested `.zip` entries excluded (`AdminZipPreviewTest.php`; uses a real temp dir because `ZipArchive` does not support `vfs://`)

### 4. LOC File Download Tests (`LocDownloadTest.php`)
- ZIP file creation for .loc files (`maennchen/zipstream-php` via `BrowseController::downloadLocsAction`)
- .loc entry names and contents (public URLs) for root and subdirectories
- Authentication required (`/browse` access control)
- `tests/Support/ZipReader.php`: minimal zip parser (no ext-zip dependency, uses `gzinflate`)

## ⏳ PENDING (Next Steps)

### 5. Homepage Markdown Content Tests - `michelf/php-markdown` + database
- Markdown rendering on homepage
- Admin settings for homepage content
- Database storage/retrieval of settings

### 6. OAuth2 Login Flow Tests - `knpuniversity/oauth2-client-bundle`
- Complete authentication workflow
- User creation/updates from Maniaplanet API
- Session management

### 7. CLI Command Tests - `symfony/console`
- `BlockedFilesReminderCommand` functionality
- Email sending for admin notifications
- Console application testing

## Current Status Summary

**Progress**: 4/7 scenarios completed ✅
**Next Action**: Start Homepage Markdown Content Tests (`michelf/php-markdown` + `Setting` entity)
**Foundation**: Solid testing infrastructure established with vfsStream, database patterns, and file upload validation

## Dependencies Covered

| Scenario | Library/Component | Purpose |
|-----------|------------------|----------|
| File Upload | `oneup/uploader-bundle` | File handling and validation |
| Admin Review | `symfony/swiftmailer-bundle` | Email notifications |
| LOC Download | `maennchen/zipstream-php` | ZIP file creation |
| Homepage | `michelf/php-markdown` | Markdown rendering |
| OAuth2 | `knpuniversity/oauth2-client-bundle` | Authentication |
| CLI | `symfony/console` | Command execution |
