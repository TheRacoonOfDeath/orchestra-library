#!/usr/bin/env python3
"""End-to-end test of orchestra-library against a running WordPress. Started by run.sh.

Environment: E2E_BASE_URL, E2E_WP_CLI (wrapper script), E2E_WP_PATH, E2E_LIBRARY_ZIP.
"""
import html
import io
import json
import os
import re
import subprocess
import sys
import tempfile
import time
import zipfile

BASE = os.environ["E2E_BASE_URL"]
WPC = os.environ["E2E_WP_CLI"]
WP_PATH = os.environ["E2E_WP_PATH"]
LIBRARY_ZIP = os.environ["E2E_LIBRARY_ZIP"]
WORK = tempfile.mkdtemp(prefix="orchestra-e2e-")
failures = []


def check(condition, label):
    print(("PASS " if condition else "FAIL ") + label)
    if not condition:
        failures.append(label)


def wp_eval(code):
    out = subprocess.run([WPC, "eval", code], capture_output=True, text=True)
    return out.stdout.strip()


def pdf(name, marker):
    path = os.path.join(WORK, name)
    with open(path, "w") as f:
        f.write(f"%PDF-1.4\n% {marker}\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n")
    return path


class Session:
    def __init__(self, user=None, password="pass"):
        self.jar = os.path.join(WORK, f"cookies-{user or 'anon'}.txt")
        open(self.jar, "w").close()
        if user:
            self.request("/wp-login.php", data={
                "log": user, "pwd": password, "wp-submit": "Log In", "testcookie": "1",
            }, cookie="wordpress_test_cookie=WP%20Cookie%20check")

    def request(self, path, data=None, files=None, cookie=None, follow=True, output=None):
        """Returns (status, headers, body). `files` maps field names to paths (multipart)."""
        header_file = os.path.join(WORK, "headers.txt")
        cmd = ["curl", "-s", "-c", self.jar, "-b", self.jar, "-D", header_file, "-o", output or "-"]
        if follow:
            cmd.append("-L")
        if cookie:
            cmd += ["--cookie", cookie]
        if files is not None:
            for key, value in (data or {}).items():
                for v in (value if isinstance(value, list) else [value]):
                    cmd += ["--form-string", f"{key}={v}"]
            for key, file_path in files:
                cmd += ["-F", f"{key}=@{file_path}"]
        elif data is not None:
            for key, value in data.items():
                for v in (value if isinstance(value, list) else [value]):
                    cmd += ["--data-urlencode", f"{key}={v}"]
        cmd.append(BASE + path)
        result = subprocess.run(cmd, capture_output=True)
        body = result.stdout
        if result.returncode != 0:
            print("CURL ERROR", result.returncode, result.stderr.decode()[:300], cmd[-6:])
        raw = open(header_file, encoding="latin-1", newline="").read()
        blocks = [b for b in raw.split("\r\n\r\n") if b.strip()]
        last = blocks[-1] if blocks else ""
        status = int(re.search(r"HTTP/[\d.]+ (\d+)", last).group(1)) if last else 0
        headers = {}
        for line in last.split("\r\n")[1:]:
            if ":" in line:
                k, v = line.split(":", 1)
                headers[k.strip().lower()] = v.strip()
        return status, headers, body


def field(page, name):
    match = re.search(r'name=["\']' + re.escape(name) + r'["\'][^>]*value=["\']([^"\']*)', page) \
        or re.search(r'value=["\']([^"\']*)["\'][^>]*name=["\']' + re.escape(name) + r'["\']', page)
    return html.unescape(match.group(1)) if match else None


def edit_form(session, path):
    _, _, body = session.request(path)
    page = body.decode()
    # Notices above the editor (e.g. orchestra-core's page setup) have nonces of their own.
    post_form = page.split('id="post"', 1)[-1]
    return page, {
        "action": "editpost",
        "post_ID": field(page, "post_ID"),
        "_wpnonce": field(post_form, "_wpnonce"),
        "user_ID": field(page, "user_ID"),
        "post_type": "orchestra_piece",
        "original_post_status": field(page, "original_post_status"),
        "orchestra_library_piece_nonce": field(page, "orchestra_library_piece_nonce"),
    }


def parts_of(piece_id):
    return json.loads(wp_eval(
        f'$l = Orchestra\\Library\\Plugin::instance()->library();'
        f'echo json_encode(array_map(fn($p) => ["id" => $p->id, "name" => $p->name, "position" => $p->position,'
        f' "file" => $l->sheetMusic($p->id)?->originalName], $l->parts({piece_id})));'
    ))


def storage_dir():
    return wp_eval('echo Orchestra\\Library\\File\\FileStorage::fromWordPress()->directory();')


horn1, horn1b, horn2, score = pdf("horn1.pdf", "horn1"), pdf("horn1b.pdf", "horn1b"), pdf("horn2.pdf", "horn2"), pdf("Partitur Märchen.pdf", "score")
fake = os.path.join(WORK, "fake.pdf")
open(fake, "w").write("<?php echo 'not a pdf';")

# Fresh plugin installation
subprocess.run(["unzip", "-q", "-o", LIBRARY_ZIP, "-d", os.path.join(WP_PATH, "wp-content/plugins")], check=True)
wp_eval('foreach (get_posts(["post_type" => ["orchestra_piece", "page"], "post_status" => "any", "numberposts" => -1]) as $p) wp_delete_post($p->ID, true);')
subprocess.run([WPC, "plugin", "deactivate", "orchestra-library"], capture_output=True)
subprocess.run([WPC, "plugin", "uninstall", "orchestra-library"], capture_output=True)
subprocess.run(["unzip", "-q", "-o", LIBRARY_ZIP, "-d", os.path.join(WP_PATH, "wp-content/plugins")], check=True)
subprocess.run([WPC, "plugin", "activate", "orchestra-library"], capture_output=True, check=True)

conductor = Session("conductor")
library_page = int(wp_eval('echo wp_insert_post(["post_type" => "page", "post_status" => "publish", "post_title" => "Library", "post_content" => "[orchestra_library]"]);'))
LIBRARY = f"/?page_id={library_page}"


