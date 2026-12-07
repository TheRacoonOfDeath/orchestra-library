# Data Model

The business model is described in orchestra-core's `docs/domain-model.md`.
This document describes how orchestra-library stores it.

## Pieces

Custom post type `orchestra_piece` (not public, no REST API, classic editor).

| Field | Storage |
|-------|---------|
| Title | `post_title` |
| Description | `post_content` |
| Composer | post meta `orchestra_library_composer` |
| Duration (since 0.13) | post meta `orchestra_library_duration`: whole seconds, absent when not known; entered as minutes (at most 999) and seconds (0 to 59) |
| Archived | post meta `orchestra_library_archived` = `1`, absent when not archived |
| Status | `post_status`; only `publish` pieces are visible to members |

## Parts

Table `{prefix}orchestra_library_parts`

| Column | Type | Notes |
|--------|------|-------|
| `id` | bigint unsigned | primary key |
| `piece_id` | bigint unsigned | ID of the piece post |
| `name` | varchar(191) | the label of the voice (see below); unique per piece, case-insensitive |
| `description` | text | no longer edited (removed from the piece editor in 0.4.5); stored descriptions are kept, new parts have none |
| `position` | int | display order within the piece |
| `instrument_id` | int unsigned | ID of the instrument (see below); `0` for none |
| `solo` | tinyint(1) | `1` for a solo |
| `number` | tinyint unsigned | `0` for none, otherwise 1 to 20 |
| `note` | varchar(191) | optional free text |

### Voices

Since 0.5, a part is a voice built from an instrument, "Solo", a number and a free text. Every
voice needs an instrument or a free text. Its label, e.g. `Solo Gitarre 1 (tief)`, leaves out the
empty parts (`Gitarre`, `Solo Bass`, `Gitarre 2`); without an instrument, the free text alone is
the label. The label is stored in `name`, so other plugins and the uniqueness check only use the
name. Renaming an instrument renames the labels of its voices.

The migration to schema version 2 converted the free-text names of earlier versions: names such
as `Gitarre 1` or `Solo Bass 2 (tief)` got their instrument, solo and number; all others have no
instrument and keep their name as free text, so their label does not change.

## Instruments

The option `orchestra_library_instruments` holds the instruments as
`ID => ['name' => …, 'short' => …]` (up to 0.10 `ID => name`). They are listed alphabetically.
Until a conductor saves them, the defaults apply: Bass (1), Gitarre (2, short name Git),
Oktavgitarre (3, Okt) and Quartgitarre (4, Quart); they are data and not translated. A new
instrument gets the highest ID plus one. Names are required, unique ignoring case and at most 60
characters. An instrument used by a voice cannot be deleted: its Delete button is disabled and
says how many voices use it.

The **short name** (since 0.11) is optional, at most 20 characters, and shown where space is
short, e.g. in the seating (`LibraryService::shortName()`): "Solo Git 1 (tief)". Without one,
the name is used. It is not stored in the labels of the voices, so changing it renames nothing.
Instruments saved as `ID => name` get the default short name of the default instrument with the
same name (e.g. Gitarre → Git) until they are saved again.

## Files

Table `{prefix}orchestra_library_files` holds the metadata of part sheet music and piece files.

| Column | Type | Notes |
|--------|------|-------|
| `id` | bigint unsigned | primary key |
| `piece_id` | bigint unsigned | |
| `part_id` | bigint unsigned, nullable | `NULL` for piece files; unique, so a part has at most one file |
| `storage_name` | char(36) | UUID; the file name in the storage directory |
| `original_name` | varchar(255) | sanitized upload name; downloads of sheet music use it |
| `display_name` | varchar(191) | name of a piece file, shown instead of the file name; `''` for sheet music (schema version 3) |
| `mime_type` | varchar(100) | detected from the content |
| `size` | bigint unsigned | bytes |
| `uploaded_at` | datetime | UTC |

Schema version 4 (0.10) dropped `uploaded_by`: nothing used who uploaded a file, so it is not
stored (data minimisation).

The files themselves are stored in a private directory, see [security.md](security.md).

Piece files have a **display name** (since 0.9), entered next to the file in the piece editor and
listed in the library with a "Download" button, like the parts. It is required, at most 191
characters, and can be changed in the editor; emptying it keeps the old name. A new file without a
name is not uploaded, and a name without a file is reported. Since 0.14.2 the browser asks for
the missing name or file before sending (`data-orchestra-required-together` of orchestra-core 0.22
or later), because a chosen file cannot be refilled after the server's answer; the server keeps
checking it. Piece files are listed by display
name, and download as the display name with the original extension (`LibraryFile::downloadName()`,
e.g. "Full score.pdf"). The migration to schema version 3 gave existing piece files their file name
without the extension.

Besides the types of sheet music, piece files may be ZIP archives and MIDI files (since 0.11, see
[api.md](api.md)). They are downloaded as attachments like every file and never opened in the
browser.

## Options

| Option | Purpose |
|--------|---------|
| `orchestra_library_schema_version` | Installed table version. Tables are migrated with `dbDelta()` when `Schema::VERSION` is higher. |
| `orchestra_library_storage_suffix` | Random suffix of the default storage directory |
| `orchestra_library_instruments` | The instruments (see above) |

## Lifecycle

- **Deleting a piece** (administrators only) deletes its parts, file metadata and stored files.
  It is refused while other plugins report blockers (see [api.md](api.md)).
- **Deleting a part** deletes its sheet music. It is refused while other plugins report blockers.
  In the piece editor, deleting works with buttons that act right away after a confirmation, and
  the other changes of the form are saved with them: a part (`orchestra_delete_part` = part ID),
  the sheet music of a part (`orchestra_remove_part_file` = part ID) and a piece file
  (`orchestra_delete_piece_file` = file ID).
- **Deleting a user** keeps their pieces but removes them as author (`post_author` 0); WordPress
  would otherwise keep the deleted user's ID, since pieces have no authors of their own.
- **Deactivating** the plugin keeps all data.
- **Deleting** the plugin (`uninstall.php`) removes the pieces, both tables, all stored files, the
  storage directory and the options, including the instruments.
