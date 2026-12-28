# Town Square

A small, self-contained social feed for the people on your Nextcloud.

Town Square turns a Nextcloud server into a private social network for a family, club or team. There is no
federation, no tracking and no algorithm. Everything stays on your server.

- **Photos, short videos and animated GIFs** in posts and in comments. Phone photos (including HEIC) are converted to JPEG and shrunk on the server, so big uploads are fine
- **Links** in posts and comments are clickable
- **Chronological feed** of yourself and the people you follow, newest first
- **Follow anyone** on the server, no approval needed
- **Likes and comments** on any post you can see
- **Notifications** (optional) in Nextcloud's own notification bell for new posts from people you follow and for comments on your posts. Each person can switch either one off under *Notifications* at the bottom of the Town Square sidebar
- **Auto-follow groups**: members of groups you choose automatically follow each other, including people who join later
- **New-item badges**: a count on *Home* (new posts) and *My profile* (new comments on your posts), a dot on Town Square's icon in Nextcloud's app menu, and a "You have read everything below" line in the feed
- **Follow whole groups** from the People page: follow everyone in a group, including people who join later, and switch it off again
- **Dashboard widget**: the newest posts from the people you follow, with new ones marked, on Nextcloud's dashboard (add it with *Customize*)
- Older posts load by themselves as you scroll
- **Installable web app**: add it to a phone's home screen and it opens full screen with its own icon
- Works in the browser on desktop and phones, in light and dark themes

Requires Nextcloud 33 to 35 and PHP 8.2 or newer.

## Design decisions

| Topic | Choice |
| --- | --- |
| Who can comment | Anyone who can see the post. There is no mutual-follow rule. Following only decides what appears in your feed. |
| Who can see posts | Every user on the server can open any post and profile. Following is about your feed, not about privacy. |
| Media storage | In a `Town Square` folder in the **author's own Nextcloud files**, so photos and videos count against their quota and are covered by your normal backups. |
| Image privacy | Metadata such as GPS position, camera details and free text is removed from every image on upload. JPEGs are re-encoded (the EXIF rotation is applied first). PNG, WebP and GIF are rewritten without touching the picture data, so animation and transparency survive. An image that cannot be cleaned is refused rather than stored with its metadata. |
| Image size | At most 50 megapixels and 20000 pixels on a side, checked before anything is decoded. Every size field in the file is checked, not just the first one (a GIF has a screen size and a size per frame, a WebP a canvas size and a picture size, and programs trust different ones), and a file whose fields disagree is refused. A flat-colour image of 12000 x 12000 pixels is only a couple of megabytes but needs over half a gigabyte of memory to open, so the file size limit alone does not protect the server. |
| Photo formats and size | JPEG, PNG, WebP, GIF, and HEIC/AVIF (converted to JPEG). Uploads of up to **50 MB** by default (admin setting). After upload a photo is turned upright, scaled to at most 2560 pixels on its longest side and re-encoded, so what is stored is typically a few hundred kilobytes to a few megabytes (never more than 12 MB). A PNG screenshot or an image with transparency stays a PNG when it is small enough. SVG is refused because it can carry scripts. |
| Animations | Animated GIF, animated WebP and animated PNG are stored as they are (stripped of metadata, loops and frames kept) and are never flattened into a still. They are limited to 12 MB and to a total of 400 million pixels over all frames. Anything bigger should be posted as a video. |
| Videos | One video per post or comment, up to **30 seconds** and 300 MB by default (both admin settings). Every video is converted on the server to MP4 (H.264 and AAC, at most 1280 pixels wide, 30 frames a second) with its location and other metadata removed, so it plays everywhere, and a poster picture is made. A video that is already in that form is copied without re-encoding. Phone rotation flags are applied, HDR is converted to normal colours where the server can. Conversion happens while you wait after the upload (the form says "Processing"), one video at a time on the whole server. Videos need `ffmpeg` on the server; if it is missing, videos are simply not offered. |
| Comments | Comments can carry the same photos, animations and videos as posts. They are stored in the commenter's folder and removed with the comment, with the post, or with the account. |
| Unread | "Read up to here" is one number for posts and one for comments per person. A person's first visit counts everything that already exists as read. Posts count as read once the feed has been shown on screen; comments count as read when you open your own profile (each post there says how many are new). |
| Following groups | Switching a group on follows everyone in it and anyone who joins later. Switching it off removes only the follows that came from groups: people you followed by hand, or who are also in another group you follow, stay followed. Groups an admin has set up for auto-follow start switched on, and opting out is remembered. People only see the groups they belong to. |
| Deleting | Authors and admins can delete a post. A comment can be deleted by its writer, by the author of the post it is on, and by admins. Deleting a post removes its photo and video files, including those on its comments. |
| Deleting a user | Their posts, likes, comments and follows are removed. Town Square's cleanup runs before other apps' handlers and never blocks the deletion if it fails. Content of an account that no longer exists is hidden from everyone, and `occ townsquare:cleanup-orphans` finds and removes any leftovers (see Maintenance). |