def piece_form(session, piece, tab=None):
    """The hidden fields of the piece editor on the library page (without the section, so saving
    with them saves every section, as wp-admin does)."""
    _, _, body = session.request(f"{LIBRARY}&orchestra_piece={piece}" + (f"&orchestra_piece_tab={tab}" if tab else ""))
    page = body.decode()
    return page, {key: field(page, key) for key in ["action", "_wpnonce", "piece", "redirect_to"]}


def save_piece(session, piece, data, files=()):
    page, form = piece_form(session, piece)
    return session.request("/wp-admin/admin-post.php", data={**form, **data}, files=list(files))


# 1. A conductor creates a piece with parts, sheet music and a piece file on the library page
_, final, _ = (lambda r: (r[0], r[1].get("location", ""), r[2]))(conductor.request("/wp-admin/", follow=False))
check("wp-admin" not in final, "conductors are kept out of wp-admin")
page, form = piece_form(conductor, "new")
check('enctype="multipart/form-data"' in page and form["action"] == "orchestra_library_save_piece_page",
      "the library page has a piece editor for conductors")
status, _, body = save_piece(conductor, "new", {
    "orchestra_library_title": "Pirates of the Caribbean",
    "orchestra_library_description": "Arrangement for wind orchestra",
    "orchestra_library_composer": "Klaus Badelt",
    "orchestra_new_parts[0][note]": "Percussion", "orchestra_new_parts[1][note]": "Horn 1",
    "orchestra_new_parts[2][note]": " Horn  2 ", "orchestra_part_order[]": ["new:1", "new:2", "new:0"],
    "orchestra_new_piece_files[0]": " Gesamtpartitur  Märchen ",
}, files=[
    ("orchestra_new_part_file[1]", horn1),
    ("orchestra_new_part_file[2]", horn2),
    ("orchestra_new_piece_file[0]", score),
])
piece_id = int(wp_eval('echo (new WP_Query(["post_type" => "orchestra_piece", "title" => "Pirates of the Caribbean",'
                       ' "fields" => "ids"]))->posts[0] ?? 0;') or 0)
check(status == 200 and piece_id > 0 and wp_eval(f"echo get_post_status({piece_id});") == "publish",
      "conductor creates a published piece")
check("The piece has been saved." in body.decode() and f'name="piece" value="{piece_id}"' in body.decode()
      and field(body.decode(), "orchestra_library_section") == "parts",
      "the editor of the new piece opens on the parts tab after saving")

# 1a. Piece files have a display name, which is required and can be changed
def piece_files(piece):
    return json.loads(wp_eval(
        f'echo json_encode(array_map(fn($f) => [$f->displayName, $f->originalName],'
        f' Orchestra\\Library\\Plugin::instance()->library()->pieceFiles({piece})));'))


check(piece_files(piece_id) == [["Gesamtpartitur Märchen", "Partitur-Marchen.pdf"]],
      f"piece files get their display name: {piece_files(piece_id)}")
page, _ = piece_form(conductor, piece_id)
check('value="Gesamtpartitur Märchen"' in page and "Partitur-Marchen.pdf" not in page and "+ Add file" in page,
      "the editor shows the display name instead of the file name")
check(re.search(r'name="orchestra_new_piece_files\[0\]"[^>]*data-orchestra-required-together', page) is not None
      and re.search(r'name="orchestra_new_piece_file\[0\]"[^>]*data-orchestra-required-together', page) is not None,
      "the browser requires the name and the file of a new piece file together")
_, _, body = save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                              "orchestra_library_composer": "Klaus Badelt"},
                        files=[("orchestra_new_piece_file[0]", horn2)])
check("Enter a name for the file" in body.decode() and len(piece_files(piece_id)) == 1,
      "a piece file without a name is not uploaded")
_, _, body = save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                              "orchestra_library_composer": "Klaus Badelt",
                                              "orchestra_new_piece_files[0]": "Notes"})
check('Choose a file for "Notes".' in html.unescape(body.decode()), "a name without a file asks for the file")
score_file = wp_eval(f'foreach (Orchestra\\Library\\Plugin::instance()->library()->pieceFiles({piece_id}) as $f)'
                     ' { echo $f->id; }')
_, _, body = save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                              "orchestra_library_composer": "Klaus Badelt",
                                              f"orchestra_piece_file_names[{score_file}]": ""})
check("Every piece file needs a name." in body.decode() and piece_files(piece_id)[0][0] == "Gesamtpartitur Märchen",
      "an emptied name keeps the old one")
save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                 "orchestra_library_composer": "Klaus Badelt",
                                 f"orchestra_piece_file_names[{score_file}]": "Partitur"})
check(piece_files(piece_id)[0][0] == "Partitur", "piece files are renamed in the editor")
# Schema version 3 gives existing piece files their file name without the extension as display name.
wp_eval(f'global $wpdb; $wpdb->update($wpdb->prefix . "orchestra_library_files", ["display_name" => ""],'
        f' ["id" => {score_file}]); update_option("orchestra_library_schema_version", 2);')
migrated_name = piece_files(piece_id)[0][0]
check(migrated_name == "Partitur-Marchen",
      f"existing piece files get a display name from the file name: {migrated_name}")
save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                 "orchestra_library_composer": "Klaus Badelt",
                                 f"orchestra_piece_file_names[{score_file}]": "Gesamtpartitur Märchen"})

# 1b. Piece files may also be ZIP archives and MIDI files; sheet music may not
recordings = os.path.join(WORK, "recordings.zip")
with zipfile.ZipFile(recordings, "w") as archive:
    archive.writestr("notes.txt", "Rehearsal notes")
midi = os.path.join(WORK, "rehearsal.mid")
open(midi, "wb").write(b"MThd\x00\x00\x00\x06\x00\x00\x00\x01\x00\x60MTrk\x00\x00\x00\x04\x00\xff\x2f\x00")
page, _ = piece_form(conductor, piece_id)
parts_page, _ = piece_form(conductor, piece_id, "parts")
check('accept=".pdf,.jpg,.jpeg,.png,.zip,.mid,.midi"' in page and 'accept=".pdf,.jpg,.jpeg,.png"' in parts_page,
      "piece files accept ZIP and MIDI, sheet music does not")
