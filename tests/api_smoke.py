#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Town Square contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""
End-to-end smoke test for the Town Square HTTP API, run against a real Nextcloud.

It expects a *fresh* instance with Town Square enabled and these accounts, all
sharing one password: alice, bob, carol, dave (plus an admin account).

    TS_BASE        base URL of the app   (default http://127.0.0.1:8080/index.php/apps/townsquare)
    TS_PASSWORD    password of alice..dave  (default Test-pass-12345-x)
    TS_ADMIN_PASSWORD  password of "admin"  (default Admin-pass-12345)
    TS_OCC         command that runs occ, e.g. "php /srv/nextcloud/occ" (needed for the group tests)
    TS_DATA_DIR    Nextcloud data directory (optional; enables the "files are cleaned up" checks)
    TS_SQLITE      path of Nextcloud's SQLite database (optional; enables the leftover-content checks)

Standard library only, so it can run anywhere. Exit status is non-zero if any check fails.
"""

import base64
import json
import os
import shlex
import struct
import subprocess
import sys
import time
import urllib.error
import urllib.request
import uuid
import zlib

BASE = os.environ.get('TS_BASE', 'http://127.0.0.1:8080/index.php/apps/townsquare').rstrip('/')
PASSWORD = os.environ.get('TS_PASSWORD', 'Test-pass-12345-x')
ADMIN_PASSWORD = os.environ.get('TS_ADMIN_PASSWORD', 'Admin-pass-12345')
OCC = os.environ.get('TS_OCC')
DATA_DIR = os.environ.get('TS_DATA_DIR')

# 40x20 gradient JPEG, no metadata.
JPEG_40x20 = base64.b64decode(
    '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gODAK'
    '/9sAQwAGBAUGBQQGBgUGBwcGCAoQCgoJCQoUDg8MEBcUGBgXFBYWGh0lHxobIxwWFiAsICMmJykqKRkfLTAtKDAlKCko/9sAQwEHBwcKCAoT'
    'CgoTKBoWGigoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgo/8AAEQgAFAAoAwEiAAIRAQMRAf/EAB8A'
    'AAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHw'
    'JDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeo'
    'qaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkK'
    'C//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpD'
    'REVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW'
    '19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A8Rt9F/2a07fReny13FvovT5a07fReny171XNfM8LL8621OHt9F6fLWnb6L/s'
    '13Fvov8As1qW+i9Plrzaua+Z9tl+dbanD2+i9Plor0u30Xp8tFefLNddz7ChnXublG3tYuPlrUt7WL+7RRXBVkz+W8vk9NTTt7WLj5a07e1i'
    '4+WiivNqyZ9vl8npqadvaxf3aKKK8+Unc+voSfJuf//Z'
)
GIF_1x1 = base64.b64decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7')
SECRET = b'secret-gps-location'

passed = 0
failed = []


def check(condition, message):
    global passed
    if condition:
        passed += 1
        print(f'  ok   {message}')
    else:
        failed.append(message)
        print(f'  FAIL {message}')


def section(title):
    print(f'\n== {title}')


def png(width=8, height=8):
    raw = b''.join(b'\x00' + bytes([(x * 30) % 256, (y * 30) % 256, 200] * 1) * 1 for y in range(height) for x in [0])
    rows = b''
    for y in range(height):
        rows += b'\x00' + b''.join(bytes([(x * 30) % 256, (y * 30) % 256, 200]) for x in range(width))

    def chunk(kind, data):
        body = kind + data
        return struct.pack('>I', len(data)) + body + struct.pack('>I', zlib.crc32(body) & 0xFFFFFFFF)

    return (b'\x89PNG\r\n\x1a\n'
            + chunk(b'IHDR', struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0))
            + chunk(b'IDAT', zlib.compress(rows))
            + chunk(b'IEND', b''))


def jpeg_with_exif(orientation):
    """The test JPEG with an EXIF block holding an orientation and a 'secret' description."""
    description = SECRET + b'\x00'
    ifd = struct.pack('<H', 2)
    ifd += struct.pack('<HHII', 0x010E, 2, len(description), 8 + 2 + 24 + 4)
    ifd += struct.pack('<HHIHH', 0x0112, 3, 1, orientation, 0)
    ifd += struct.pack('<I', 0)
    tiff = b'II*\x00' + struct.pack('<I', 8) + ifd + description
    payload = b'Exif\x00\x00' + tiff
    segment = b'\xff\xe1' + struct.pack('>H', len(payload) + 2) + payload
    return JPEG_40x20[:2] + segment + JPEG_40x20[2:]


def png_chunk(kind, data):
    body = kind + data
    return struct.pack('>I', len(data)) + body + struct.pack('>I', zlib.crc32(body) & 0xFFFFFFFF)


def png_with_metadata(secret):
    """A valid PNG with text and EXIF chunks, plus hidden data appended after the end marker."""
    base = png(16, 8)
    extra = png_chunk(b'tEXt', b'Comment\x00' + secret) + png_chunk(b'eXIf', b'MM\x00*' + secret) + png_chunk(b'tIME', b'\x07\xea\x0b\x1b\x00\x00\x00')
    return base[:33] + extra + base[33:] + b'TRAILER' + secret


def webp_with_metadata(secret):
    """A valid lossless WebP in an extended (VP8X) container that also holds EXIF and XMP."""
    sample = base64.b64decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==')
    vp8l = sample[12:12 + 8 + 13]  # the picture chunk of the 1x1 sample (13 bytes of data)

    def chunk(kind, data):
        return kind + struct.pack('<I', len(data)) + data + (b'\0' if len(data) % 2 else b'')

    vp8x = chunk(b'VP8X', bytes([0x0C]) + b'\0\0\0' + b'\0\0\0' + b'\0\0\0')  # flags: has EXIF + has XMP
    body = b'WEBP' + vp8x + vp8l + (b'\0' if len(vp8l) % 2 else b'') + chunk(b'EXIF', b'Exif\0\0' + secret) + chunk(b'XMP ', b'<x:xmpmeta>' + secret + b'</x:xmpmeta>')
    return b'RIFF' + struct.pack('<I', len(body)) + body


def gif_with_metadata(secret):
    """The 1x1 GIF with a comment, an XMP block and a (needed) looping extension inserted."""
    comment = b'\x21\xFE' + bytes([len(secret)]) + secret + b'\x00'
    xmp = b'\x21\xFF\x0BXMP DataXMP' + bytes([len(secret)]) + secret + b'\x00'
    loop = b'\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00'
    at = 19  # after header, screen descriptor and the 2-colour palette
    return GIF_1x1[:at] + comment + xmp + loop + GIF_1x1[at:]


def jpeg_header_only(width, height):
    """Only a JPEG header that claims these dimensions. Nothing to decode, so it is a few dozen bytes."""
    sof = b'\xFF\xC0' + struct.pack('>HBHHB', 17, 8, height, width, 3) + b'\x01\x22\x00\x02\x11\x01\x03\x11\x01'
    return b'\xFF\xD8' + sof + b'\xFF\xD9'


def gif_lying(screen, frame, frame_at=(0, 0)):
    """A GIF whose logical screen says one size and whose single frame says another."""
    header = b'GIF89a' + struct.pack('<HH', *screen) + b'\x80\x00\x00' + b'\x00\x00\x00\xff\xff\xff'
    image = b'\x2C' + struct.pack('<HHHH', frame_at[0], frame_at[1], frame[0], frame[1]) + b'\x00' + b'\x02\x02\x44\x01\x00'
    return header + image + b'\x3B'


def webp_lying(canvas, bitstream):
    """A lossless WebP whose VP8X canvas and VP8L picture header give different sizes."""
    vp8l_data = b'\x2F' + struct.pack('<I', (bitstream[0] - 1) | ((bitstream[1] - 1) << 14)) + b'\x00\x00\x00\x00'
    vp8l = b'VP8L' + struct.pack('<I', len(vp8l_data)) + vp8l_data + (b'\0' if len(vp8l_data) % 2 else b'')
    vp8x_data = bytes([0]) + b'\0\0\0' + struct.pack('<I', canvas[0] - 1)[:3] + struct.pack('<I', canvas[1] - 1)[:3]
    body = b'WEBP' + b'VP8X' + struct.pack('<I', 10) + vp8x_data + vp8l
    return b'RIFF' + struct.pack('<I', len(body)) + body


def jpeg_two_frame_headers(first, second):
    """Two start-of-frame headers: a naive reader takes the first, a decoder may take the second."""
    def sof(size):
        return b'\xFF\xC0' + struct.pack('>HBHHB', 17, 8, size[1], size[0], 3) + b'\x01\x22\x00\x02\x11\x01\x03\x11\x01'
    return b'\xFF\xD8' + sof(first) + sof(second) + b'\xFF\xD9'


def multipart(fields, files):
    boundary = uuid.uuid4().hex
    out = b''
    for name, value in fields.items():
        out += f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
    for name, filename, ctype, content in files:
        out += (f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{filename}"\r\n'
                f'Content-Type: {ctype}\r\n\r\n').encode() + content + b'\r\n'
    out += f'--{boundary}--\r\n'.encode()
    return out, f'multipart/form-data; boundary={boundary}'


def auth(user):
    password = ADMIN_PASSWORD if user == 'admin' else PASSWORD
    return 'Basic ' + base64.b64encode(f'{user}:{password}'.encode()).decode()


def call(method, path, user, json_body=None, fields=None, files=None):
    """Returns (status, decoded JSON or raw bytes, headers)."""
    password = ADMIN_PASSWORD if user == 'admin' else PASSWORD
    headers = {
        'OCS-APIREQUEST': 'true',
        'Authorization': 'Basic ' + base64.b64encode(f'{user}:{password}'.encode()).decode(),
    }
    data = None
    if files is not None:
        data, headers['Content-Type'] = multipart(fields or {}, files)
    elif json_body is not None:
        data = json.dumps(json_body).encode()
        headers['Content-Type'] = 'application/json'

    request = urllib.request.Request(BASE + path, data=data, method=method, headers=headers)
    try:
        response = urllib.request.urlopen(request)
    except urllib.error.HTTPError as error:
        response = error
    body = response.read()
    try:
        body = json.loads(body)
    except ValueError:
        pass
    return response.status, body, response.headers


def occ(*args):
    if not OCC:
        return None
    command = shlex.split(OCC) + list(args)
    return subprocess.run(command, capture_output=True, text=True, env={**os.environ, 'OC_PASS': PASSWORD})


def post(user, body='', images=()):
    files = [('media[]', name, ctype, content) for name, ctype, content in images]
    return call('POST', '/api/posts', user, fields={'body': body}, files=files)


def feed_ids(user, **params):
    query = '&'.join(f'{k}={v}' for k, v in params.items())
    status, data, _ = call('GET', '/api/feed' + ('?' + query if query else ''), user)
    return status, data


def town_square_files(user):
    if not DATA_DIR:
        return None
    folder = os.path.join(DATA_DIR, user, 'files', 'Town Square')
    return sorted(os.listdir(folder)) if os.path.isdir(folder) else []


def make_fixtures():
    """Photos and clips for the media checks. Anything that cannot be made here is simply skipped."""
    import io
    import shutil
    import tempfile
    out = {'dir': tempfile.mkdtemp(prefix='ts-media-')}
    try:
        from PIL import Image
    except ImportError:
        return out
    import random
    random.seed(7)

    def noise(w, h):
        return Image.frombytes('RGB', (w, h), random.randbytes(w * h * 3))

    # A phone-sized photo, tagged "rotate 90 degrees when showing". Big, because noise does not compress.
    big = noise(4000, 3000)
    exif = Image.Exif()
    exif[0x0112] = 6
    buffer = io.BytesIO()
    big.save(buffer, 'JPEG', quality=97, exif=exif)
    out['big_jpeg'] = buffer.getvalue()

    # An animation of three different frames, in each format that can carry one.
    frames = [noise(64, 48).convert('P') for _ in range(3)]
    for kind, fmt in (('gif', 'GIF'), ('apng', 'PNG'), ('webp', 'WEBP')):
        buffer = io.BytesIO()
        source = [f.convert('RGB') for f in frames] if fmt != 'GIF' else frames
        source[0].save(buffer, fmt, save_all=True, append_images=source[1:], loop=0, duration=80)
        out[kind] = buffer.getvalue()

    try:
        import pillow_heif
        pillow_heif.register_heif_opener()
        buffer = io.BytesIO()
        noise(1600, 1200).save(buffer, 'HEIF', quality=60)
        out['heic'] = buffer.getvalue()
    except Exception:
        pass

    if shutil.which('ffmpeg'):
        def clip(name, seconds, *extra, size='640x360'):
            path = os.path.join(out['dir'], name)
            command = ['ffmpeg', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', f'testsrc=duration={seconds}:size={size}:rate=25',
                       '-f', 'lavfi', '-i', f'sine=duration={seconds}', *extra, path]
            if subprocess.run(command).returncode == 0:
                out[name] = open(path, 'rb').read()
        clip('short.mp4', 4, '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac')
        clip('long.mp4', 40, '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', size='160x90')
        clip('clip.webm', 3, '-c:v', 'libvpx', '-b:v', '300k', '-c:a', 'libvorbis')
        # A phone filming sideways stores the picture unrotated plus a "turn 90 degrees" flag.
        clip('plain.mp4', 3, '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac')
        if 'plain.mp4' in out:
            path = os.path.join(out['dir'], 'rotated.mov')
            subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-display_rotation', '90', '-i', os.path.join(out['dir'], 'plain.mp4'), '-c', 'copy', path])
            if os.path.exists(path):
                out['rotated.mov'] = open(path, 'rb').read()
    return out


def frame_count(data):
    import io
    from PIL import Image
    return getattr(Image.open(io.BytesIO(data)), 'n_frames', 1)


def media_checks():
    fixtures = make_fixtures()
    have_pil = 'big_jpeg' in fixtures

    section('big phone photos are accepted and shrunk')
    if have_pil:
        big = fixtures['big_jpeg']
        check(len(big) > 10 * 1024 * 1024, f'the test photo is over the old 10 MB limit ({len(big) // 1024 // 1024} MB)')
        status, made, _ = post('alice', 'big photo', [('IMG_0001.jpg', 'image/jpeg', big)])
        check(status == 200 and made['media'][0]['kind'] == 'image', 'a photo over 10 MB is accepted now')
        item = made['media'][0]
        check(max(item['width'], item['height']) <= 2560, 'it was scaled down to at most 2560 pixels')
        check((item['width'], item['height']) == (2250 * 0 + item['width'], item['height']) and item['height'] > item['width'], 'the "rotate" tag was applied (a landscape photo became portrait)')
        stored = call('GET', f'/api/media/{item["id"]}', 'bob')[1]
        check(len(stored) < 12 * 1024 * 1024 and stored[:2] == b'\xff\xd8', f'and stored as a JPEG under 12 MB ({len(stored) // 1024} KB)')
        check(b'Exif' not in stored[:64], 'with its metadata removed')
        call('DELETE', f'/api/posts/{made["id"]}', 'alice')
    else:
        print('  (Pillow is missing: skipping the photo checks)')

    section('HEIC photos are converted to JPEG')
    if 'heic' in fixtures:
        status, made, _ = post('alice', 'heic', [('IMG_0100.HEIC', 'image/heic', fixtures['heic'])])
        if status == 400:
            print('  (this server cannot convert HEIC: checking the refusal instead)')
            check('HEIC' in json.dumps(made) or 'convert' in json.dumps(made), 'a clear message says why')
        else:
            item = made['media'][0]
            check(status == 200 and item['mime'] == 'image/jpeg', 'a HEIC photo comes out as image/jpeg')
            check((item['width'], item['height']) == (1600, 1200), 'with its size kept')
            stored = call('GET', f'/api/media/{item["id"]}', 'bob')[1]
            check(stored[:2] == b'\xff\xd8', 'the stored file really is a JPEG')
            names = town_square_files('alice')
            check(names is None or not any(n.lower().endswith(('.heic', '.heif')) for n in names), 'no HEIC file is left in the Files folder')
            call('DELETE', f'/api/posts/{made["id"]}', 'alice')
        count = len(feed_ids('alice')[1]['posts'])
        status, data, _ = post('alice', 'fake', [('x.heic', 'image/heic', b'\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic' + b'\x00' * 64)])
        check(status == 400 and isinstance(data, dict) and 'x.heic' in data.get('message', ''), 'a broken HEIC file is refused, naming the file')
        check(len(feed_ids('alice')[1]['posts']) == count, 'and nothing is posted')
    else:
        print('  (cannot make HEIC fixtures here: skipping)')

    section('animations keep moving')
    if have_pil:
        for kind, name, ctype in (('gif', 'loop.gif', 'image/gif'), ('apng', 'loop.png', 'image/png'), ('webp', 'loop.webp', 'image/webp')):
            status, made, _ = post('alice', kind, [(name, ctype, fixtures[kind])])
            if status != 200:
                check(False, f'an animated {kind} is accepted ({made})')
                continue
            item = made['media'][0]
            check(item['animated'] is True, f'an animated {kind} is recognised as an animation')
            check(frame_count(call('GET', f'/api/media/{item["id"]}', 'bob')[1]) == 3, f'and all 3 frames of the {kind} are kept')
            thumb = call('GET', f'/api/media/{item["id"]}?w=20', 'bob')[1]
            check(frame_count(thumb) == 3, f'asking for a small version of the {kind} does not flatten it')
            call('DELETE', f'/api/posts/{made["id"]}', 'alice')
        count = len(feed_ids('alice')[1]['posts'])
        still = post('alice', 'still gif', [('still.gif', 'image/gif', GIF_1x1)])
        check(still[0] == 200 and still[1]['media'][0]['animated'] is False, 'a one-frame GIF is not marked as an animation')
        call('DELETE', f'/api/posts/{still[1]["id"]}', 'alice')

    section('short videos')
    if 'short.mp4' in fixtures:
        status, made, _ = post('alice', 'a video', [('MOV_0001.mp4', 'video/mp4', fixtures['short.mp4'])])
        check(status == 200 and made['media'][0]['kind'] == 'video' and made['media'][0]['mime'] == 'video/mp4', 'a short video is accepted')
        video = made['media'][0]
        check(3 <= video['duration'] <= 5 and video['poster'] is True, 'its length is recorded and it has a poster picture')
        status, data, headers = call('GET', f'/api/media/{video["id"]}', 'bob')
        check(status == 200 and data[4:8] == b'ftyp' and headers.get('Accept-Ranges') == 'bytes', 'it is served as MP4 with range support')
        check(headers.get('X-Content-Type-Options') == 'nosniff' and "sandbox" in (headers.get('Content-Security-Policy') or ''), 'with nosniff and a locked-down content policy')
        moov, mdat = data.find(b'moov'), data.find(b'mdat')
        check(0 < moov < mdat, 'the index is at the front, so it starts playing before it has downloaded')
        status, part, headers = call_range(f'/api/media/{video["id"]}', 'bob', 'bytes=100-199')
        check(status == 206 and len(part) == 100 and headers.get('Content-Range', '').startswith('bytes 100-199/'), 'a byte range gets a 206 with just those bytes')
        check(call_range(f'/api/media/{video["id"]}', 'bob', 'bytes=999999999-')[0] == 416, 'a range past the end gets a 416')
        poster = call('GET', f'/api/media/{video["id"]}?poster=1', 'bob')
        check(poster[0] == 200 and poster[1][:2] == b'\xff\xd8', 'the poster is a JPEG')
        check(call('GET', '/api/media/' + str(video['id']), 'bob')[0] == 200, 'other people can watch it')
        status, data, _ = post('alice', 'two videos', [('a.mp4', 'video/mp4', fixtures['short.mp4']), ('b.mp4', 'video/mp4', fixtures['short.mp4'])])
        check(status == 400 and 'one video' in data.get('message', ''), 'a second video in the same post is refused')
        check(post('alice', 'mixed', [('a.mp4', 'video/mp4', fixtures['short.mp4']), ('p.jpg', 'image/jpeg', JPEG_40x20)])[0] == 200, 'a video and a photo can go together')
        files_before = town_square_files('alice')
        call('DELETE', f'/api/posts/{made["id"]}', 'alice')
        files_after = town_square_files('alice')
        check(files_before is None or len(files_after) == len(files_before) - 2, 'deleting the post removes the video and its poster')
        check(call('GET', f'/api/media/{video["id"]}', 'bob')[0] == 404, 'and the video is gone')
    if 'long.mp4' in fixtures:
        count = len(feed_ids('alice')[1]['posts'])
        status, data, _ = post('alice', 'too long', [('long.mp4', 'video/mp4', fixtures['long.mp4'])])
        check(status == 400 and 'second' in data.get('message', ''), f'a 40 second video is refused with a clear message ({data.get("message") if isinstance(data, dict) else data})')
        check(len(feed_ids('alice')[1]['posts']) == count, 'and nothing is posted')
    if 'clip.webm' in fixtures:
        status, made, _ = post('alice', 'webm', [('clip.webm', 'video/webm', fixtures['clip.webm'])])
        check(status == 200 and made['media'][0]['mime'] == 'video/mp4', 'a WebM video is converted to MP4')
        call('DELETE', f'/api/posts/{made["id"]}', 'alice')
    if 'rotated.mov' in fixtures:
        status, made, _ = post('alice', 'mov', [('IMG_1.MOV', 'video/quicktime', fixtures['rotated.mov'])])
        check(status == 200 and made['media'][0]['height'] > made['media'][0]['width'], 'a QuickTime video flagged "rotate 90" is stored upright')
        call('DELETE', f'/api/posts/{made["id"]}', 'alice')
    count = len(feed_ids('alice')[1]['posts'])
    status, data, _ = post('alice', 'fake video', [('fake.mp4', 'video/mp4', b'not a video at all' * 100)])
    check(status == 400 and 'fake.mp4' in data.get('message', ''), 'a file that only claims to be a video is refused, naming the file')
    check(len(feed_ids('alice')[1]['posts']) == count, 'and nothing is posted')

    section('files dressed up as videos cannot make the server read other files')
    for name, content in (('hls.mp4', b'#EXTM3U\n#EXT-X-VERSION:3\n#EXTINF:5,\nfile:///etc/passwd\n#EXT-X-ENDLIST\n'),
                          ('concat.mp4', b"ffconcat version 1.0\nfile '/etc/passwd'\n"),
                          ('sdp.mov', b'v=0\no=- 0 0 IN IP4 127.0.0.1\ns=x\nc=IN IP4 127.0.0.1\nm=video 5000 RTP/AVP 96\n'),
                          ('page.jpg', b'<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')):
        status, data, _ = post('alice', 'x', [(name, 'video/mp4', content)])
        check(status == 400, f'a {name.split(".")[0]} playlist or script posing as media is refused')

    section('photos and videos in comments')
    status, parent, _ = post('alice', 'comment on this')
    pid = parent['id']
    status, c, _ = call('POST', f'/api/posts/{pid}/comments', 'bob', fields={'body': 'nice'}, files=[('media[]', 'p.jpg', 'image/jpeg', JPEG_40x20)])
    check(status == 200 and len(c['media']) == 1 and c['media'][0]['kind'] == 'image', 'a comment can carry a photo')
    status, only, _ = call('POST', f'/api/posts/{pid}/comments', 'bob', fields={'body': ''}, files=[('media[]', 'p.jpg', 'image/jpeg', JPEG_40x20)])
    check(status == 200 and only['body'] == '', 'a comment may be only a photo')
    check(call('POST', f'/api/posts/{pid}/comments', 'bob', fields={'body': ''}, files=[])[0] == 400, 'a comment with neither text nor media is refused')
    listed = call('GET', f'/api/posts/{pid}/comments', 'alice')[1]
    check(len(listed) == 2 and all(len(x['media']) == 1 for x in listed), 'comments are listed with their media')
    check(call('GET', f'/api/posts/{pid}', 'alice')[1]['media'] == [], "a comment's media does not show up on the post itself")
    check(call('GET', f'/api/media/{c["media"][0]["id"]}', 'alice')[0] == 200, 'the post author can see it')
    mine = town_square_files('bob')
    check(mine is None or len(mine) >= 2, "the file is stored in the commenter's own folder")
    if 'heic' in fixtures:
        status, h, _ = call('POST', f'/api/posts/{pid}/comments', 'bob', fields={'body': 'heic'}, files=[('media[]', 'a.heic', 'image/heic', fixtures['heic'])])
        check(status in (200, 400), 'HEIC in a comment gets the same treatment as in a post')
        if status == 200:
            check(h['media'][0]['mime'] == 'image/jpeg', 'and is converted')
    if 'short.mp4' in fixtures:
        status, v, _ = call('POST', f'/api/posts/{pid}/comments', 'bob', fields={'body': 'video'}, files=[('media[]', 'v.mp4', 'video/mp4', fixtures['short.mp4'])])
        check(status == 200 and v['media'][0]['kind'] == 'video', 'a comment can carry a video')
    before = town_square_files('bob')
    check(call('DELETE', f'/api/comments/{c["id"]}', 'bob')[0] == 200, 'the commenter deletes the comment')
    check(call('GET', f'/api/media/{c["media"][0]["id"]}', 'alice')[0] == 404, "and its photo is gone")
    if before is not None:
        check(len(town_square_files('bob')) == len(before) - 1, "its file was removed from bob's folder")
    before = town_square_files('bob')
    check(call('DELETE', f'/api/posts/{pid}', 'alice')[0] == 200, 'the post is deleted with the remaining comments')
    if before is not None:
        check(len(town_square_files('bob')) < len(before) and len(town_square_files('bob')) == 0, "all of the comments' files are removed too")

    section('limits and status reported to the admin')
    status, data, _ = call('GET', '/api/admin/settings', 'admin')
    check(status == 200 and data['maxImageMb'] == 50 and data['maxVideoSeconds'] == 30 and data['maxVideoMb'] >= 5, 'the defaults are 50 MB photos and 30 second videos')
    check('capabilities' in data and 'heic' in data['capabilities'] and 'video' in data['capabilities'] and 'php' in data['capabilities'], 'the admin page is told what this server can do')
    status, data, _ = call('PUT', '/api/admin/settings', 'admin', {'autoFollowGroups': [], 'maxImagesPerPost': 10, 'maxImageMb': 50, 'maxVideoMb': 2, 'maxVideoSeconds': 30})
    check(status == 400, 'a video limit below the minimum is refused')
    status, data, _ = call('PUT', '/api/admin/settings', 'admin', {'autoFollowGroups': [], 'maxImagesPerPost': 10, 'maxImageMb': 50, 'maxVideoMb': 300, 'maxVideoSeconds': 10})
    check(status == 200 and data['maxVideoSeconds'] == 10, 'the video length can be changed')
    if 'short.mp4' in fixtures:
        # The 4 second clip is within 10 s; a 12 s one is not.
        probe = os.path.join(fixtures['dir'], 'twelve.mp4')
        subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc=duration=12:size=160x90:rate=10', '-pix_fmt', 'yuv420p', probe])
        status, data, _ = post('alice', 'twelve', [('twelve.mp4', 'video/mp4', open(probe, 'rb').read())])
        check(status == 400, 'the new, shorter limit is enforced')
    call('PUT', '/api/admin/settings', 'admin', {'autoFollowGroups': [], 'maxImagesPerPost': 10, 'maxImageMb': 50, 'maxVideoMb': 300, 'maxVideoSeconds': 30})
    import shutil
    shutil.rmtree(fixtures['dir'], ignore_errors=True)


def call_range(path, user, header):
    password = ADMIN_PASSWORD if user == 'admin' else PASSWORD
    request = urllib.request.Request(BASE + path, headers={'OCS-APIREQUEST': 'true', 'Range': header,
                                     'Authorization': 'Basic ' + base64.b64encode(f'{user}:{password}'.encode()).decode()})
    try:
        response = urllib.request.urlopen(request)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, response.read(), response.headers


def main():
    section('logged-out requests are refused with 401, not a server error')
    endpoints = [('GET', '/api/feed'), ('POST', '/api/posts'), ('GET', '/api/posts/1'), ('DELETE', '/api/posts/1'),
                 ('POST', '/api/posts/1/like'), ('DELETE', '/api/posts/1/like'), ('GET', '/api/posts/1/comments'),
                 ('POST', '/api/posts/1/comments'), ('DELETE', '/api/comments/1'), ('GET', '/api/people'),
                 ('GET', '/api/users/alice'), ('GET', '/api/users/alice/posts'), ('GET', '/api/users/alice/followers'),
                 ('GET', '/api/users/alice/following'), ('POST', '/api/users/alice/follow'),
                 ('DELETE', '/api/users/alice/follow'), ('GET', '/api/media/1'), ('GET', '/api/admin/settings'),
                 ('PUT', '/api/admin/settings'), ('POST', '/api/admin/sync'), ('GET', '/api/admin/groups')]
    statuses = {}
    for method, path in endpoints:
        request = urllib.request.Request(BASE + path, method=method, headers={'OCS-APIREQUEST': 'true'},
                                         data=b'{}' if method in ('POST', 'PUT') else None)
        try:
            code = urllib.request.urlopen(request).status
        except urllib.error.HTTPError as error:
            code = error.code
        statuses[(method, path)] = code
    bad = {k: v for k, v in statuses.items() if v not in (401, 403)}
    check(not bad, f'all {len(endpoints)} endpoints answer 401/403 without a login' + (f' (got {bad})' if bad else ''))

    section('basics')
    status, data = feed_ids('alice')
    check(status == 200 and data['posts'] == [] and data['next'] is None, 'a new user has an empty feed')

    status, data, _ = call('GET', '/api/people', 'alice')
    uids = sorted(p['uid'] for p in data) if status == 200 else []
    check({'bob', 'carol', 'dave'} <= set(uids) and 'alice' not in uids, 'people list shows others but not yourself')

    section('posting text')
    status, bob_post, _ = post('bob', 'hello from bob')
    check(status == 200 and bob_post['body'] == 'hello from bob' and bob_post['author']['uid'] == 'bob', 'bob can post text')
    check(bob_post['media'] == [] and bob_post['likeCount'] == 0 and bob_post['canDelete'] is True, 'new post has no images/likes and is deletable by author')
    check(post('bob', '   ')[0] == 400, 'an empty post is rejected')
    check(post('bob', 'x' * 5001)[0] == 400, 'an over-long post is rejected')

    section('following and the chronological feed')
    check(feed_ids('alice')[1]['posts'] == [], "alice sees nothing before following bob")
    check(call('POST', '/api/users/bob/follow', 'alice')[0] == 200, 'alice follows bob (no approval needed)')
    check(call('POST', '/api/users/bob/follow', 'alice')[0] == 200, 'following twice is harmless')
    check(call('POST', '/api/users/alice/follow', 'alice')[0] == 400, 'you cannot follow yourself')
    check(call('POST', '/api/users/nobody-here/follow', 'alice')[0] == 404, 'following an unknown user gives 404')

    post('carol', 'carol is not followed by alice')
    _, data = feed_ids('alice')
    texts = [p['body'] for p in data['posts']]
    check(texts == ['hello from bob'], "alice's feed holds bob's post and not carol's")

    post('alice', 'alice talking to herself')
    _, data = feed_ids('alice')
    check([p['body'] for p in data['posts']] == ['alice talking to herself', 'hello from bob'], 'own posts appear, newest first')

    ids = [post('bob', f'bulk {i}')[1]['id'] for i in range(25)]
    seen, before = [], None
    for _ in range(10):
        _, data = feed_ids('alice', limit=10, **({'before': before} if before else {}))
        seen += [p['id'] for p in data['posts']]
        before = data['next']
        if before is None:
            break
    check(seen == sorted(seen, reverse=True) and len(seen) == len(set(seen)), 'paging is strictly newest-first with no duplicates')
    check(set(ids) <= set(seen) and len(seen) == 25 + 2, 'paging reaches every followed post')

    status, profile, _ = call('GET', '/api/users/bob', 'alice')
    check(status == 200 and profile['following'] is True and profile['followerCount'] == 1 and profile['postCount'] == 26, 'profile shows follow state and counts')
    status, data, _ = call('GET', '/api/users/bob/posts', 'carol')
    check(status == 200 and len(data['posts']) == 20 and data['next'] is not None, "anyone can read a person's profile posts, paged")

    check(call('DELETE', '/api/users/bob/follow', 'alice')[0] == 200, 'alice unfollows bob')
    check(feed_ids('alice')[1]['posts'][0]['body'] == 'alice talking to herself' and len(feed_ids('alice')[1]['posts']) == 1, "unfollowing removes bob's posts from the feed")
    call('POST', '/api/users/bob/follow', 'alice')

    section('likes')
    pid = bob_post['id']
    status, data, _ = call('POST', f'/api/posts/{pid}/like', 'alice')
    check(status == 200 and data == {'likeCount': 1, 'likedByMe': True}, 'alice likes bob\'s post')
    status, data, _ = call('POST', f'/api/posts/{pid}/like', 'alice')
    check(status == 200 and data['likeCount'] == 1, 'liking twice does not double count')
    call('POST', f'/api/posts/{pid}/like', 'carol')
    shown = call('GET', f'/api/posts/{pid}', 'alice')[1]
    check(shown['likeCount'] == 2 and shown['likedByMe'] is True, 'post shows like count and my own like')
    status, data, _ = call('DELETE', f'/api/posts/{pid}/like', 'alice')
    check(status == 200 and data == {'likeCount': 1, 'likedByMe': False}, 'unliking works')
    check(call('POST', '/api/posts/999999/like', 'alice')[0] == 404, 'liking a missing post gives 404')

    section('comments (open to everyone, no mutual-follow rule)')
    status, c1, _ = call('POST', f'/api/posts/{pid}/comments', 'carol', {'body': 'carol is not connected to bob, still can comment'})
    check(status == 200 and c1['author']['uid'] == 'carol', 'a user who does not follow the author can comment')
    status, c2, _ = call('POST', f'/api/posts/{pid}/comments', 'alice', {'body': 'second'})
    status, thread, _ = call('GET', f'/api/posts/{pid}/comments', 'alice')
    check(status == 200 and [c['body'] for c in thread][-1] == 'second' and len(thread) == 2, 'comments are listed oldest first')
    check(call('GET', f'/api/posts/{pid}', 'alice')[1]['commentCount'] == 2, 'post shows its comment count')
    check(call('POST', f'/api/posts/{pid}/comments', 'alice', {'body': '  '})[0] == 400, 'an empty comment is rejected')
    check(call('POST', f'/api/posts/{pid}/comments', 'alice', {'body': 'y' * 2001})[0] == 400, 'an over-long comment is rejected')
    check(call('DELETE', f'/api/comments/{c1["id"]}', 'dave')[0] == 403, 'an unrelated user cannot delete a comment')
    check(call('DELETE', f'/api/comments/{c2["id"]}', 'alice')[0] == 200, 'the comment author can delete it')
    check(call('DELETE', f'/api/comments/{c1["id"]}', 'bob')[0] == 200, 'the post author can delete comments on their post')

    section('images')
    status, with_images, _ = post('alice', 'two pictures', [('a.jpg', 'image/jpeg', JPEG_40x20), ('b.png', 'image/png', png(16, 8))])
    check(status == 200 and len(with_images['media']) == 2, 'a post can carry several images')
    check([(i['width'], i['height']) for i in with_images['media']] == [(40, 20), (16, 8)], 'image dimensions are recorded')

    status, only_image, _ = post('alice', '', [('c.gif', 'image/gif', GIF_1x1)])
    check(status == 200 and only_image['body'] == '' and len(only_image['media']) == 1, 'an image-only post (no text) is allowed')

    image_id = with_images['media'][0]['id']
    status, content, headers = call('GET', f'/api/media/{image_id}', 'bob')
    check(status == 200 and headers.get_content_type() == 'image/jpeg' and isinstance(content, bytes), "another user can load alice's image")
    check(headers.get('X-Content-Type-Options') == 'nosniff', 'images are served with nosniff')
    status, small, headers = call('GET', f'/api/media/{image_id}?w=16', 'bob')
    check(status == 200 and headers.get_content_type().startswith('image/'), 'a resized preview can be requested')
    check(call('GET', '/api/media/999999', 'bob')[0] == 404, 'a missing image gives 404')

    status, body, _ = post('alice', 'svg', [('x.svg', 'image/svg+xml', b'<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])
    check(status == 400, 'SVG uploads are refused (script risk)')
    status, body, _ = post('alice', 'fake', [('fake.png', 'image/png', b'this is not an image at all')])
    check(status == 400, 'a text file renamed to .png is refused')
    status, body, _ = post('alice', 'too many', [(f'{i}.png', 'image/png', png()) for i in range(11)])
    check(status == 400, 'more than the allowed number of images is refused')
    check(feed_ids('alice')[1]['posts'][0]['id'] == only_image['id'], 'refused posts leave nothing behind in the feed')

    section('image privacy: metadata is stripped')
    exif_jpeg = jpeg_with_exif(6)
    check(SECRET in exif_jpeg, '(test fixture really contains the secret)')
    status, exif_post, _ = post('alice', 'rotated phone photo', [('phone.jpg', 'image/jpeg', exif_jpeg)])
    check(status == 200, 'a JPEG with EXIF data is accepted')
    stored = call('GET', f'/api/media/{exif_post["media"][0]["id"]}', 'bob')[1]
    check(isinstance(stored, bytes) and SECRET not in stored and b'Exif' not in stored, 'the stored image no longer contains the EXIF block')
    check((exif_post['media'][0]['width'], exif_post['media'][0]['height']) == (20, 40), 'the EXIF rotation was applied before stripping (40x20 -> 20x40)')

    section('oversized images are refused before they are decoded')
    last_id = feed_ids('alice')[1]['posts'][0]['id']
    status, body, _ = post('alice', 'bomb', [('big.jpg', 'image/jpeg', jpeg_header_only(12000, 12000))])
    check(status == 400 and 'megapixels' in body.get('message', ''), '12000 x 12000 (144 megapixels) is refused with a clear message')
    status, body, _ = post('alice', 'bomb', [('wide.jpg', 'image/jpeg', jpeg_header_only(30000, 10))])
    check(status == 400, 'a side longer than 20000 pixels is refused even when the pixel count is small')
    status, body, _ = post('alice', 'bomb', [('big.png', 'image/png', png(8, 8)[:16] + struct.pack('>II', 12000, 12000) + png(8, 8)[24:])])
    check(status == 400, 'the limit applies to PNG as well')
    check(feed_ids('alice')[1]['posts'][0]['id'] == last_id, 'refused images leave nothing behind')

    section('files that lie about their size are refused')
    last_id = feed_ids('alice')[1]['posts'][0]['id']
    status, body, _ = post('alice', 'lie', [('l.gif', 'image/gif', gif_lying((1, 1), (14000, 14000)))])
    check(status == 400 and 'megapixels' in body.get('message', ''), 'GIF: screen says 1 x 1, the frame says 14000 x 14000 (browsers draw the frame)')
    status, body, _ = post('alice', 'lie', [('l.gif', 'image/gif', gif_lying((1, 1), (1, 1), frame_at=(19999, 19999)))])
    check(status == 400, 'GIF: a tiny frame placed far outside a tiny screen is refused (the picture grows to fit it)')
    status, body, _ = post('alice', 'lie', [('l.gif', 'image/gif', gif_lying((100, 100), (100, 100)))])
    check(status == 200, 'GIF: an honest small file is still accepted')
    status, body, _ = post('alice', 'lie', [('l.webp', 'image/webp', webp_lying((100, 100), (16384, 16384)))])
    check(status == 400, 'WebP: canvas says 100 x 100, the picture data says 16384 x 16384')
    status, body, _ = post('alice', 'lie', [('l.webp', 'image/webp', webp_lying((16384, 16384), (100, 100)))])
    check(status == 400, 'WebP: canvas says 16384 x 16384, the picture data says 100 x 100')
    status, body, _ = post('alice', 'lie', [('l.jpg', 'image/jpeg', jpeg_two_frame_headers((100, 100), (12000, 12000)))])
    check(status == 400, 'JPEG: a small frame header followed by a huge one')
    status, body, _ = post('alice', 'lie', [('l.jpg', 'image/jpeg', jpeg_two_frame_headers((12000, 12000), (100, 100)))])
    check(status == 400, 'JPEG: a huge frame header followed by a small one')
    ok_ids = [x['id'] for x in feed_ids('alice')[1]['posts']]
    check(len([i for i in ok_ids if i > last_id]) == 1, 'only the honest GIF produced a post; the lies left nothing behind')

    section('metadata is stripped from every format, picture data untouched')
    META_SECRET = b'lat=-36.85 lon=174.76 owner=alice'

    def stored(image):
        return call('GET', f'/api/media/{image["id"]}', 'bob')[1]

    original = png_with_metadata(META_SECRET)
    status, p, _ = post('alice', 'png', [('m.png', 'image/png', original)])
    check(status == 200, 'a PNG with text and EXIF chunks is accepted')
    cleaned = stored(p['media'][0])
    check(isinstance(cleaned, bytes) and META_SECRET not in cleaned, 'PNG: text, EXIF and trailing data are gone')
    check(cleaned.startswith(b'\x89PNG') and b'IDAT' in cleaned and cleaned.endswith(b'IEND' + struct.pack('>I', zlib.crc32(b'IEND') & 0xFFFFFFFF)), 'PNG: still a complete PNG')
    check(b'tEXt' not in cleaned and b'eXIf' not in cleaned and b'tIME' not in cleaned, 'PNG: metadata chunk types are removed')
    check(zlib.decompress(cleaned[cleaned.index(b'IDAT') + 4:cleaned.index(b'IDAT') + 4 + struct.unpack('>I', cleaned[cleaned.index(b'IDAT') - 4:cleaned.index(b'IDAT')])[0]]) == zlib.decompress(original[original.index(b'IDAT') + 4:original.index(b'IDAT') + 4 + struct.unpack('>I', original[original.index(b'IDAT') - 4:original.index(b'IDAT')])[0]]), 'PNG: picture data is byte for byte identical')

    original = webp_with_metadata(META_SECRET)
    status, p, _ = post('alice', 'webp', [('m.webp', 'image/webp', original)])
    check(status == 200, 'a WebP with EXIF and XMP is accepted')
    cleaned = stored(p['media'][0])
    check(isinstance(cleaned, bytes) and META_SECRET not in cleaned and b'EXIF' not in cleaned and b'XMP ' not in cleaned, 'WebP: EXIF and XMP are gone')
    check(cleaned.startswith(b'RIFF') and cleaned[8:12] == b'WEBP' and b'VP8L' in cleaned, 'WebP: still a WebP with its picture')
    check(struct.unpack('<I', cleaned[4:8])[0] == len(cleaned) - 8, 'WebP: the container size is correct')
    check(cleaned[20] & 0x0C == 0, 'WebP: the "has EXIF / has XMP" flags are cleared')

    original = gif_with_metadata(META_SECRET)
    status, p, _ = post('alice', 'gif', [('m.gif', 'image/gif', original)])
    check(status == 200, 'a GIF with a comment and XMP block is accepted')
    cleaned = stored(p['media'][0])
    check(isinstance(cleaned, bytes) and META_SECRET not in cleaned and b'XMP Data' not in cleaned, 'GIF: comment and XMP are gone')
    check(cleaned.startswith(b'GIF89a') and cleaned.endswith(b'\x3B') and b'NETSCAPE2.0' in cleaned and b'\x21\xF9\x04' in cleaned, 'GIF: still a GIF and the looping and timing blocks are kept')

    last_id = feed_ids('alice')[1]['posts'][0]['id']
    status, body, _ = post('alice', 'cut off', [('cut.png', 'image/png', png(8, 8)[:60])])
    check(status == 400 and 'damaged' in body.get('message', ''), 'a truncated PNG is refused instead of stored with its metadata')
    status, body, _ = post('alice', 'no pixels', [('empty.jpg', 'image/jpeg', jpeg_header_only(100, 100))])
    check(status == 400 and 'damaged' in body.get('message', ''), 'a JPEG that cannot be re-encoded is refused (it used to be stored as it was, EXIF included)')
    check(feed_ids('alice')[1]['posts'][0]['id'] == last_id, 'refused images leave nothing behind')

    section('notification preferences')
    check(call('GET', '/api/preferences', 'bob')[1] == {'notifyPosts': True, 'notifyComments': True}, 'both notifications are on by default')
    status, data, _ = call('PUT', '/api/preferences', 'bob', {'notifyPosts': False})
    check(status == 200 and data == {'notifyPosts': False, 'notifyComments': True}, 'one can be switched off without touching the other')
    check(call('GET', '/api/preferences', 'bob')[1]['notifyPosts'] is False, 'the choice is remembered')
    check(call('GET', '/api/preferences', 'alice')[1]['notifyPosts'] is True, "and is private to bob")
    call('PUT', '/api/preferences', 'bob', {'notifyPosts': True, 'notifyComments': False})
    check(call('GET', '/api/preferences', 'bob')[1] == {'notifyPosts': True, 'notifyComments': False}, 'both can be set at once')
    call('PUT', '/api/preferences', 'bob', {'notifyComments': True})
    check(call('GET', '/api/preferences', 'nobody-logged-in')[0] == 401, 'preferences need a login')

    section('what is new (unread counts and the last-read position)')
    status, fresh, _ = call('GET', '/api/unread', 'carol')
    check(status == 200 and fresh['posts'] == 0 and fresh['comments'] == 0, "someone's first visit counts everything that exists as already read")
    check(call('POST', '/api/users/alice/follow', 'bob')[0] == 200, 'bob follows alice')
    latest = call('GET', '/api/unread', 'bob')[1]
    call('POST', '/api/unread/read', 'bob', {'posts': latest['latestPostId'], 'comments': latest['latestCommentId']})
    check(call('GET', '/api/unread', 'bob')[1]['posts'] == 0, 'after reading, nothing is new')
    first = post('alice', 'unread probe one')[1]
    second = post('alice', 'unread probe two')[1]
    bob_state = call('GET', '/api/unread', 'bob')[1]
    check(bob_state['posts'] == 2, "bob sees two new posts from someone he follows")
    check(call('GET', '/api/unread', 'alice')[1]['posts'] == 0, "a person's own posts are never new to them")
    call('POST', '/api/unread/read', 'bob', {'posts': first['id']})
    check(call('GET', '/api/unread', 'bob')[1]['posts'] == 1, 'reading up to a post leaves only the newer ones as new')
    call('POST', '/api/unread/read', 'bob', {'posts': 1})
    check(call('GET', '/api/unread', 'bob')[1]['seenPostId'] == first['id'], 'the read position never moves backwards')
    call('POST', '/api/unread/read', 'bob', {'posts': 999999999})
    check(call('GET', '/api/unread', 'bob')[1]['posts'] == 0, 'a position beyond the newest post is capped, not trusted')
    check(call('GET', '/api/unread', 'alice')[1]['comments'] == 0, 'no new comments yet')
    check(call('POST', f'/api/posts/{second["id"]}/comments', 'bob', {'body': 'unread probe comment'})[0] == 200, 'bob comments')
    check(call('POST', f'/api/posts/{second["id"]}/comments', 'alice', {'body': 'my own reply'})[0] == 200, 'alice replies to her own post')
    check(call('GET', '/api/unread', 'alice')[1]['comments'] == 1, "alice sees one new comment (her own reply does not count)")
    mine = {x['id']: x for x in call('GET', '/api/users/alice/posts', 'alice')[1]['posts']}
    check(mine[second['id']]['newComments'] == 1 and mine[first['id']]['newComments'] == 0, 'the post that got the comment says so')
    check(call('GET', f'/api/users/alice/posts', 'bob')[1]['posts'][0]['newComments'] == 0, "other people are not told about alice's unread comments")
    call('POST', '/api/unread/read', 'alice', {'comments': call('GET', '/api/unread', 'alice')[1]['latestCommentId']})
    check(call('GET', '/api/unread', 'alice')[1]['comments'] == 0, 'reading them clears the count')
    for p_ in (first, second):
        call('DELETE', f'/api/posts/{p_["id"]}', 'alice')
    check(call('GET', '/api/unread', 'alice')[0] == 200, 'counts still work after posts are deleted')

    section('installable web app')
    import urllib.request as ur
    try:
        raw = ur.urlopen(BASE + '/manifest.webmanifest')
        manifest, kind = json.loads(raw.read()), raw.headers.get('Content-Type', '')
    except urllib.error.HTTPError as error:
        manifest, kind = {}, str(error.code)
    check('manifest' in kind and manifest.get('display') == 'standalone', 'the manifest can be fetched without signing in (browsers do not send cookies for it)')
    check(manifest.get('start_url', '').rstrip('/').endswith('/apps/townsquare') and manifest.get('scope') == manifest.get('start_url'), 'it starts the app at its own address')
    sizes = {(i['sizes'], i['purpose']) for i in manifest.get('icons', [])}
    check(sizes >= {('192x192', 'any'), ('512x512', 'any'), ('512x512', 'maskable')}, 'it offers 192, 512 and maskable icons')
    icon_ok = True
    for icon in manifest.get('icons', []):
        try:
            icon_ok &= ur.urlopen(icon['src']).headers.get('Content-Type') == 'image/png'
        except Exception:
            icon_ok = False
    check(icon_ok and manifest.get('icons'), 'every icon can be fetched without signing in')

    section('dashboard widget')
    root = BASE.split('/index.php')[0]

    def widget(user, extra=''):
        headers = {'OCS-APIREQUEST': 'true', 'Accept': 'application/json', 'Authorization': auth(user)}
        reply = ur.urlopen(ur.Request(f'{root}/ocs/v2.php/apps/dashboard/api/v2/widget-items?widgets[]=townsquare{extra}', headers=headers))
        return json.loads(reply.read())['ocs']['data'].get('townsquare', {})

    headers = {'OCS-APIREQUEST': 'true', 'Accept': 'application/json', 'Authorization': auth('bob')}
    listed = json.loads(ur.urlopen(ur.Request(f'{root}/ocs/v2.php/apps/dashboard/api/v1/widgets', headers=headers)).read())['ocs']['data']
    check('townsquare' in listed and listed['townsquare']['title'] == 'Town Square', 'Town Square is offered as a dashboard widget')
    check(len(listed['townsquare'].get('buttons', [])) == 2 and listed['townsquare']['reload_interval'] == 120, 'it has its buttons and refreshes itself')
    call('POST', '/api/users/alice/follow', 'bob')
    first = post('alice', 'widget probe <script>alert(1)</script>\n\nsecond line')[1]
    shown = widget('bob')
    item = shown['items'][0] if shown.get('items') else {}
    check(item.get('title', '').startswith('● ') and item['title'][2:].lower() == 'alice' and 'widget probe' in item.get('subtitle', ''), "bob's widget shows alice's new post, marked as new")
    check('\n' not in item.get('subtitle', '') and item.get('link', '').endswith(f'#/post/{first["id"]}'), 'on one line, linking straight to the post')
    check(item.get('sinceId') == str(first['id']), 'with the id a later page continues from')
    check(not any('widget probe' in i['subtitle'] for i in widget('dave').get('items', [])), "someone who does not follow alice does not see her post")
    mine = widget('alice')['items'][0]
    check(mine['title'].lower() == 'alice', "the author's own post is shown without the new marker")
    older = widget('bob', f'&sinceIds[townsquare]={first["id"]}').get('items', [])
    check(all(int(i['sinceId']) < first['id'] for i in older) and not any('widget probe' in i['subtitle'] for i in older), 'asking for more continues after the last item')
    call('DELETE', f'/api/posts/{first["id"]}', 'alice')

    media_checks()

    section('deleting posts and their files')
    before_files = town_square_files('alice')
    check(call('DELETE', f'/api/posts/{with_images["id"]}', 'bob')[0] == 403, "other users cannot delete alice's post")
    check(call('DELETE', f'/api/posts/{with_images["id"]}', 'alice')[0] == 200, 'alice can delete her post')
    check(call('GET', f'/api/posts/{with_images["id"]}', 'alice')[0] == 404, 'the deleted post is gone')
    check(call('GET', f'/api/media/{image_id}', 'bob')[0] == 404, 'its images are gone too')
    if before_files is not None:
        after_files = town_square_files('alice')
        check(len(after_files) == len(before_files) - 2, "its image files were removed from alice's Files folder")
    check(call('DELETE', f'/api/posts/{pid}', 'admin')[0] == 200, 'an admin can delete any post')

    section('admin settings and group auto-follow')
    check(call('GET', '/api/admin/settings', 'alice')[0] == 403, 'normal users cannot read admin settings')
    check(call('PUT', '/api/admin/settings', 'alice', {'autoFollowGroups': [], 'maxImagesPerPost': 10, 'maxImageMb': 50})[0] == 403, 'normal users cannot change admin settings')
    status, data, _ = call('PUT', '/api/admin/settings', 'admin', {'autoFollowGroups': ['no-such-group'], 'maxImagesPerPost': 10, 'maxImageMb': 50})
    check(status == 400, 'an unknown group is rejected')
    status, data, _ = call('PUT', '/api/admin/settings', 'admin', {'autoFollowGroups': [], 'maxImagesPerPost': 0, 'maxImageMb': 50})
    check(status == 400, 'out-of-range limits are rejected')

    if OCC:
        # Start from "no auto-follow groups" so a setting left by an earlier run cannot
        # make the join listener sync members before the explicit save below.
        call('PUT', '/api/admin/settings', 'admin', {'autoFollowGroups': [], 'maxImagesPerPost': 10, 'maxImageMb': 50})
        occ('group:add', 'family')
        occ('group:adduser', 'family', 'carol')
        occ('group:adduser', 'family', 'dave')
        status, data, _ = call('PUT', '/api/admin/settings', 'admin', {'autoFollowGroups': ['family'], 'maxImagesPerPost': 10, 'maxImageMb': 50})
        check(status == 200 and data['autoFollowGroups'] == ['family'] and data['followsCreated'] == 2, 'saving the group list follows everyone in it straight away')
        carol = {p['uid']: p for p in call('GET', '/api/people', 'carol')[1]}
        check(carol['dave']['following'] and carol['dave']['followsYou'], 'group members follow each other both ways')
        check(not carol['bob']['following'], 'people outside the group are not affected')

        check(call('DELETE', '/api/users/dave/follow', 'carol')[0] == 200, 'carol opts out of following dave')
        call('POST', '/api/admin/sync', 'admin')
        carol = {p['uid']: p for p in call('GET', '/api/people', 'carol')[1]}
        check(not carol['dave']['following'], 'a later sync does not re-add a follow the user removed')
        check(call('POST', '/api/users/dave/follow', 'carol')[0] == 200 and {p['uid']: p for p in call('GET', '/api/people', 'carol')[1]}['dave']['following'], 'carol can follow dave again')

        occ('group:adduser', 'family', 'bob')
        bob = {p['uid']: p for p in call('GET', '/api/people', 'bob')[1]}
        check(bob['carol']['following'] and bob['dave']['following'] and bob['carol']['followsYou'], 'a user added to the group later is connected automatically')

        section('following whole groups')
        groups = {g['id']: g for g in call('GET', '/api/groups', 'carol')[1]}
        check(groups.get('family', {}).get('following') is True and groups['family']['auto'] is True and groups['family']['members'] == 3, "carol's groups list shows family, followed, set up by the admin")
        check('family' not in {g['id'] for g in call('GET', '/api/groups', 'alice')[1]}, "other people's groups are not listed")
        check(call('PUT', '/api/groups/follow', 'alice', {'group': 'family', 'follow': True})[0] == 404, 'a group you are not in cannot be followed (and its existence is not revealed)')
        check(call('PUT', '/api/groups/follow', 'carol', {'group': 'no-such-group', 'follow': True})[0] == 404, 'an unknown group gives the same answer')

        def following(user):
            return {p['uid'] for p in call('GET', '/api/people', user)[1] if p['following']}

        call('POST', '/api/users/alice/follow', 'carol')
        status, data, _ = call('PUT', '/api/groups/follow', 'carol', {'group': 'family', 'follow': False})
        check(status == 200 and not {g['id']: g for g in data}['family']['following'], 'carol stops following the family group')
        check(following('carol') == {'alice'}, 'she no longer follows its members, but still follows alice, whom she followed by hand')
        check('carol' in following('bob') and 'carol' in following('dave'), 'the others still follow her')

        occ('user:add', '--password-from-env', '--display-name=erin', 'erin')
        occ('group:adduser', 'family', 'erin')
        check('erin' in following('dave') and 'erin' in following('bob'), 'someone who joins the group is followed by those who follow it')
        check('erin' not in following('carol'), 'but not by carol, who opted out')
        check({'bob', 'carol', 'dave'} <= following('erin'), 'and they follow the others (the admin set this group up for that)')
        call('POST', '/api/admin/sync', 'admin')
        check('bob' not in following('carol'), 'a later admin sync does not undo carol\'s choice')

        call('PUT', '/api/groups/follow', 'carol', {'group': 'family', 'follow': True})
        check({'alice', 'bob', 'dave', 'erin'} <= following('carol'), 'following the group again follows everyone in it, including people she had unfollowed')

        occ('group:add', 'club')
        occ('group:adduser', 'club', 'bob')
        check(call('PUT', '/api/groups/follow', 'carol', {'group': 'club', 'follow': True})[0] == 404, 'carol cannot follow a group before she is in it')
        occ('group:adduser', 'club', 'carol')
        occ('user:add', '--password-from-env', '--display-name=zed', 'zed')
        occ('group:adduser', 'club', 'zed')
        check('zed' not in following('carol'), 'joining an ordinary group follows nobody until you choose to follow the group')
        call('PUT', '/api/groups/follow', 'carol', {'group': 'club', 'follow': True})
        check('zed' in following('carol'), 'following an ordinary group follows its members')
        occ('user:add', '--password-from-env', '--display-name=yara', 'yara')
        occ('group:adduser', 'club', 'yara')
        check('yara' in following('carol'), 'and whoever joins it later')
        call('PUT', '/api/groups/follow', 'carol', {'group': 'club', 'follow': False})
        check('zed' not in following('carol') and 'yara' not in following('carol'), 'unfollowing it removes the people she only followed through it')
        check({'alice', 'bob', 'erin'} <= following('carol'), 'but not people she follows by hand or through another group (bob is in both)')
        for gone in ('erin', 'zed', 'yara'):
            occ('user:delete', gone)
        occ('group:delete', 'club')
        check('club' not in {g['id'] for g in call('GET', '/api/groups', 'carol')[1]}, 'a deleted group disappears from the list')

        section('deleting a user cleans up after them')
        dave_post = post('dave', 'dave was here')[1]
        call('POST', f'/api/posts/{dave_post["id"]}/like', 'carol')
        occ('user:delete', 'dave')
        check(call('GET', f'/api/posts/{dave_post["id"]}', 'carol')[0] == 404, "a deleted user's posts are removed")
        check('dave' not in {p['uid'] for p in call('GET', '/api/people', 'carol')[1]}, 'a deleted user disappears from the people list')
    else:
        print('\n(TS_OCC not set: skipping the group auto-follow and user deletion checks)')

    section('leftovers of a deleted account are hidden and can be cleaned up')
    sqlite_path = os.environ.get('TS_SQLITE')
    if OCC and sqlite_path:
        import sqlite3
        db = sqlite3.connect(sqlite_path)
        now = int(time.time())
        # Plant what an interrupted account deletion would leave: a post, a comment and a follow
        # from an account that does not exist.
        own = post('alice', 'alice post that ghost commented on')[1]
        db.execute("INSERT INTO oc_townsquare_posts (user_id, body, created_at) VALUES ('ghost', 'post from a deleted account', ?)", (now,))
        ghost_post = db.execute("SELECT max(id) FROM oc_townsquare_posts").fetchone()[0]
        db.execute("INSERT INTO oc_townsquare_comments (post_id, user_id, body, created_at) VALUES (?, 'ghost', 'comment from a deleted account', ?)", (own['id'], now))
        db.execute("INSERT INTO oc_townsquare_follows (follower_id, followee_id, source, hidden, created_at) VALUES ('alice', 'ghost', 0, 0, ?)", (now,))
        db.commit()

        bodies = [x['body'] for x in feed_ids('alice')[1]['posts']]
        check('post from a deleted account' not in bodies, "a followed account's leftover post does not show in the feed")
        check(call('GET', f'/api/posts/{ghost_post}', 'alice')[0] == 404, 'the leftover post cannot be opened directly')
        check('comment from a deleted account' not in [c['body'] for c in call('GET', f'/api/posts/{own["id"]}/comments', 'alice')[1]], 'leftover comments are hidden')

        def rows():
            return sum(db.execute(f"SELECT count(*) FROM oc_townsquare_{t} WHERE {c} = 'ghost'").fetchone()[0]
                       for t, c in [('posts', 'user_id'), ('comments', 'user_id'), ('follows', 'followee_id')])

        dry = occ('townsquare:cleanup-orphans')
        check(dry.returncode == 0 and 'ghost' in dry.stdout and 'alice' not in dry.stdout.split('ghost')[0].split('exist:')[-1], 'the command lists the missing account (and only that one)')
        check(rows() == 3, 'without --force nothing is deleted')
        done = occ('townsquare:cleanup-orphans', '--force')
        check(done.returncode == 0 and 'Removed content of ghost' in done.stdout, 'with --force the content is removed')
        check(rows() == 0, 'the posts, comments and follows of the missing account are gone from the database')
        again = occ('townsquare:cleanup-orphans')
        check('Nothing to clean up' in again.stdout, 'a second run finds nothing')
        db.close()
    else:
        print('(TS_SQLITE not set: skipping the leftover-content checks)')

    print(f'\n{passed} checks passed, {len(failed)} failed')
    for message in failed:
        print(f'  FAILED: {message}')
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