## Install

**Requirements:** Nextcloud 33 to 35 and PHP 8.2 to 8.5. PHP's GD extension is needed for photos: it is used to re-encode
JPEGs and apply their rotation.

**Optional, for HEIC photos and videos.** Town Square finds these by itself and the admin page shows what it found. If
something is missing, only that feature is switched off (the picker does not offer it) and everything else works.

| Feature | What the server needs |
| --- | --- |
| HEIC / AVIF photos (iPhone, newer Android) | Any one of: the PHP `imagick` extension built with HEIF support, the ImageMagick command (`magick` or `convert`) with HEIC support, or `heif-convert` (Debian/Ubuntu package `libheif-examples`; also install `libheif-plugin-libde265` and `libheif-plugin-x265` where they exist as separate packages). |
| Videos | `ffmpeg` and `ffprobe` with the libx264 encoder (Debian/Ubuntu package `ffmpeg`). |
| Large uploads | PHP's `upload_max_filesize` and `post_max_size` must be at least as big as the largest video or photo you allow (a 30 second phone video is often 50 to 150 MB). The admin page shows the current values. |

If a program is installed somewhere unusual, tell Town Square where with
`occ config:app:set townsquare ffmpeg_path --value=/path/to/ffmpeg` (likewise `ffprobe_path`, `magick_path`,
`convert_path`, `heif_convert_path`).

**Nextcloud AIO:** I could not confirm which of these the AIO Nextcloud container ships, so check the admin page after
installing (*Administration settings, Additional settings, Town Square*). If HEIC or video shows as unavailable, AIO
has settings for adding Alpine packages and PHP extensions to its Nextcloud container (look for
`NEXTCLOUD_ADDITIONAL_APKS` and `NEXTCLOUD_ADDITIONAL_PHP_EXTENSIONS` in AIO's documentation; I have not verified the
current names) and for its upload limit. The packages you would need are `ffmpeg` and `imagemagick` with `libheif`. The **Notifications** app is optional and is normally installed already. Without it
everything works and no notifications are sent.

The app folder must be called `townsquare`. A folder with any other name is not found by Nextcloud.

### From a release (no build tools needed)