_, _, body = save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                              "orchestra_library_composer": "Klaus Badelt",
                                              "orchestra_new_piece_files[0]": "Aufnahmen",
                                              "orchestra_new_piece_files[1]": "Probe-MIDI"},
                        files=[("orchestra_new_piece_file[0]", recordings), ("orchestra_new_piece_file[1]", midi)])
uploaded = {name: original for name, original in piece_files(piece_id)}
check(uploaded.get("Aufnahmen") == "recordings.zip" and uploaded.get("Probe-MIDI") == "rehearsal.mid",
      f"ZIP and MIDI piece files are uploaded: {piece_files(piece_id)}")
extra_ids = wp_eval(f'foreach (Orchestra\\Library\\Plugin::instance()->library()->pieceFiles({piece_id}) as $f)'
                    ' { if ($f->displayName !== "Gesamtpartitur Märchen") echo $f->id, " "; }').split()
for extra_id in extra_ids:
    save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                     "orchestra_library_composer": "Klaus Badelt",
                                     "orchestra_delete_piece_file": extra_id})
check(len(piece_files(piece_id)) == 1, "the ZIP and MIDI piece files are deleted again")

# 1b. A librarian (a member who maintains the library) does the same
librarian = Session("librarian")
_, final, _ = (lambda r: (r[0], r[1].get("location", ""), r[2]))(librarian.request("/wp-admin/", follow=False))
check("wp-admin" not in final, "librarians are kept out of wp-admin")
page, form = piece_form(librarian, "new")
check(form["action"] == "orchestra_library_save_piece_page", "the library page has a piece editor for librarians")
save_piece(librarian, "new", {
    "orchestra_library_title": "Librarian Test Piece",
    "orchestra_new_parts[0][note]": "Flute", "orchestra_part_order[]": ["new:0"],
}, files=[("orchestra_new_part_file[0]", horn1)])
librarian_piece = int(wp_eval('echo (new WP_Query(["post_type" => "orchestra_piece", "title" => "Librarian Test Piece",'
                              ' "fields" => "ids"]))->posts[0] ?? 0;') or 0)
check(librarian_piece > 0 and len(parts_of(librarian_piece)) == 1 and parts_of(librarian_piece)[0]["file"],
      "librarian creates a piece and uploads sheet music")
check(wp_eval('echo json_encode(get_role("orchestra_librarian")->has_cap("orchestra_library_piece_delete"));') == "false",
      "librarians cannot delete pieces")
wp_eval(f"wp_delete_post({librarian_piece}, true);")
_, _, body = conductor.request(LIBRARY)
check(f'orchestra_piece={piece_id}">Pirates of the Caribbean</a>' in body.decode() and ">Edit<" not in body.decode(),
      "conductors open the editor by clicking the title of a piece")
check('class="orchestra-card orchestra-card--linked"' in body.decode(),
      "conductors open the editor by clicking anywhere on the card of a piece")
parts = parts_of(piece_id)
check([(p["name"], p["file"]) for p in parts] == [("Horn 1", "horn1.pdf"), ("Horn 2", "horn2.pdf"), ("Percussion", None)],
      f"parts and sheet music stored in the order of the rows: {parts}")
check(wp_eval(f'echo get_post_meta({piece_id}, "orchestra_library_composer", true);') == "Klaus Badelt", "composer stored")
directory = storage_dir()
stored = [f for f in os.listdir(directory) if re.fullmatch(r"[0-9a-f-]{36}", f)]
check(len(stored) == 3, f"three files in private storage ({directory})")
check("Require all denied" in open(os.path.join(directory, ".htaccess")).read(), "storage has .htaccess protection")
status, _, _ = save_piece(conductor, "new", {"orchestra_library_title": ""})
check(int(wp_eval('echo count(get_posts(["post_type" => "orchestra_piece", "numberposts" => -1]));')) == 1,
      "a piece needs a title")

# 1b. A piece has an optional duration in minutes and seconds
def duration_data(minutes, seconds):
    data = {"orchestra_library_title": "Pirates of the Caribbean", "orchestra_library_composer": "Klaus Badelt",
            "orchestra_library_duration_minutes": minutes, "orchestra_library_duration_seconds": seconds,
            "orchestra_part_order[]": [str(p["id"]) for p in parts]}
    for p in parts:
        data[f"orchestra_parts[{p['id']}][note]"] = p["name"]
    return data


def stored_duration():
    return wp_eval(f'echo json_encode(Orchestra\\Library\\Plugin::instance()->library()->piece({piece_id})->duration);')


save_piece(conductor, piece_id, duration_data("4", "5"))
check(stored_duration() == "245", "duration stored in seconds")
page, _ = piece_form(conductor, piece_id)
check(field(page, "orchestra_library_duration_minutes") == "4" and field(page, "orchestra_library_duration_seconds") == "5",
      "the editor shows the duration in minutes and seconds")
_, _, body = conductor.request(LIBRARY)
check("Klaus Badelt · 4:05" in body.decode(), "the card shows composer and duration")
_, _, body = save_piece(conductor, piece_id, duration_data("4", "75"))
check("The duration was not saved" in body.decode() and stored_duration() == "245",
      "an invalid duration is reported and the old one kept")
save_piece(conductor, piece_id, duration_data("", ""))
check(stored_duration() == "null" and len(parts_of(piece_id)) == 3, "empty fields remove the duration")

# 1c. The editor has a tab for the piece (details and piece files) and one for the parts; each saves only its own fields
page, form = piece_form(conductor, piece_id)
parts_page, _ = piece_form(conductor, piece_id, "parts")
check('class="orchestra-tabs"' in page and "orchestra_piece_tab=parts" in page
      and field(page, "orchestra_library_section") == "piece" and "orchestra_new_piece_files" in page
      and "orchestra_new_parts" not in page,
      "the piece tab shows the details and piece files, but no parts")
check(field(parts_page, "orchestra_library_section") == "parts" and "orchestra_new_parts" in parts_page
      and "orchestra_new_piece_files" not in parts_page and "orchestra_library_title" not in parts_page,
      "the parts tab shows the parts, but no details or piece files")
score_id = json.loads(wp_eval(f'echo json_encode(array_map(fn($f) => $f->id,'
                              f' Orchestra\\Library\\Plugin::instance()->library()->pieceFiles({piece_id})));'))[0]
