# Changelog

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