1. Download `townsquare-X.Y.Z.tar.gz` from the [Releases page](https://github.com/erozen/nextcloud-townsquare/releases).
   It already contains the built front end.
2. Unpack it into Nextcloud's apps folder, so you end up with `.../apps/townsquare/appinfo/info.xml`. Use `custom_apps`
   instead of `apps` if that is where you keep third-party apps, and check that your `config.php` lists it under `apps_paths`.
3. Give the web server's user ownership, then enable the app:

```bash
cd /var/www/nextcloud/apps
sudo tar xzf /path/to/townsquare-X.Y.Z.tar.gz
sudo chown -R www-data:www-data townsquare
sudo -u www-data php /var/www/nextcloud/occ app:enable townsquare
```

If you cannot run `occ`, reload Nextcloud's *Apps* page after step 2. Town Square is listed under *Disabled apps* and has
an **Enable** button.

If `app:enable` answers "Could not download app", Nextcloud did not find the folder and is looking in the app store
instead. Check the folder name and that `townsquare/appinfo/info.xml` exists directly inside it, not one level deeper.

### Nextcloud AIO (Docker)

AIO keeps third-party apps in `custom_apps` on a Docker volume, and Nextcloud's own tools run inside the
`nextcloud-aio-nextcloud` container.

```bash
tar xzf townsquare-X.Y.Z.tar.gz
sudo docker cp townsquare nextcloud-aio-nextcloud:/var/www/html/custom_apps/
sudo docker exec nextcloud-aio-nextcloud chown -R www-data:www-data /var/www/html/custom_apps/townsquare
sudo docker exec --user www-data nextcloud-aio-nextcloud php occ app:enable townsquare
```

You can also copy the folder straight into the volume (usually
`/var/lib/docker/volumes/nextcloud_aio_nextcloud/_data/custom_apps/`) with a file manager, set its owner to uid 33, and
press **Enable** on the *Apps* page. `custom_apps` survives AIO updates and is part of AIO's backups.

### From source

You need Node.js 22 and npm 10. Clone into a folder called `townsquare`:

```bash
cd /var/www/nextcloud/apps
sudo git clone https://github.com/erozen/nextcloud-townsquare.git townsquare
cd townsquare
sudo npm ci && sudo npm run build
sudo chown -R www-data:www-data .
sudo -u www-data php /var/www/nextcloud/occ app:enable townsquare
```

`make appstore` builds the same archive that the releases contain, as `build/townsquare.tar.gz`.

### Upgrading

Take a backup first (on AIO, use its backup button). Then replace the folder, so that files from the old version do not
linger, and let Nextcloud apply any database changes:

```bash
sudo rm -rf /var/www/nextcloud/apps/townsquare
# unpack the new release in its place, then:
sudo chown -R www-data:www-data /var/www/nextcloud/apps/townsquare
sudo -u www-data php /var/www/nextcloud/occ upgrade
```

On AIO, remove the old folder inside the container, copy the new one in as above, and run `occ upgrade` with
`docker exec --user www-data`. Version 1.0 adds a database column set, which `occ upgrade` creates. Then hard-refresh your browser (Ctrl+Shift+R) once, and if you installed it as a web app,
close and reopen it. Your posts, follows and settings are kept. The notes for each version are in the
[changelog](CHANGELOG.md).

### On a phone

Open `https://your-nextcloud/apps/townsquare/` in the phone's browser and sign in. Nextcloud must be served over HTTPS.

- **Android (Chrome or Firefox):** menu, then **Install app** or **Add to Home screen**.
- **iPhone and iPad (Safari):** Share, then **Add to Home Screen**.
- **Desktop (Chrome or Edge):** the install icon at the right of the address bar.

It then opens full screen with its own icon. If you installed an earlier version, remove it and add it again to pick up a
changed icon.

### Dashboard widget

Each person can add the **Town Square** widget on their dashboard: *Customize*, then tick *Town Square*. It shows the newest
posts from the people they follow.

### Notifications

Notifications about new posts and comments are delivered by Nextcloud's Notifications app. Each person chooses which to
receive under *Notifications* at the bottom of Town Square's sidebar.

### Settings

As an administrator, open *Administration settings, Additional settings, Town Square*:

- **Auto-follow groups**: members of the selected groups follow each other. Anyone can still unfollow, and that choice
  is remembered, so the sync never quietly re-follows someone.
- **Most attachments in one post or comment**, **Largest photo upload**, **Largest video upload** and **Longest video**.
  Photos are shrunk after upload, so the photo limit is about what gets sent, not what is stored.
- A status panel shows whether HEIC conversion and video are available on this server, and the PHP upload limits that
  also apply.

## API

All endpoints live under `/index.php/apps/townsquare/api`, use normal Nextcloud authentication (including app
passwords with Basic auth plus the `OCS-APIREQUEST: true` header) and return JSON. This is meant to make native mobile
apps possible later.

| Method and path | Purpose |
| --- | --- |
| `GET /feed?before=<id>&limit=<n>` | Your feed. Pass the returned `next` as `before` for the next page. |
| `POST /posts` | Multipart form with `body` and any number of `media[]` files (photos, and at most one video). `images[]` is accepted as an older name. |
| `GET /posts/{id}` / `DELETE /posts/{id}` | Read or delete a post |
| `POST` / `DELETE /posts/{id}/like` | Like or unlike |
| `GET` / `POST /posts/{id}/comments` | List or add comments. Send JSON `{"body": "..."}`, or a multipart form with `body` and `media[]` files |
| `DELETE /comments/{id}` | Delete a comment |
| `GET /people` | Everyone on the server, with follow state |
| `GET /users/{uid}` and `/users/{uid}/posts` | Profile and a person's posts |
| `GET /users/{uid}/followers` and `/following` | Follow lists |
| `POST` / `DELETE /users/{uid}/follow` | Follow or unfollow |
| `GET /unread` and `POST /unread/read` | Counts of new items and how far you have read (`{"posts": id, "comments": id}` to mark read) |
| `GET /groups` and `PUT /groups/follow` | Your groups, and follow or unfollow one (`{"group": "family", "follow": true}`) |
| `GET` / `PUT /preferences` | Your notification switches (`notifyPosts`, `notifyComments`) |
| `GET /media/{id}?w=<px>` | A photo (optionally resized; animations are never resized) or a video (supports `Range` requests). `?poster=1` gives a video's still picture. `/images/{id}` still works. |
| `GET` / `PUT /admin/settings`, `POST /admin/sync` | Admin only |

## Maintenance

```bash
php occ townsquare:cleanup-orphans          # list content that belongs to accounts that no longer exist
php occ townsquare:cleanup-orphans --force  # delete it
```

This is only needed after an interrupted account deletion (for example when another app's handler failed).
It is deliberately a manual command and never runs in the background: if a user backend such as LDAP is briefly
offline its accounts look missing, and an automatic purge would delete real people's posts. The command also
refuses to delete anything when every account looks missing.

## Mobile

The first version is a responsive web app. Open it on a phone and use *Add to home screen* (Android: *Install app*): it then opens full screen with its own icon. The API above is complete
enough for a native client; a single cross-platform app (Flutter or React Native) that signs in with Nextcloud's
login flow would cover both Android and iOS.

## Development

```bash
npm ci
npm run dev      # rebuild on change
```

The end-to-end API test runs against a real Nextcloud with the app enabled and the accounts `alice`, `bob`, `carol`,
`dave` (one shared password), see the header of [`tests/api_smoke.py`](tests/api_smoke.py). It expects a fresh
instance, and the CI workflow in `.github/workflows/test.yml` shows the whole setup.

```bash
TS_OCC="php /path/to/nextcloud/occ" TS_DATA_DIR=/path/to/nextcloud/data python3 tests/api_smoke.py
```

The media checks use Pillow, pillow-heif and ffmpeg to make their test files and skip the parts they cannot make.
`node tests/links.test.mjs` tests link detection, and `tests/ui_smoke.cjs` is a browser test (see its header).

Build an app store archive with `make appstore`.

## Known limitations

- Videos are converted while the person waits, one at a time. A 30 second clip takes a few seconds to a minute depending on the server; several people posting videos at once queue up behind each other.
- A video must be under the length limit when uploaded; there is no trimming tool.
- Links are made for `http://`, `https://` and `www.` addresses only. There are no link previews.
- No private posts, blocking, reporting, hashtags, mentions or search. Admins can delete any post or comment.
- No rate limiting on posting, commenting, liking or following.
- The people lists show every account on the server and do not follow Nextcloud's "only share with group members" setting.
- A disabled account's existing posts and comments stay visible (only a deleted account's are hidden).
- Notifications cover new posts and comments only, not likes or new followers. Delivery goes through the Notifications app and has been tested against a stand-in for it (`tests/notification_probe.php`), not against the real app.
- Following a large group does one database write per member, which is fine for a family or club and slow for a group of thousands.
- The unread badge in Nextcloud's app menu is worked out when a page is loaded, and the in-app counts refresh every minute. There is no push to the phone.
- Installing as an app needs no extra server setup, but it is a shortcut-style web app: no offline mode and no push.
- A post notifies every follower of its author, so an account that posts a lot notifies a lot. There is no rate limiting.
- Everything on the server can see everyone's posts. If you need privacy between groups, this is the wrong tool.

## License

AGPL-3.0-or-later, the same as Nextcloud. See [LICENSE](LICENSE).