before = {"title": wp_eval(f"echo get_the_title({piece_id});"), "content": wp_eval(f"echo get_post_field('post_content', {piece_id});"),
          "files": piece_files(piece_id)}
parts = parts_of(piece_id)
tab_data = {f"orchestra_parts[{p['id']}][note]": p["name"] for p in parts}
_, _, body = conductor.request("/wp-admin/admin-post.php", data={
    **form, "orchestra_library_section": "parts", **tab_data,
    "orchestra_new_parts[0][note]": "Triangle",
    "orchestra_part_order[]": [str(p["id"]) for p in parts] + ["new:0"],
    "orchestra_delete_piece_file": str(score_id), f"orchestra_piece_file_names[{score_id}]": "Renamed",
})
check("The piece has been saved." in body.decode() and [p["name"] for p in parts_of(piece_id)][-1] == "Triangle",
      "the parts tab saves the parts")
check(wp_eval(f'echo get_post_meta({piece_id}, "orchestra_library_composer", true);') == "Klaus Badelt"
      and wp_eval(f"echo get_the_title({piece_id});") == before["title"]
      and wp_eval(f"echo get_post_field('post_content', {piece_id});") == before["content"]
      and piece_files(piece_id) == before["files"],
      "the parts tab leaves title, description, composer and piece files alone")
triangle = parts_of(piece_id)[-1]["id"]
conductor.request("/wp-admin/admin-post.php", data={**form, "orchestra_library_section": "piece",
                                                     "orchestra_library_title": before["title"],
                                                     "orchestra_library_description": before["content"],
                                                     "orchestra_library_composer": "Hans Zimmer",
                                                     "orchestra_delete_part": str(triangle)})
check(wp_eval(f'echo get_post_meta({piece_id}, "orchestra_library_composer", true);') == "Hans Zimmer"
      and len(parts_of(piece_id)) == 4,
      "the piece tab saves the details and leaves the parts alone")
conductor.request("/wp-admin/admin-post.php", data={**form, "orchestra_library_section": "parts",
                                                     "orchestra_delete_part": str(triangle)})
conductor.request("/wp-admin/admin-post.php", data={**form, "orchestra_library_section": "piece",
                                                     "orchestra_library_title": before["title"],
                                                     "orchestra_library_description": before["content"],
                                                     "orchestra_library_composer": "Klaus Badelt"})
check(len(parts_of(piece_id)) == 3 and piece_files(piece_id) == before["files"], "the test part is deleted again")
new_form = piece_form(conductor, "new")[1]
_, _, body = conductor.request("/wp-admin/admin-post.php", data={**new_form, "orchestra_library_section": "parts",
                                                                 "orchestra_new_parts[0][note]": "Flute"})
check("Save the piece before adding parts." in body.decode()
      and int(wp_eval('echo count(get_posts(["post_type" => "orchestra_piece", "numberposts" => -1]));')) == 1,
      "parts cannot be saved for a piece that does not exist yet")

# 1d. Other plugins open the editor with a back link (orchestra-projects 0.54: from the program of a project)
def back_link(page):
    match = re.search(r'<p class="orchestra-back"><a href="([^"]*)">&larr; ([^<]*)</a>', page)
    return (html.unescape(match.group(1)), html.unescape(match.group(2))) if match else None


back = f"{BASE}/?page_id=1&orchestra_tab=program"
edit_url = wp_eval(f'echo Orchestra\\Library\\Plugin::instance()->library()'
                   f'->pieceEditUrl({piece_id}, "{back}", "Spring & Concert");')
check(edit_url.startswith(f"{BASE}{LIBRARY}&") and f"orchestra_piece={piece_id}" in edit_url,
      "pieceEditUrl() links to the piece on the library page")
_, _, body = conductor.request(edit_url[len(BASE):])
page = body.decode()
check(back_link(page) == (back, "Spring & Concert"), "the editor's back link leads where it was opened from")
parts_tab = html.unescape(re.search(r'href="([^"]*orchestra_piece_tab=parts[^"]*)"', page).group(1))
_, _, body = conductor.request(parts_tab[len(BASE):])
page = body.decode()
check(back_link(page) == (back, "Spring & Concert"), "the back link is kept on the other tab")
_, _, body = conductor.request("/wp-admin/admin-post.php", data={
    key: field(page, key) for key in ["action", "_wpnonce", "piece", "redirect_to", "orchestra_library_section"]})
page = body.decode()
cancel = re.search(r'href="([^"]*)">Cancel</a>', page)
check("The piece has been saved." in page and back_link(page) == (back, "Spring & Concert")
      and cancel is not None and html.unescape(cancel.group(1)) == back,
      "the back link is kept after saving, and Cancel leads there too")
_, _, body = conductor.request(f"{LIBRARY}&orchestra_piece={piece_id}&orchestra_back=https%3A%2F%2Fexample.com"
                               "&orchestra_back_label=Evil")
check(back_link(body.decode()) == (f"{BASE}{LIBRARY}", "Library"), "a back link to another site is ignored")

# 2. Duplicate names are rejected and nothing changes
by_name = {p["name"]: p["id"] for p in parts}
_, _, body = save_piece(conductor, piece_id, {
    "orchestra_library_title": "Pirates of the Caribbean", "orchestra_library_composer": "Klaus Badelt",
    f"orchestra_parts[{by_name['Percussion']}][note]": "Percussion",
    f"orchestra_parts[{by_name['Percussion']}][delete]": "1",
    "orchestra_new_parts[0][note]": "horn 1",
})
check("used more than once" in body.decode(), "duplicate part name is reported")
check(len(parts_of(piece_id)) == 3, "no part changed after validation error")

# 3. Rename, replace a file, remove a file, delete a part, reorder
data = {"orchestra_library_title": "Pirates of the Caribbean", "orchestra_library_composer": "Klaus Badelt"}
for p in parts:
    data[f"orchestra_parts[{p['id']}][note]"] = p["name"]
