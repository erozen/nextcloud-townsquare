# Town Square

A small, self-contained social feed for the people on your Nextcloud.

Town Square turns a Nextcloud server into a private social network for a family, club or team. There is no
federation, no tracking and no algorithm. Everything stays on your server.

- **Text and image posts**, with several images per post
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
| Image storage | In a `Town Square` folder in the **author's own Nextcloud files**, so images count against their quota and are covered by your normal backups. |
| Image privacy | Metadata such as GPS position, camera details and free text is removed from every image on upload. JPEGs are re-encoded (the EXIF rotation is applied first). PNG, WebP and GIF are rewritten without touching the picture data, so animation and transparency survive. An image that cannot be cleaned is refused rather than stored with its metadata. |
| Image size | At most 50 megapixels and 20000 pixels on a side, checked before anything is decoded. Every size field in the file is checked, not just the first one (a GIF has a screen size and a size per frame, a WebP a canvas size and a picture size, and programs trust different ones), and a file whose fields disagree is refused. A flat-colour image of 12000 x 12000 pixels is only a couple of megabytes but needs over half a gigabyte of memory to open, so the file size limit alone does not protect the server. |
| Image formats | JPEG, PNG, WebP and GIF. SVG is refused because it can carry scripts. |
| Unread | "Read up to here" is one number for posts and one for comments per person. A person's first visit counts everything that already exists as read. Posts count as read once the feed has been shown on screen; comments count as read when you open your own profile (each post there says how many are new). |
| Following groups | Switching a group on follows everyone in it and anyone who joins later. Switching it off removes only the follows that came from groups: people you followed by hand, or who are also in another group you follow, stay followed. Groups an admin has set up for auto-follow start switched on, and opting out is remembered. People only see the groups they belong to. |
| Deleting | Authors and admins can delete a post. A comment can be deleted by its writer, by the author of the post it is on, and by admins. Deleting a post removes its image files. |
| Deleting a user | Their posts, likes, comments and follows are removed. Town Square's cleanup runs before other apps' handlers and never blocks the deletion if it fails. Content of an account that no longer exists is hidden from everyone, and `occ townsquare:cleanup-orphans` finds and removes any leftovers (see Maintenance). |

## Install

From the Nextcloud app store once published, or manually:

```bash
cd /path/to/nextcloud/apps
git clone https://github.com/erozen/nextcloud-townsquare.git
cd townsquare
npm ci && npm run build
php /path/to/nextcloud/occ app:enable townsquare
```

Notifications are delivered by Nextcloud's **Notifications** app, which is normally installed already. Without it everything else works and nothing is sent.

### Settings

As an administrator, open *Administration settings, Additional settings, Town Square*:

- **Auto-follow groups**: members of the selected groups follow each other. Anyone can still unfollow, and that choice
  is remembered, so the sync never quietly re-follows someone.
- **Most images in one post** and **Largest image**. PHP's `upload_max_filesize` and `post_max_size` also apply.

## API

All endpoints live under `/index.php/apps/townsquare/api`, use normal Nextcloud authentication (including app
passwords with Basic auth plus the `OCS-APIREQUEST: true` header) and return JSON. This is meant to make native mobile
apps possible later.

| Method and path | Purpose |
| --- | --- |
| `GET /feed?before=<id>&limit=<n>` | Your feed. Pass the returned `next` as `before` for the next page. |
| `POST /posts` | Multipart form with `body` and any number of `images[]` files |
| `GET /posts/{id}` / `DELETE /posts/{id}` | Read or delete a post |
| `POST` / `DELETE /posts/{id}/like` | Like or unlike |
| `GET` / `POST /posts/{id}/comments` | List or add comments (`{"body": "..."}`) |
| `DELETE /comments/{id}` | Delete a comment |
| `GET /people` | Everyone on the server, with follow state |
| `GET /users/{uid}` and `/users/{uid}/posts` | Profile and a person's posts |
| `GET /users/{uid}/followers` and `/following` | Follow lists |
| `POST` / `DELETE /users/{uid}/follow` | Follow or unfollow |
| `GET /unread` and `POST /unread/read` | Counts of new items and how far you have read (`{"posts": id, "comments": id}` to mark read) |
| `GET /groups` and `PUT /groups/follow` | Your groups, and follow or unfollow one (`{"group": "family", "follow": true}`) |
| `GET` / `PUT /preferences` | Your notification switches (`notifyPosts`, `notifyComments`) |
| `GET /images/{id}?w=<px>` | An image, optionally resized |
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

Build an app store archive with `make appstore`.

## Known limitations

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
