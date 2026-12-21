# Security

## Capabilities

Registered with orchestra-core (see its `docs/capabilities.md`).

| Capability | Granted to | Used for |
|-----------|------------|----------|
| `orchestra_library_piece_read` | members, conductors, organizers, librarians | library page |
| `orchestra_library_piece_edit` | conductors, organizers, librarians | creating, editing and archiving pieces and parts; maintaining the instruments |
| `orchestra_library_piece_delete` | administrators | deleting pieces |
| `orchestra_library_sheet_music_download` | members, conductors, organizers, librarians | downloads |
| `orchestra_library_sheet_music_manage` | conductors, organizers, librarians | uploading, replacing and deleting files |

The post type maps WordPress's post capabilities onto these, so `current_user_can('edit_post', $pieceId)`
works as usual.

## File Storage

Files are never stored in the media library, because attachment URLs are public.

- Directory: `ORCHESTRA_LIBRARY_STORAGE_DIR` if defined in `wp-config.php`, otherwise
  `wp-content/uploads/orchestra-library-<random>/`.
- File names are UUIDs without extension, so they cannot be guessed or executed.
- The directory contains `.htaccess` (`Require all denied`) and an empty `index.php`.

**nginx ignores `.htaccess`.** On nginx, either define `ORCHESTRA_LIBRARY_STORAGE_DIR` outside the
web root (recommended):

```php
define('ORCHESTRA_LIBRARY_STORAGE_DIR', '/var/www/orchestra-private/sheet-music');
```

or deny the directory in the server configuration:

```nginx
location ~ ^/wp-content/uploads/orchestra-library- {
    deny all;
}
```

Changing the directory later requires moving the existing files.

Since orchestra-core 0.13, the directory is checked: **Tools → Site Health** reports a critical
issue, and administrators see a notice in wp-admin, if a test file in it can be downloaded (see
orchestra-core's `docs/persistence.md`).

## Uploads

- Only users with `orchestra_library_sheet_music_manage`, on the piece edit screen, with a valid nonce.
- The type is detected from the content (`wp_check_filetype_and_ext()`); only allowed types are
  accepted (see `orchestra_library_allowed_file_types` in [api.md](api.md)).
  Piece files may also be ZIP and MIDI (since 0.11); a ZIP is stored and downloaded as it is,
  never unpacked on the server.
- The original name is sanitized with `sanitize_file_name()`.

## Downloads

Downloads go through `wp-admin/admin-post.php?action=orchestra_library_download&file=<id>` and
`…?action=orchestra_library_download_bundle&parts=<ids>&name=<name>`.

- Logged-out users are redirected to the Orchestra login page (`LoginPageRedirect::requireLogin()`
  of orchestra-core) and come back to the download after logging in.
- The user needs `orchestra_library_sheet_music_download` and must be allowed to read the piece,
  so sheet music of draft pieces is only available to those who edit pieces.
- Unknown files and missing permissions both answer 404, so file IDs cannot be probed.
- Responses are sent with `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`
  as attachments.
- Downloads change nothing and therefore use no nonce.
- Files are sent in chunks of 1 MB (since 0.17.1). Sending stops when the client has left, and at
  the latest after 10 minutes: PHP's `max_execution_time` does not count the time spent waiting for
  a slow client, so a download could otherwise keep a PHP process busy without limit. A download
  cut off this way is incomplete (shorter than its `Content-Length`), and the browser reports it.
- A bundle is a temporary zip in WordPress's temporary directory (`get_temp_dir()`), named
  `orchestra-library-…`. The files are stored uncompressed, since sheet music is compressed
  already. The zip is deleted after the download; zips that a killed request left behind are
  deleted when the next bundle is created, once they are older than an hour (only files directly
  in that directory, never folders).

## Privacy

See also the [GDPR documentation of orchestra-core](https://github.com/TheRacoonOfDeath/orchestra-core/blob/main/docs/gdpr.md).

- The library stores no personal data of members: downloads are not logged, and files do not keep
  who uploaded them (since 0.10). The only reference to a person is the WordPress author of a
  piece, which is removed when the account is deleted, so the library needs no personal data
  exporter or eraser.
- File names and display names are shown to every member and are part of the download. They
  should not contain names of people.
- **Settings → Privacy** suggests a short text for the privacy policy.