data[f"orchestra_parts[{by_name['Horn 2']}][note]"] = "Horn 2 in F"
data["orchestra_part_order[]"] = [str(by_name[n]) for n in ("Horn 2", "Horn 1", "Percussion")] + ["new:0"]
# The delete button of the part submits its ID; the other changes are saved with it.
data["orchestra_delete_part"] = str(by_name["Percussion"])
save_piece(conductor, piece_id, data, files=[(f"orchestra_part_file[{by_name['Horn 1']}]", horn1b)])
parts = parts_of(piece_id)
check([(p["name"], p["file"]) for p in parts] == [("Horn 2 in F", "horn2.pdf"), ("Horn 1", "horn1b.pdf")],
      f"rename, reorder, replace and delete applied: {parts}")
page, _ = piece_form(conductor, piece_id, "parts")
check("data-orchestra-sortable" in page and page.count('data-orchestra-move="up"') >= 3
      and "data-orchestra-drag-handle" not in page and '[position]' not in page,
      "parts are reordered with move buttons, without order numbers")
check('name="orchestra_delete_part"' in page and "[delete]" not in page and "orchestra-default-submit" in page,
      "parts are deleted with a button, not a checkbox, and Enter still saves")
check("[description]" not in page, "parts have no description field")
check(len([f for f in os.listdir(directory) if re.fullmatch(r"[0-9a-f-]{36}", f)]) == 3,
      "replaced file was removed from storage")

# 3b. Voices are built from an instrument, solo, a number and a free text
page, _ = piece_form(conductor, piece_id, "parts")
options = re.findall(r'<option value="([1-9]\d*)"[^>]*>([^<]+)</option>', page.split('[instrument]', 1)[1].split("</select>", 1)[0])
check([name for _, name in options] == ["Bass", "Gitarre", "Oktavgitarre", "Quartgitarre"],
      f"the instruments are offered alphabetically: {options}")
check("[number]" in page and "[solo]" in page and "[note]" in page, "voices have number, solo and free-text fields")
instrument = {name: value for value, name in options}
save_piece(conductor, "new", {
    "orchestra_library_title": "Voices",
    "orchestra_new_parts[0][instrument]": instrument["Gitarre"], "orchestra_new_parts[0][solo]": "1",
    "orchestra_new_parts[0][number]": "1", "orchestra_new_parts[0][note]": "tief",
    "orchestra_new_parts[1][instrument]": instrument["Bass"], "orchestra_new_parts[1][number]": "2",
    "orchestra_new_parts[2][instrument]": "0", "orchestra_new_parts[2][number]": "3",
})
voices_id = int(wp_eval('echo (new WP_Query(["post_type" => "orchestra_piece", "title" => "Voices",'
                        ' "fields" => "ids"]))->posts[0] ?? 0;') or 0)
check([p["name"] for p in parts_of(voices_id)] == ["Solo Gitarre 1 (tief)", "Bass 2"],
      f"voice labels; a row without instrument and free text is skipped: {parts_of(voices_id)}")
_, _, body = save_piece(conductor, voices_id, {
    "orchestra_library_title": "Voices",
    "orchestra_new_parts[0][instrument]": instrument["Bass"], "orchestra_new_parts[0][number]": "2",
})
check("used more than once" in body.decode() and len(parts_of(voices_id)) == 2, "the same voice twice is rejected")
first, second = parts_of(voices_id)
_, _, body = save_piece(conductor, voices_id, {
    "orchestra_library_title": "Voices",
    f"orchestra_parts[{first['id']}][instrument]": instrument["Bass"], f"orchestra_parts[{first['id']}][number]": "2",
    f"orchestra_parts[{second['id']}][instrument]": instrument["Gitarre"], f"orchestra_parts[{second['id']}][solo]": "1",
    f"orchestra_parts[{second['id']}][number]": "1", f"orchestra_parts[{second['id']}][note]": "tief",
})
check("Duplicate entry" not in body.decode() and "could not be saved" not in body.decode()
      and [p["name"] for p in parts_of(voices_id)] == ["Bass 2", "Solo Gitarre 1 (tief)"],
      f"two parts swap their voices: {parts_of(voices_id)}")

_, _, body = conductor.request(LIBRARY)
check("orchestra_library_view=instruments" in body.decode(), "the library links to the instruments for conductors")
check('<details class="orchestra-disclosure"><summary>2 parts</summary>' in body.decode()
      and '<details class="orchestra-disclosure"><summary>1 piece file</summary>' in body.decode()
      and "<details class=\"orchestra-disclosure\" open" not in body.decode(),
      "the parts and piece files of a card are collapsed")
_, _, body = conductor.request(f"{LIBRARY}&orchestra_library_view=instruments")
page = body.decode()
instruments_form = {key: field(page, key) for key in ["action", "_wpnonce", "redirect_to"]}
check(instruments_form["action"] == "orchestra_library_save_instruments", "conductors see the instruments form")
check(page.count('name="orchestra_delete_instrument"') == 2 and page.count("Used by 1 voice") == 2,
      "only unused instruments can be deleted; used ones say how many voices use them")
check('name="orchestra_instrument_short_names[' + instrument["Gitarre"] + ']" value="Git"' in page,
      "the default instruments have short names")
names = {f"orchestra_instruments[{value}]": name for name, value in instrument.items()}
_, _, body = conductor.request("/wp-admin/admin-post.php", data={
    **instruments_form, **names, f"orchestra_instruments[{instrument['Gitarre']}]": "Konzertgitarre",
    "orchestra_new_instruments[0][name]": "Mandoline", "orchestra_new_instruments[0][short]": "Mand",
    f"orchestra_instrument_short_names[{instrument['Gitarre']}]": "KGit",
})
short_names = json.loads(wp_eval(
    f'$l = Orchestra\\Library\\Plugin::instance()->library();'
    f' echo json_encode([array_map(fn($i) => $i->shortName, $l->instruments()),'
    f' array_map(fn($p) => $l->shortName($p), $l->parts({voices_id}))]);'))
check(short_names == [["", "KGit", "Mand", "Okt", "Quart"], ["Bass 2", "Solo KGit 1 (tief)"]],
      f"short names are saved and used for the short labels of voices: {short_names}")
listed = json.loads(wp_eval('echo json_encode(array_map(fn($i) => $i->name,'
                            ' Orchestra\\Library\\Plugin::instance()->library()->instruments()));'))
