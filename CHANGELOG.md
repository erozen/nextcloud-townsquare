# Changelog

## 1.0.0
- **Phone photos.** Uploads up to 50 MB (was 10 MB). HEIC and AVIF photos are converted to JPEG on the server, every photo is turned upright, scaled to at most 2560 pixels and compressed, so the stored picture is small. The photo and the size it is stored at are separate things now: the limit applies to what is sent.
- **Short videos**, up to 30 seconds (admin setting). Converted to MP4 (H.264/AAC) on the server, with a poster picture, rotation applied and metadata removed. Plays in the feed with the browser's own controls and seeks without downloading everything.
- **Animated GIFs** (and animated WebP and PNG) are kept animated, including in the feed. They were already preserved; now there is a frame and size budget and they are never flattened into a still.
- **Photos and videos in comments**, the same as in posts. They are removed with the comment, the post or the account (comments previously had no files to remove).
- **Clearer "not attached" message.** A file that cannot be attached is named in a warning that stays on screen and says that it has not been attached and will not be included if you post now. A post or comment the server refuses now says it was not sent and keeps your text and attachments.
- **Links** are found by Town Square itself: a full stop, comma or closing bracket after an address is no longer part of the link, `www.` addresses work, only http and https are ever linked, and links open in a new tab.
- The admin page shows whether this server can convert HEIC and process video, and the PHP upload limits that apply.
- Database: media get their own columns (`occ upgrade` adds them). The API field `images` is now `media` (`images[]` is still accepted when uploading, and `/api/images/{id}` still works).
- Tests: media checks in the API test, a rewritten browser test, and unit tests for link detection.
- Fixed: the ImageMagick command-line route for HEIC was never detected.

## 0.3.1
- The browser tab and "Add to Home Screen" now show Town Square's icon. Nextcloud's own icons were being used instead. Icon addresses carry the app version, so an upgrade is not hidden by a cached copy.

## 0.3.0
- Dashboard widget: the newest posts from people you follow, with new ones marked.
- Fixed the Comment button in the feed doing nothing; it now opens the post with the comment box focused.
- Image picker: accepts photos that phones label with no type or "image/jpg", keeps the chosen file valid, falls back to a filename chip if a preview can't be drawn, and shows refusals (including HEIC) as a message that stays on screen.
- Fixed a link nested inside a link in the post header.
- New icon: a city hall in place of the speech bubble (app icon, installed web app, notifications).
- Added `tests/ui_smoke.cjs`, a browser test that taps through navigation, commenting and the image picker.

## 0.2.0
- Installable web app, unread badges, a "last read" marker in the feed, following whole groups on or off, infinite scroll, notification switches, stricter image-size checks.

## 0.1.0
- First release.