check("The instruments have been saved." in body.decode()
      and listed == ["Bass", "Konzertgitarre", "Mandoline", "Oktavgitarre", "Quartgitarre"],
      f"conductors add and rename instruments: {listed}")
check("Solo Konzertgitarre 1 (tief)" in [p["name"] for p in parts_of(voices_id)], "renaming an instrument renames its voices")
_, _, body = conductor.request("/wp-admin/admin-post.php", data={
    **instruments_form, "orchestra_delete_instrument": instrument["Bass"]})
check("cannot be deleted" in body.decode() and "Bass" in listed, "a used instrument cannot be deleted")
mandoline = wp_eval('foreach (Orchestra\\Library\\Plugin::instance()->library()->instruments() as $i)'
                    ' { if ($i->name === "Mandoline") echo $i->id; }')
conductor.request("/wp-admin/admin-post.php", data={**instruments_form, "orchestra_delete_instrument": mandoline})
check("Mandoline" not in wp_eval('echo json_encode(array_map(fn($i) => $i->name,'
                                 ' Orchestra\\Library\\Plugin::instance()->library()->instruments()));'),
      "an unused instrument is deleted")
member_session = Session("member")
_, _, body = member_session.request(f"{LIBRARY}&orchestra_library_view=instruments")
check("orchestra_library_save_instruments" not in body.decode(), "members do not see the instruments form")
status, _, _ = member_session.request("/wp-admin/admin-post.php", data={
    "action": "orchestra_library_save_instruments", "_wpnonce": instruments_form["_wpnonce"]})
check(status == 403, "members cannot change the instruments")
wp_eval(f"wp_delete_post({voices_id}, true);")

# 3c. Free-text part names of versions before 0.5 are turned into voices
wp_eval('global $wpdb; $t = $wpdb->prefix . "orchestra_library_parts";'
        ' foreach (["Solo Bass 2 (tief)", "oktavgitarre 3", "Kazoo"] as $i => $n)'
        ' { $wpdb->insert($t, ["piece_id" => 999999, "name" => $n, "description" => "", "position" => $i + 1]); }'
        ' update_option("orchestra_library_schema_version", 1);')
migrated = json.loads(wp_eval(
    'echo json_encode(array_map(fn($p) => [$p->name, $p->instrumentId > 0, $p->solo, $p->number, $p->note],'
    ' Orchestra\\Library\\Plugin::instance()->library()->parts(999999)));'))
check(migrated == [["Solo Bass 2 (tief)", True, True, 2, "tief"], ["Oktavgitarre 3", True, False, 3, ""],
                   ["Kazoo", False, False, 0, "Kazoo"]], f"old part names become voices: {migrated}")
wp_eval('global $wpdb; $wpdb->delete($wpdb->prefix . "orchestra_library_parts", ["piece_id" => 999999]);')

# 4. Disguised files are rejected with a notice
_, _, body = save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                              "orchestra_library_composer": "Klaus Badelt",
                                              "orchestra_new_piece_files[0]": "Fake"},
                        files=[("orchestra_new_piece_file[0]", fake)])
check("has a file type that is not allowed" in body.decode(), "PHP disguised as PDF is rejected")

# 4b. Administrators use the piece editor in wp-admin, with the same fields
admin = Session("admin", "admin")
page, form = edit_form(admin, "/wp-admin/post-new.php?post_type=orchestra_piece")
check('enctype="multipart/form-data"' in page and "Parts and Sheet Music" in page, "wp-admin editor shows the parts")
admin_piece = int(form["post_ID"])
admin.request("/wp-admin/post.php", data={
    **form, "post_title": "Admin Piece", "publish": "Publish", "orchestra_library_composer": "Admin",
    "orchestra_new_parts[0][note]": "Tuba",
}, files=[("orchestra_new_part_file[0]", horn2)])
check([(p["name"], p["file"]) for p in parts_of(admin_piece)] == [("Tuba", "horn2.pdf")],
      "the wp-admin editor saves parts and files")
wp_eval(f"wp_delete_post({admin_piece}, true);")

# 5. Member library page, search and downloads
member = Session("member")
_, _, body = member.request(f"/?page_id={library_page}")
page = body.decode()
check("Pirates of the Caribbean" in page and "Horn 2 in F" in page and "Klaus Badelt" in page, "member sees the library")
check("Gesamtpartitur Märchen" in page and "Partitur-Marchen.pdf" not in page,
      "members see the display name of the piece file, not the file name")
check("Pirates of the Caribbean</h3>" in page and f"orchestra_piece={piece_id}" not in page,
      "members see the title without a link to the editor")
check("orchestra-card--linked" not in page, "the cards of members do not open anything")
_, _, body = member.request(f"/?page_id={library_page}&orchestra_q=Badelt")
check("Pirates of the Caribbean" in body.decode(), "search by composer")
_, _, body = member.request(f"/?page_id={library_page}&orchestra_q=Mozart")
check("No pieces found." in body.decode(), "search without results")

file_ids = json.loads(wp_eval(
    f'$l = Orchestra\\Library\\Plugin::instance()->library(); $out = [];'
    f'foreach ($l->parts({piece_id}) as $p) {{ $out[$p->name] = $l->sheetMusic($p->id)->id; }}'
    f'foreach ($l->pieceFiles({piece_id}) as $f) {{ $out["score"] = $f->id; }} echo json_encode($out);'
))
target = os.path.join(WORK, "download.bin")
status, headers, _ = member.request(f"/wp-admin/admin-post.php?action=orchestra_library_download&file={file_ids['Horn 1']}", output=target)
check(status == 200 and open(target, "rb").read() == open(horn1b, "rb").read(), "member downloads sheet music")
check(headers.get("content-type") == "application/pdf" and "horn1b.pdf" in headers.get("content-disposition", ""),
      f"download headers: {headers.get('content-type')} / {headers.get('content-disposition')}")
check("no-store" in headers.get("cache-control", ""), "download is not cached")
status, headers, _ = member.request(f"/wp-admin/admin-post.php?action=orchestra_library_download&file={file_ids['score']}", output=target)
check("filename*=UTF-8''Gesamtpartitur%20M%C3%A4rchen.pdf" in headers.get("content-disposition", ""),
      f"piece files download under their display name: {headers.get('content-disposition')}")

# 6. Bundle download
bundle_url = wp_eval(f'echo Orchestra\\Library\\Plugin::instance()->library()->bundleDownloadUrl([{by_name["Horn 1"]}, {by_name["Horn 2"]}], "Spring Concert 2027");')
status, headers, body = member.request(bundle_url.replace(BASE, ""))
names = sorted(zipfile.ZipFile(io.BytesIO(body)).namelist()) if status == 200 else []
check(names == ["Pirates of the Caribbean - Horn 1.pdf", "Pirates of the Caribbean - Horn 2 in F.pdf"], f"bundle contents: {names}")
check("Spring" in headers.get("content-disposition", "") and ".zip" in headers.get("content-disposition", ""),
      f"bundle name: {headers.get('content-disposition')}")

# 7. Access control
anonymous = Session()
download = f"/wp-admin/admin-post.php?action=orchestra_library_download&file={file_ids['Horn 1']}"
status, headers, _ = anonymous.request(download, follow=False)
location = headers.get("location", "")
check(status == 302 and "wp-login.php" in location and "reauth" not in location, f"logged-out download redirects to login: {location}")
# Without a login page, the start page with its login form is used, and the login returns to the download.
portal_page = int(wp_eval('echo wp_insert_post(["post_type" => "page", "post_status" => "publish", "post_title" => "Orchestra", "post_content" => "[orchestra_portal]"]);'))
status, headers, _ = anonymous.request(download, follow=False)
location = headers.get("location", "")
check(status == 302 and f"page_id={portal_page}" in location and "redirect_to=" in location,
      f"logged-out download leads to the start page: {location}")
_, _, body = anonymous.request(location.replace(BASE, ""))
form = body.decode()
redirect = re.search(r'name="redirect_to" value="([^"]*)"', form)
redirect = html.unescape(redirect.group(1)) if redirect else ""
check('name="log"' in form and redirect == BASE + download, f"the login form returns to the download: {redirect}")
status, headers, _ = anonymous.request("/wp-login.php", data={
    "log": "member", "pwd": "pass", "wp-submit": "Log In", "testcookie": "1", "redirect_to": redirect,
}, cookie="wordpress_test_cookie=WP%20Cookie%20check", output=target)
check(status == 200 and "attachment" in headers.get("content-disposition", ""), "after logging in, the download starts")
open(anonymous.jar, "w").close()  # logged out again
_, _, body = anonymous.request(f"/?page_id={library_page}")
check("Please log in" in body.decode() and "Pirates" not in body.decode(), "logged-out visitors do not see the library")
subscriber = Session("sub")
status, _, _ = subscriber.request(f"/wp-admin/admin-post.php?action=orchestra_library_download&file={file_ids['Horn 1']}", output=target)
check(status == 404, "subscriber cannot download")
_, _, body = subscriber.request(f"/?page_id={library_page}")
check("not allowed" in body.decode() and "Pirates" not in body.decode(), "subscriber does not see the library")
_, _, body = member.request(f"{LIBRARY}&orchestra_piece=new")
check("New piece" not in body.decode() and "orchestra_library_save_piece_page" not in body.decode(),
      "members cannot create pieces")
status, _, _ = member.request("/wp-admin/admin-post.php", data={"action": "orchestra_library_save_piece_page", "piece": "0",
                                                               "orchestra_library_title": "Spam", "_wpnonce": "x"})
check(status == 403, "members cannot save pieces")
direct_status = anonymous.request("/wp-content/uploads/" + os.path.basename(directory) + "/" + stored[0], follow=False)[0]
print(f"INFO direct URL to a stored file returns {direct_status}. PHP's built-in server ignores .htaccess,"
      " like nginx; on Apache it must be 403.")

# 8. Drafts and archived pieces are hidden from members
page, form = edit_form(admin, "/wp-admin/post-new.php?post_type=orchestra_piece")
draft_id = int(form["post_ID"])
admin.request("/wp-admin/post.php", data={**form, "post_title": "Secret Draft", "save": "Save Draft",
                                         "orchestra_new_parts[0][note]": "Flute"},
              files=[("orchestra_new_part_file[0]", horn2)])
draft_file = wp_eval(f'$l = Orchestra\\Library\\Plugin::instance()->library(); echo $l->sheetMusic($l->parts({draft_id})[0]->id)->id;')
status, _, _ = member.request(f"/wp-admin/admin-post.php?action=orchestra_library_download&file={draft_file}", output=target)
check(status == 404, "member cannot download sheet music of a draft")
status, _, _ = conductor.request(f"/wp-admin/admin-post.php?action=orchestra_library_download&file={draft_file}", output=target)
check(status == 200, "conductor can download sheet music of a draft")
_, _, body = conductor.request(f"{LIBRARY}&orchestra_archived=1")
check("Show archived" in body.decode() or "Hide archived" in body.decode(), "conductors can show archived pieces")
wp_eval(f'update_post_meta({piece_id}, "orchestra_library_archived", "1");')
_, _, body = member.request(f"/?page_id={library_page}")
check("Pirates" not in body.decode(), "archived piece is hidden in the library")
wp_eval(f'delete_post_meta({piece_id}, "orchestra_library_archived");')

# 9. Deletion is blocked while other plugins refer to a part
mu = os.path.join(WP_PATH, "wp-content/mu-plugins")
os.makedirs(mu, exist_ok=True)

# 8b. Archive hints given by other plugins (orchestra-projects) show for those who edit pieces
open(os.path.join(mu, "archive-hint.php"), "w").write(
    "<?php add_filter('orchestra_library_archive_hints', function ($h, $ids) {"
    f" return in_array({piece_id}, $ids, true) ? $h + [{piece_id} => 'Consider archiving this piece.'] : $h; }}, 10, 2);"
)
page = conductor.request(LIBRARY)[2].decode()
check("data-orchestra-hint" in page and "Consider archiving this piece." in page,
      "those who edit pieces see the archive hint in the list")
page = piece_form(conductor, piece_id)[0]
check("Consider archiving this piece." in page, "the piece editor shows the archive hint next to the title")
page = member.request(f"/?page_id={library_page}")[2].decode()
check("Pirates" in page and "data-orchestra-hint" not in page, "members do not see archive hints")
wp_eval(f'update_post_meta({piece_id}, "orchestra_library_archived", "1");')
page = conductor.request(f"{LIBRARY}&orchestra_archived=1")[2].decode()
check("Pirates" in page and "Consider archiving this piece." not in page, "archived pieces get no archive hint")
wp_eval(f'delete_post_meta({piece_id}, "orchestra_library_archived");')
os.remove(os.path.join(mu, "archive-hint.php"))
open(os.path.join(mu, "blocker.php"), "w").write(
    "<?php add_filter('orchestra_library_part_delete_blockers', function ($b, $id) {"
    f" return $id === {by_name['Horn 1']} ? [...$b, 'Assigned in Spring Concert 2027.'] : $b; }}, 10, 2);"
)
wp_eval(f'delete_post_meta({piece_id}, "_edit_lock");')
_, _, body = admin.request(f"/wp-admin/post.php?post={piece_id}&action=edit")
trash_link = html.unescape(re.search(r'href="([^"]*action=trash[^"]*)"', body.decode()).group(1))
status, _, body = admin.request(trash_link.replace(BASE, ""), follow=False)
check(status == 409 and "Assigned in Spring Concert 2027." in body.decode(), "trashing a referenced piece is blocked")
check(wp_eval(f'echo get_post_status({piece_id});') == "publish", "piece is still published")
_, _, body = save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                              f"orchestra_parts[{by_name['Horn 1']}][note]": "Horn 1",
                                              "orchestra_delete_part": str(by_name["Horn 1"])})
check("cannot be deleted" in body.decode() and len(parts_of(piece_id)) == 2, "deleting a referenced part is blocked")
os.remove(os.path.join(mu, "blocker.php"))

# Removing sheet music and deleting piece files with their buttons
page = piece_form(conductor, piece_id, "parts")[0] + piece_form(conductor, piece_id)[0]
check('name="orchestra_remove_part_file"' in page and 'name="orchestra_delete_piece_file"' in page
      and "[remove_file]" not in page and "orchestra_delete_piece_files[]" not in page,
      "sheet music and piece files are removed with buttons, not checkboxes")
current = {p["name"]: p for p in parts_of(piece_id)}
save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                 "orchestra_remove_part_file": str(current["Horn 1"]["id"])})
check(parts_of(piece_id)[1]["file"] is None and parts_of(piece_id)[0]["file"] == "horn2.pdf",
      "the remove button removes the sheet music of its part only")
score_id = wp_eval(f'foreach (Orchestra\\Library\\Plugin::instance()->library()->pieceFiles({piece_id}) as $f) {{ echo $f->id; }}')
save_piece(conductor, piece_id, {"orchestra_library_title": "Pirates of the Caribbean",
                                 "orchestra_delete_piece_file": score_id})
check(wp_eval(f'echo count(Orchestra\\Library\\Plugin::instance()->library()->pieceFiles({piece_id}));') == "0",
      "the delete button deletes the piece file")

wp_eval(f'wp_delete_post({piece_id}, true);')
check(parts_of(piece_id) == [], "deleting a piece deletes its parts")
remaining = [f for f in os.listdir(directory) if re.fullmatch(r"[0-9a-f-]{36}", f)]
check(len(remaining) == 1, f"deleting a piece deletes its files (remaining: {len(remaining)}, the draft's)")

# 9b. The private directory is checked (orchestra-core 0.13); PHP's web server ignores .htaccess like nginx
if wp_eval('echo class_exists("Orchestra\\\\Core\\\\Files\\\\PrivateDirectoryCheck") ? "yes" : "no";') == "yes":
    def site_health():
        return json.loads(wp_eval(
            'echo json_encode(Orchestra\\Core\\Files\\PrivateDirectoryCheck::siteHealthResult());'
        ))

    result = site_health()
    check(result["status"] == "critical" and "Sheet music" in result["description"]
          and "ORCHESTRA_LIBRARY_STORAGE_DIR" in result["description"],
          "Site Health reports a sheet music folder that can be downloaded")
    check(not [n for n in os.listdir(directory) if n.startswith("orchestra-check-")], "the test file is removed")
    page = admin.request("/wp-admin/")[2].decode(errors="replace")
    check("Private files can be downloaded without logging in" in page, "administrators see a notice")
    page = conductor.request(LIBRARY)[2].decode(errors="replace")
    check("Private files can be downloaded" not in page, "nobody else sees it")

    outside = os.path.join(WORK, "private-sheet-music")
    subprocess.run([WPC, "config", "set", "ORCHESTRA_LIBRARY_STORAGE_DIR", outside], capture_output=True, check=True)
    time.sleep(3)  # opcache of the web server revalidates wp-config.php every 2 seconds
    page = admin.request("/wp-admin/")[2].decode(errors="replace")
    check("Private files can be downloaded" not in page, "the notice disappears once the folder is moved")
    check(site_health()["status"] == "good", "a folder outside the web root is private")
    subprocess.run([WPC, "config", "delete", "ORCHESTRA_LIBRARY_STORAGE_DIR"], capture_output=True, check=True)
    time.sleep(3)
else:
    print("SKIP the private directory check needs orchestra-core 0.13")

# 10. Uninstall removes everything
subprocess.run([WPC, "plugin", "deactivate", "orchestra-library"], capture_output=True)
subprocess.run([WPC, "plugin", "uninstall", "orchestra-library"], capture_output=True)
tables = wp_eval('global $wpdb; echo json_encode($wpdb->get_col("SHOW TABLES LIKE \'%orchestra_library%\'"));')
check(tables == "[]", f"uninstall drops tables: {tables}")
check(not os.path.exists(directory), "uninstall removes the storage directory")
check(wp_eval('echo count(get_posts(["post_type" => "orchestra_piece", "post_status" => "any", "numberposts" => -1]));') == "0",
      "uninstall deletes pieces")
check(wp_eval('echo json_encode([get_option("orchestra_library_schema_version"), get_option("orchestra_library_storage_suffix"), get_option("orchestra_library_instruments")]);') == "[false,false,false]",
      "uninstall deletes options")

print(f"\n{len(failures)} failure(s)")
sys.exit(1 if failures else 0)
