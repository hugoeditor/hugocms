#!/usr/bin/env python3
"""hugo-inkrement — inkrementeller Hugo-Bau über --renderSegments.

Rendert nur neue und geänderte Seiten samt der Seiten, die von ihnen abhängen,
und lässt alle übrigen Ausgabedateien unberührt. Beschreibung, Grenzen und
Einstellungen: README.md im selben Verzeichnis.

Nur Standardbibliothek, Python ab 3.8. Hugo ab 0.124 (Segments).
"""
import argparse
import fcntl
import fnmatch
import glob as globmod
import hashlib
import json
import os
import re
import secrets
import shutil
import sqlite3
import subprocess
import sys
import time
from datetime import datetime, timezone
from urllib.parse import unquote, urlparse

TOOL_VERSION = "1"
TOOL_DIR = os.path.dirname(os.path.abspath(__file__))
SEGMENTS_SINCE = (0, 124, 0)
MATRIX_SINCE = (0, 153, 0)   # sites.matrix ersetzt lang
MANIFEST_EXT = "hugoinkrement"
PAGE_EXT = {"md", "markdown", "mdown", "html", "htm", "adoc", "asciidoc", "ad", "rst", "org", "pandoc", "pdc"}
CONFIG_NAMES = ["hugo.toml", "hugo.yaml", "hugo.yml", "hugo.json",
                "config.toml", "config.yaml", "config.yml", "config.json"]
SKIP_DIRS = {".git", "node_modules", ".hugo-inkrement"}
# Seitenarten ohne logischen Pfad; als Regel wählbar
SPECIAL_KINDS = {"sitemap": ["sitemap", "sitemapindex"], "404": ["404"], "robots": ["robotstxt"]}
DATE_KEYS = r"publishdate|pubdate|published|date|expirydate|unpublishdate"
DEFAULTS = {
    # Was mitgerendert wird, wenn sich nur der Text einer Seite ändert …
    "rules": {
        "body": ["self", "ancestors", "terms"],
        # … und wenn sich Kopfdaten ändern, die Seite neu ist oder wegfällt
        "meta": ["self", "translations", "ancestors", "terms", "taxonomies", "sitemap", "404"],
    },
    "always": [],               # Pfadmuster, die bei jedem Lauf mit Änderungen mitgerendert werden
    # Teure Listenseiten nicht bei jeder Änderung rendern, sondern gesammelt: logische
    # Pfade ("/", "/produkt") oder Seitenarten ("kind:sitemap"). 0 Sekunden = aus.
    "defer_paths": [],
    "defer_seconds": 0,
    "max_patterns": 3000,       # darüber: vollständiger Bau
    "max_ratio": 0.4,           # Anteil geänderter Inhaltsdateien, ab dem vollständig gebaut wird
    "mass_delete_ratio": 0.25,  # Schutz: mehr veraltete Ausgabedateien werden nicht gelöscht
    "global_ignore": [],        # Muster (relativ zum Projekt), die nie einen Vollbau auslösen
    "global_ignore_added": [],  # Muster, bei denen NEUE Dateien keinen Vollbau auslösen
    "extra_global": [],         # weitere Dateien/Verzeichnisse, deren Änderung einen Vollbau auslöst
    "hugo_args": [],            # zusätzliche Schalter für Hugo, z. B. ["--minify"]
    "verify_ignore": [],        # reguläre Ausdrücke; passende Zeilen zählen beim Vergleich nicht
}


class Fail(Exception):
    def __init__(self, msg, code=1):
        super().__init__(msg)
        self.code = code


def log(msg=""):
    print(msg, flush=True)


def sha_file(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for block in iter(lambda: f.read(1 << 20), b""):
            h.update(block)
    return h.hexdigest()


def go_duration(text):
    """Go-Dauer ("1m2.5s", "20.8ms", "6.4µs") in Sekunden."""
    total = 0.0
    for num, unit in re.findall(r"([\d.]+)(ns|µs|us|ms|s|m|h)", text):
        total += float(num) * {"ns": 1e-9, "µs": 1e-6, "us": 1e-6, "ms": 1e-3, "s": 1, "m": 60, "h": 3600}[unit]
    return total


def glob_escape(path):
    return re.sub(r"([\\*?\[\]{}])", r"\\\1", path)


def split_front_matter(data):
    """Trennt die Kopfdaten rein textlich ab. Rückgabe: (kopf, gefunden)."""
    head = data[:3]
    if head in (b"---", b"+++"):
        m = re.search(rb"\r?\n" + re.escape(head) + rb"[ \t]*(\r?\n|$)", data[3:])
        if m:
            return data[: 3 + m.end()], True
    elif data[:1] == b"{":
        try:
            _, end = json.JSONDecoder().raw_decode(data.decode("utf-8", "replace"))
            return data.decode("utf-8", "replace")[:end].encode(), True
        except ValueError:
            pass
    return b"", False


def front_matter_dates(front, tz_utc_offset=0):
    """Datumswerte der zeitgesteuerten Schlüssel als Unix-Zeit (soweit lesbar)."""
    out = []
    text = front.decode("utf-8", "replace")
    for m in re.finditer(r'(?im)^\s*"?(?:%s)"?\s*[:=]\s*["\']?([0-9][0-9T:.+\-Z ]{7,34})' % DATE_KEYS, text):
        raw = m.group(1).strip().replace("Z", "+00:00")
        raw = re.sub(r"^(\d{4}-\d\d-\d\d) ", r"\1T", raw)
        try:
            d = datetime.fromisoformat(raw)
        except ValueError:
            continue
        if d.tzinfo is None:
            d = d.replace(tzinfo=timezone.utc)
            out.append(int(d.timestamp()) - tz_utc_offset)
        else:
            out.append(int(d.timestamp()))
    return out


class State:
    """Bauzustand in SQLite. Geschrieben wird nur über commit()."""

    def __init__(self, path, readonly=False):
        self.path = path
        self.db = sqlite3.connect(path, isolation_level=None)
        self.db.execute("PRAGMA journal_mode=DELETE")
        if not readonly:
            self.db.executescript("""
                CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY, v TEXT);
                CREATE TABLE IF NOT EXISTS files(path TEXT PRIMARY KEY, cls TEXT, size INT, mtime INT,
                    sha TEXT, fm TEXT, due INT, aux TEXT);
                CREATE INDEX IF NOT EXISTS files_due ON files(due) WHERE due IS NOT NULL;
                CREATE TABLE IF NOT EXISTS pages(lang TEXT, path TEXT, kind TEXT, file TEXT, exp INT, data TEXT);
                CREATE INDEX IF NOT EXISTS pages_file ON pages(file);
                CREATE INDEX IF NOT EXISTS pages_exp ON pages(exp) WHERE exp IS NOT NULL;
                CREATE TABLE IF NOT EXISTS outs(file TEXT PRIMARY KEY);
            """)

    def meta(self, key, default=None):
        row = self.db.execute("SELECT v FROM meta WHERE k=?", (key,)).fetchone()
        return json.loads(row[0]) if row else default

    def set_meta(self, key, value):
        self.db.execute("INSERT OR REPLACE INTO meta VALUES(?,?)", (key, json.dumps(value)))


class Build:
    def __init__(self, args):
        self.a = args
        self.src = os.path.abspath(args.source)
        if not os.path.isdir(self.src):
            raise Fail("Quellverzeichnis fehlt: %s" % self.src, 2)
        self.state_dir = os.path.abspath(args.state_dir or os.path.join(self.src, ".hugo-inkrement"))
        self.cfg = dict(DEFAULTS)
        cfg_file = args.settings or os.path.join(self.src, "hugo-inkrement.json")
        if os.path.isfile(cfg_file):
            with open(cfg_file, encoding="utf-8") as f:
                user = json.load(f)
            unknown = set(user) - set(DEFAULTS)
            if unknown:
                raise Fail("Unbekannte Einstellung in %s: %s" % (cfg_file, ", ".join(sorted(unknown))), 2)
            self.cfg.update(user)
            self.cfg["rules"] = dict(DEFAULTS["rules"], **user.get("rules", {}))
        elif args.settings:
            raise Fail("Einstellungsdatei fehlt: %s" % cfg_file, 2)
        self.hugo = self.find_hugo()
        self.config_name = next((n for n in CONFIG_NAMES if os.path.isfile(os.path.join(self.src, n))), None)
        if self.config_name is None:
            raise Fail("Keine Konfigurationsdatei im Projektstamm (hugo.toml, config.json …). "
                       "Projekte, die nur config/_default/ nutzen, werden nicht unterstützt.", 2)
        self.t0 = time.time()
        self.stats = {}
        self.hugo_runs = []
        self.warnings = []
        self.changed_files = []

    # ── Umgebung ────────────────────────────────────────────────────────

    def find_hugo(self):
        cands = [self.a.hugo, os.environ.get("HUGO_INKREMENT_HUGO"), os.path.join(self.src, "hugo", "hugo"),
                 shutil.which("hugo")]
        for c in cands:
            if c and os.path.isfile(c) and os.access(c, os.X_OK):
                return os.path.abspath(c)
        raise Fail("Hugo nicht gefunden — mit --hugo angeben.", 2)

    def exec_capture(self, argv):
        p = subprocess.run(argv, cwd=self.src, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        return p.returncode, p.stdout.decode("utf-8", "replace")

    def load_site_config(self, st):
        """Hugo-Fassung und aufgelöste Konfiguration; neu abgefragt nur bei Änderung."""
        hs = os.stat(self.hugo)
        key_parts = [self.hugo, str(hs.st_size), str(hs.st_mtime_ns), TOOL_VERSION, sha_file(os.path.abspath(__file__))]
        for root, _, names in os.walk(os.path.join(TOOL_DIR, "layouts")):
            key_parts += [sha_file(os.path.join(root, n)) for n in sorted(names)]
        files = [os.path.join(self.src, n) for n in CONFIG_NAMES + ["go.mod", "go.sum"]]
        cdir = os.path.join(self.src, "config")
        if os.path.isdir(cdir):
            for root, _, names in os.walk(cdir):
                files += [os.path.join(root, n) for n in sorted(names)]
        self.config_files = [f for f in files if os.path.isfile(f)]
        for f in self.config_files:
            key_parts.append(f + ":" + sha_file(f))
        key = hashlib.sha256("\n".join(key_parts).encode()).hexdigest()
        cached = st.meta("site_config") if st else None
        if cached and cached["key"] == key:
            self.site = cached
            self.config_changed = False
            return
        self.config_changed = cached is not None
        code, out = self.exec_capture([self.hugo, "version"])
        m = re.search(r"v(\d+)\.(\d+)\.(\d+)", out)
        if code != 0 or not m:
            raise Fail("Hugo-Fassung nicht lesbar: %s" % out.strip(), 2)
        version = [int(x) for x in m.groups()]
        if tuple(version) < SEGMENTS_SINCE:
            raise Fail("Hugo %s kennt --renderSegments nicht (nötig: ab 0.124)." % ".".join(map(str, version)), 2)
        p = subprocess.run([self.hugo, "config", "-s", self.src, "--format", "json"], cwd=self.src,
                           stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        try:
            conf = json.loads(p.stdout.decode("utf-8", "replace"))
        except ValueError:
            raise Fail("hugo config fehlgeschlagen:\n" + p.stderr.decode("utf-8", "replace")[-2000:], 2)
        low = {k.lower(): v for k, v in conf.items()}
        outputs = {k.lower(): v for k, v in (low.get("outputs") or {}).items()}
        pag = low.get("pagination") or {}
        themes = low.get("theme") or []
        self.site = {
            "key": key, "version": version,
            "mounts": (low.get("module") or {}).get("mounts") or [],
            "home_outputs": outputs.get("home") or ["html", "rss"],
            "publishdir": low.get("publishdir") or "public",
            "languages": sorted((low.get("languages") or {}).keys()),
            "pager_path": pag.get("path") or low.get("paginatepath") or "page",
            "themes": [themes] if isinstance(themes, str) else list(themes),
            "themesdir": low.get("themesdir") or "themes",
            "timezone": low.get("timezone") or "",
        }
        if not self.site["mounts"]:
            raise Fail("hugo config nennt keine Mounts — diese Hugo-Fassung wird nicht unterstützt.", 2)

    def abs(self, p):
        return os.path.normpath(p if os.path.isabs(p) else os.path.join(self.src, p))

    def rel(self, p):
        return os.path.relpath(p, self.src)

    # ── Dateien erfassen ────────────────────────────────────────────────

    def roots(self):
        """(klasse, quelle, ziel, sprache) je überwachtem Verzeichnis."""
        out = []
        for m in self.site["mounts"]:
            target = (m.get("target") or "").strip("/")
            top = target.split("/")[0]
            cls = {"content": "c", "static": "s"}.get(top, "g")
            if top == "archetypes":
                continue
            out.append((cls, self.abs(m.get("source") or ""), target, m.get("lang") or ""))
        for t in self.site["themes"]:
            # Go-Module (Pfad mit Punkt im ersten Teil) liegen nicht unter themes/
            out.append(("g", self.abs(os.path.join(self.site["themesdir"], t)), "", ""))
        for f in self.config_files:
            out.append(("g", f, "", ""))
        for e in self.cfg["extra_global"]:
            out.append(("g", self.abs(e), "", ""))
        return out

    def scan(self):
        """Aktueller Dateibestand: pfad -> [klassen, size, mtime, aux]."""
        cur = {}
        self.content_roots = []
        for cls, source, target, lang in self.roots():
            if cls == "c":
                self.content_roots.append((source, target, lang))
            if os.path.isfile(source):
                self._add(cur, cls, source, os.stat(source), "")
                continue
            if not os.path.isdir(source):
                continue
            stack = [source]
            while stack:
                d = stack.pop()
                try:
                    it = os.scandir(d)
                except OSError:
                    continue
                with it:
                    for e in it:
                        if e.is_dir(follow_symlinks=True):
                            if e.name not in SKIP_DIRS:
                                stack.append(e.path)
                        elif e.is_file(follow_symlinks=True):
                            aux = ""
                            if cls == "s":
                                sub = target.split("/", 1)[1] if "/" in target else ""
                                aux = os.path.normpath(os.path.join(sub, os.path.relpath(e.path, source)))
                            self._add(cur, cls, e.path, e.stat(), aux)
        self.content_roots.sort(key=lambda r: -len(r[0]))
        return cur

    @staticmethod
    def _add(cur, cls, path, st, aux):
        rec = cur.get(path)
        if rec is None:
            cur[path] = [cls, st.st_size, st.st_mtime_ns, aux]
        else:
            if cls not in rec[0]:
                rec[0] = "".join(sorted(rec[0] + cls))
            rec[3] = rec[3] or aux

    def matches(self, path, patterns):
        r = self.rel(path)
        return any(fnmatch.fnmatch(r, p) for p in patterns)

    def diff(self, st, cur):
        """Vergleicht Bestand und Zustand. Liefert Änderungslisten und die zu schreibenden Datensätze."""
        old = {r[0]: r[1:] for r in st.db.execute("SELECT path, cls, size, mtime, sha, fm, aux FROM files")}
        ch = {"new": [], "body": [], "meta": [], "deleted": [], "static": [], "static_deleted": [],
              "global": [], "unchanged": 0}
        upserts = {}
        rehash = self.a.rehash
        for path, (cls, size, mtime, aux) in cur.items():
            o = old.get(path)
            is_c, is_g = "c" in cls, "g" in cls
            if o and not rehash and o[1] == size and o[2] == mtime and o[0] == cls:
                if is_c:
                    ch["unchanged"] += 1
                continue
            sha = fm = None
            due = None
            if is_c:
                with open(path, "rb") as f:
                    data = f.read()
                sha = hashlib.sha256(data).hexdigest()
                front, found = split_front_matter(data)
                fm = hashlib.sha256(front).hexdigest() if found else sha
                future = [d for d in front_matter_dates(front) if d > self.t0]
                due = min(future) if future else None
            elif is_g and o is not None:
                sha = sha_file(path)   # nur bei geändertem Stat; Erstaufnahme bleibt ohne Hash
            upserts[path] = (path, cls, size, mtime, sha, fm, due, aux)
            if o is None:
                if is_c:
                    ch["new"].append(path)
                if is_g and not self.matches(path, self.cfg["global_ignore"]) \
                        and not self.matches(path, self.cfg["global_ignore_added"]):
                    ch["global"].append("neu: " + self.rel(path))
                if cls == "s":
                    ch["static"].append(path)
                continue
            same = sha is not None and o[3] == sha
            if is_c:
                if same:
                    ch["unchanged"] += 1
                else:
                    ch["meta" if o[4] != fm else "body"].append(path)
            if is_g and not same and not self.matches(path, self.cfg["global_ignore"]):
                ch["global"].append("geändert: " + self.rel(path))
            if cls == "s":
                ch["static"].append(path)
        deleted_rows = []
        for path, o in old.items():
            if path in cur:
                continue
            deleted_rows.append(path)
            if "c" in o[0]:
                ch["deleted"].append(path)
            if "g" in o[0] and not self.matches(path, self.cfg["global_ignore"]):
                ch["global"].append("gelöscht: " + self.rel(path))
            if "s" in o[0] and o[5]:
                ch["static_deleted"].append((o[5], o[1]))
        # zeitgesteuert fällig: Datum in den Kopfdaten ist seit dem letzten Lauf erreicht
        ch["due"] = []
        for (path,) in st.db.execute("SELECT path FROM files WHERE due IS NOT NULL AND due<=?", (int(self.t0),)):
            if path in cur and path not in upserts:
                ch["due"].append(path)
        last = st.meta("last_success", 0)
        for (path,) in st.db.execute("SELECT DISTINCT file FROM pages WHERE exp IS NOT NULL AND exp<=? AND exp>?",
                                     (int(self.t0), int(last))):
            if path in cur and path not in upserts and path not in ch["due"]:
                ch["due"].append(path)
        self.total_content = sum(1 for v in cur.values() if "c" in v[0])
        return ch, upserts, deleted_rows

    # ── Plan ────────────────────────────────────────────────────────────

    def derive_page(self, path):
        """Logischer Pfad und Sprache einer Inhaltsdatei, die Hugo noch nicht gemeldet hat."""
        for source, target, lang in self.content_roots:
            if path == source or path.startswith(source + os.sep):
                relp = os.path.relpath(path, source).replace(os.sep, "/")
                sub = target.split("/", 1)[1] if "/" in target else ""
                parts = [p for p in (sub + "/" + relp).split("/") if p]
                name = parts.pop()
                stem, ext = os.path.splitext(name)
                is_page = ext[1:].lower() in PAGE_EXT
                if is_page:
                    cand = stem.rsplit(".", 1)
                    if len(cand) == 2 and cand[1].lower() in [l.lower() for l in self.site["languages"]]:
                        stem, lang = cand[0], cand[1].lower()
                    if stem not in ("index", "_index"):
                        parts.append(stem)
                logical = "/" + "/".join(parts).lower().replace(" ", "-")
                return logical, lang, is_page
        return None, "", False

    def expand(self, plan, tokens, lang, path, terms, translations):
        """Trägt die Pfadmuster einer betroffenen Seite nach den Regeln in den Plan ein."""
        if len(self.site["languages"]) < 2:
            lang = ""
        own = plan.setdefault(lang, set())
        parts = [p for p in path.split("/") if p]
        parent = "/" + "/".join(parts[:-1])
        for t in tokens:
            if t == "self":
                own.add(glob_escape(path))
            elif t == "translations":
                plan.setdefault("", set()).update(glob_escape(p) for p in [path] + list(translations))
            elif t == "ancestors":
                for i in range(len(parts)):
                    own.add(glob_escape("/" + "/".join(parts[:i])))
            elif t == "parent":
                own.add(glob_escape(parent))
            elif t == "home":
                own.add("/")
            elif t == "terms":
                own.update(glob_escape(p) for p in terms)
            elif t == "taxonomies":
                own.update(glob_escape(p.rsplit("/", 1)[0] or "/") for p in terms)
            elif t == "section" and parts:
                own.update([glob_escape("/" + parts[0]), glob_escape("/" + parts[0]) + "/**"])
            elif t == "siblings":
                if parent == "/":
                    return "Regel „siblings“ auf oberster Ebene"
                own.add(glob_escape(parent) + "/**")
            elif t in SPECIAL_KINDS:
                plan.setdefault("#kinds", set()).update(SPECIAL_KINDS[t])
            elif t == "all":
                return "Regel „all“"
            elif t not in ("section", "siblings"):
                raise Fail("Unbekannte Regel: %s" % t, 2)
        return None

    def pages_of(self, st, path):
        rows = st.db.execute("SELECT lang, path, data FROM pages WHERE file=?", (path,)).fetchall()
        return [(r[0], r[1], json.loads(r[2])) for r in rows]

    def owner_file(self, st, path):
        """Bündel, zu dem eine Nicht-Seiten-Datei gehört (Blatt- oder Zweigbündel)."""
        d = os.path.dirname(path)
        first = True
        while any(d == r[0] or d.startswith(r[0] + os.sep) for r in self.content_roots):
            pat = "index.%" if not first else "%index.%"
            for (f,) in st.db.execute("SELECT file FROM pages WHERE file LIKE ? ESCAPE '\\'",
                                      (d.replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_")
                                       + os.sep + pat,)):
                base = os.path.basename(f)
                if os.path.dirname(f) != d:
                    continue
                if base.startswith("index.") or (first and base.startswith("_index.")):
                    return f
            first = False
            d = os.path.dirname(d)
        return None

    def make_plan(self, st, ch):
        plan = {}
        self.changed_files = []   # (datei, regel) für die Nachprüfung
        full = None
        rules = self.cfg["rules"]
        for kind, rule in (("new", "meta"), ("meta", "meta"), ("deleted", "meta"), ("due", "meta"), ("body", "body")):
            for path in ch[kind]:
                pages = self.pages_of(st, path)
                if not pages and kind != "deleted":
                    logical, lang, is_page = self.derive_page(path)
                    if logical is None:
                        continue
                    if not is_page:
                        owner = self.owner_file(st, path)
                        pages = self.pages_of(st, owner) if owner else []
                    if not pages:
                        pages = [(lang, logical, {})]
                if kind != "deleted":
                    self.changed_files.append((path, rule))
                for lang, logical, data in pages:
                    full = full or self.expand(plan, rules[rule], lang, logical, data.get("m", []), data.get("r", []))
        return plan, full

    @staticmethod
    def plan_size(plan):
        return sum(len(v) for v in plan.values())

    @staticmethod
    def covered(plan, lang, pattern):
        for key in ("", lang):
            pats = plan.get(key, ())
            if pattern in pats:
                return True
            for p in pats:
                if p.endswith("/**") and pattern.startswith(p[:-2]):
                    return True
        return False

    # ── Hugo ────────────────────────────────────────────────────────────

    def write_run_config(self, plan, token, dest_static=True):
        mounts = [m for m in self.site["mounts"] if dest_static or (m.get("target") or "").split("/")[0] != "static"]
        mounts = mounts + [{"source": os.path.join(TOOL_DIR, "layouts"), "target": "layouts"}]
        conf = {
            "module": {"mounts": mounts},
            # Eigener Medientyp mit eigener Endung: Mit application/json nähme Hugo die
            # Manifest-Vorlage ersatzweise für ein JSON-Format der Startseite, das keine
            # eigene Vorlage hat — das Manifest stünde dann als index.json im Ziel.
            "mediaTypes": {"application/x-hugoinkrement": {"suffixes": [MANIFEST_EXT]}},
            "outputFormats": {"hugoinkrement": {"mediaType": "application/x-hugoinkrement", "baseName": token,
                                                "isPlainText": True, "notAlternative": True}},
            "outputs": {"home": list(self.site["home_outputs"]) + ["hugoinkrement"]},
        }
        names = []
        if plan is not None:
            matrix = tuple(self.site["version"]) >= MATRIX_SINCE
            segs = {"hi_manifest": {"includes": [{"kind": "home", "output": "hugoinkrement"}]}}
            if plan.get("#kinds"):
                segs["hi_kinds"] = {"includes": [{"kind": "{" + ",".join(sorted(plan["#kinds"])) + "}"}]}
            for lang, pats in plan.items():
                if not pats or lang == "#kinds":
                    continue
                name = "hi_" + (re.sub(r"[^a-z0-9]", "_", lang.lower()) or "all")
                # Genau EIN Eintrag je Segment, die Pfade als Aufzählung: Mehrere Einträge
                # mit je zwei Feldern (Pfad und Sprache) wertet Hugo 0.164/0.170 nicht
                # zuverlässig aus — geplante Seiten blieben dann ungerendert.
                e = {"path": "{" + ",".join(p.replace(",", "\\,") for p in sorted(pats)) + "}"}
                if lang:
                    if matrix:
                        e["sites"] = {"matrix": {"languages": [lang]}}
                    else:
                        e["lang"] = lang
                segs[name] = {"includes": [e]}
            conf["segments"] = segs
            names = sorted(segs)
        path = os.path.join(self.state_dir, "run-%s.json" % token)
        with open(path, "w", encoding="utf-8") as f:
            json.dump(conf, f, ensure_ascii=False)
        return path, names

    def run_hugo(self, plan, dest, label, dest_static=True):
        """Ein Hugo-Lauf. plan=None: vollständig. Liefert die Manifestzeilen."""
        token = "hugoinkrement-" + secrets.token_hex(8)
        conf, names = self.write_run_config(plan, token, dest_static)
        argv = [self.hugo, "-s", self.src, "-d", dest, "--config", self.config_name + "," + conf, "--logLevel", "info"]
        if names:
            argv += ["--renderSegments", ",".join(names)]
        argv += list(self.cfg["hugo_args"]) + list(self.a.hugo_args)
        t = time.time()
        since_ns = time.time_ns() - 2_000_000_000
        try:
            code, out = self.exec_capture(argv)
        finally:
            os.unlink(conf)
        if os.path.isdir(dest):
            self.check_leak(dest, since_ns)
        run = {"label": label, "seconds": time.time() - t, "exit": code, "patterns": self.plan_size(plan) if plan else 0}
        for line in out.splitlines():
            m = re.search(r"build:\s+step (process|assemble) duration (\S+)", line)
            if m:
                run[m.group(1)] = go_duration(m.group(2))
            m = re.search(r"build:\s+step render pages (\d+) content (\d+) duration (\S+)", line)
            if m:
                run["pages"], run["content"], run["render"] = int(m.group(1)), int(m.group(2)), go_duration(m.group(3))
        self.hugo_runs.append(run)
        manifests = []
        for depth in ("", "*", os.path.join("*", "*")):
            manifests += globmod.glob(os.path.join(globmod.escape(dest), depth, token + "." + MANIFEST_EXT))
        lines = []
        for mf in manifests:
            with open(mf, encoding="utf-8") as f:
                lines += [json.loads(l) for l in f if l.strip()]
            os.unlink(mf)
        notes = [l for l in out.splitlines() if re.match(r"\s*(WARN|ERROR)", l)]
        if code != 0:
            tail = [l for l in out.splitlines() if not l.startswith("INFO")][-40:]
            raise Fail("Hugo-Lauf (%s) fehlgeschlagen, Code %d:\n%s" % (label, code, "\n".join(tail)))
        for n in notes[:10]:
            self.warnings.append("Hugo: " + n.strip()[:300])
        if not any(l.get("t") == "site" for l in lines):
            raise Fail("Hugo hat kein Manifest geschrieben (%s) — Lauf gilt als fehlgeschlagen." % label)
        return lines

    def check_leak(self, dest, since_ns):
        """Schutz: Das Manifest darf unter keinem anderen Namen im Ziel stehen.

        Geprüft werden die in diesem Lauf geschriebenen Dateien im Ziel und in
        dessen Unterverzeichnissen erster Ebene (dort liegen die Startseiten
        der Sprachen)."""
        dirs = [dest]
        try:
            dirs += [e.path for e in os.scandir(dest) if e.is_dir(follow_symlinks=False)]
        except OSError:
            return
        for d in dirs:
            try:
                entries = [e for e in os.scandir(d) if e.is_file(follow_symlinks=False)]
            except OSError:
                continue
            for e in entries:
                if e.stat().st_mtime_ns < since_ns or e.name.endswith("." + MANIFEST_EXT):
                    continue
                with open(e.path, "rb") as f:
                    head = f.read(300)
                if head.startswith(b'{"') and b'"t":"site"' in head and b'"menus"' in head:
                    os.unlink(e.path)
                    raise Fail("Hugo hat das Manifest als %s ins Ziel geschrieben; die Datei wurde entfernt. "
                               "Lauf gilt als fehlgeschlagen." % os.path.relpath(e.path, dest))

    @staticmethod
    def out_files(base_path, page):
        files = []
        for o in page.get("o", []):
            u = unquote(o["u"])
            if base_path != "/" and u.startswith(base_path):
                u = "/" + u[len(base_path):]
            if u.endswith("/"):
                u += "index." + (o.get("s") or "html")
            files.append(os.path.normpath(u.lstrip("/")))
        for a in page.get("a", []):
            a = unquote(a)
            if a.startswith("/"):
                if a.endswith("/") or "." not in os.path.basename(a):
                    a = a.rstrip("/") + "/index.html"
                files.append(os.path.normpath(a.lstrip("/")))
        return [f for f in files if f and not f.startswith("..") and not f.endswith("." + MANIFEST_EXT)]

    def parse_manifest(self, lines):
        """Manifestzeilen -> Seitenliste [(lang, path, kind, file, exp, data, outs)] und Fingerabdruck."""
        pages, base, menus = [], "/", []
        for l in lines:
            if l.get("t") == "site":
                base = urlparse(l.get("base") or "/").path or "/"
                if not base.endswith("/"):
                    base += "/"
                menus.append(l["lang"] + ":" + l.get("menus", "") + ":" + ",".join(l.get("taxes") or []))
                continue
            data = {k: l[k] for k in ("m", "r") if k in l}
            pages.append((l.get("l", ""), l["p"], l.get("k", ""), l.get("f"), l.get("x"), data, self.out_files(base, l)))
        return pages, hashlib.sha256("|".join(sorted(menus)).encode()).hexdigest()

    # ── Ablauf ──────────────────────────────────────────────────────────

    def run(self):
        os.makedirs(self.state_dir, exist_ok=True)
        gi = os.path.join(self.state_dir, ".gitignore")
        if not os.path.exists(gi):
            with open(gi, "w") as f:
                f.write("*\n")
        lock = open(os.path.join(self.state_dir, "lock"), "w")
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | (0 if self.a.wait else fcntl.LOCK_NB))
        except OSError:
            raise Fail("Ein anderer Lauf ist aktiv (Sperre %s)." % lock.name, 75)
        st = State(os.path.join(self.state_dir, "state.sqlite"))
        self.load_site_config(st)
        self.dest = os.path.abspath(self.a.destination or self.abs(self.site["publishdir"]))
        if self.a.verify:
            return self.verify(st)
        if self.a.status:
            return self.status(st)

        cur = self.scan()
        ch, upserts, deleted_rows = self.diff(st, cur)
        first = st.meta("last_success") is None
        pending = st.meta("pending")
        reasons = []
        if self.a.full:
            reasons.append("angefordert (--full)")
        if first:
            reasons.append("kein Bauzustand vorhanden (erster Lauf)")
        elif st.meta("dest") != self.dest:
            reasons.append("anderes Zielverzeichnis als beim letzten Lauf")
        elif not os.path.isdir(self.dest):
            reasons.append("Zielverzeichnis fehlt")
        if self.config_changed:
            reasons.append("Konfiguration, Hugo-Fassung oder Werkzeug geändert")
        if ch["global"] and not first:
            reasons.append("globale Abhängigkeit geändert (%d): %s" % (len(ch["global"]), "; ".join(ch["global"][:5])))
        if pending == "full":
            reasons.append("vorheriger vollständiger Lauf nicht abgeschlossen")
        n_changed = len(ch["new"]) + len(ch["body"]) + len(ch["meta"]) + len(ch["deleted"]) + len(ch["due"])
        plan = None
        if not reasons:
            plan, full = self.make_plan(st, ch)
            if isinstance(pending, dict):
                for lang, pats in pending.items():
                    plan.setdefault(lang, set()).update(pats)
            if full:
                reasons.append(full)
            elif self.total_content and n_changed / max(self.total_content, 1) > self.cfg["max_ratio"]:
                reasons.append("%d von %d Inhaltsdateien geändert (über max_ratio)" % (n_changed, self.total_content))
            elif self.plan_size(plan) > self.cfg["max_patterns"]:
                reasons.append("%d Pfadmuster (über max_patterns)" % self.plan_size(plan))
        full_build = bool(reasons)
        self.stats.update(total=self.total_content, new=len(ch["new"]), changed=len(ch["body"]) + len(ch["meta"]),
                          deleted=len(ch["deleted"]), due=len(ch["due"]), unchanged=ch["unchanged"],
                          static=len(ch["static"]) + len(ch["static_deleted"]), reasons=reasons,
                          mode="vollständig" if full_build else "inkrementell")
        if plan is not None and self.cfg["always"] and n_changed:
            plan.setdefault("", set()).update(self.cfg["always"])
        # Zurückstellen: teure Listenseiten erst rendern, wenn die Frist seit der
        # ersten Zurückstellung abgelaufen ist (oder --flush / vollständiger Bau)
        stored = st.meta("deferred") or {}
        self.held = {k: set(v) for k, v in (stored.get("plan") or {}).items()}
        self.held_since = stored.get("since")
        self.defer_on = plan is not None and self.cfg["defer_seconds"] > 0 and not self.a.flush
        self.defer_set = {glob_escape(x) for x in self.cfg["defer_paths"] if not x.startswith("kind:")}
        self.defer_kinds = {x[5:] for x in self.cfg["defer_paths"] if x.startswith("kind:")}
        if plan is None:
            self.held, self.held_since = {}, None   # der vollständige Bau erledigt sie mit
        else:
            if self.defer_on:
                for lang, pats in plan.items():
                    hit = pats & (self.defer_kinds if lang == "#kinds" else self.defer_set)
                    if hit:
                        self.held.setdefault(lang, set()).update(hit)
                        pats -= hit
                if self.plan_size(self.held) and self.held_since is None:
                    self.held_since = self.t0
            if self.plan_size(self.held) and (not self.defer_on
                                              or self.t0 - self.held_since >= self.cfg["defer_seconds"]):
                for lang, pats in self.held.items():
                    plan.setdefault(lang, set()).update(pats)
                self.stats["deferred_flushed"] = self.plan_size(self.held)
                self.held, self.held_since, self.defer_on = {}, None, False
        if self.plan_size(self.held):
            self.stats["deferred"] = self.plan_size(self.held)
            self.stats["deferred_due"] = self.held_since + self.cfg["defer_seconds"]
        nothing = (not full_build and n_changed == 0 and not ch["static"] and not ch["static_deleted"]
                   and not pending and not self.plan_size(plan))
        if nothing:
            # nur Stat-Werte (z. B. touch) nachtragen, damit nicht jedes Mal neu gehasht wird
            if not self.a.dry_run:
                self.commit_files(st, upserts, deleted_rows)
            self.stats["mode"] = "nichts zu tun"
            return self.summary(0)
        self.stats["patterns"] = self.plan_size(plan) if plan else 0
        if self.a.dry_run:
            self.stats["mode"] += " (Probelauf, nichts ausgeführt)"
            self.stats["plan"] = {k or "alle Sprachen": sorted(v)[:40] for k, v in (plan or {}).items() if v}
            return self.summary(0)

        # Merker für die Wiederholung: bleibt stehen, falls dieser Lauf scheitert
        st.set_meta("pending", "full" if full_build else {k: sorted(v) for k, v in plan.items()})
        os.makedirs(self.dest, exist_ok=True)
        marker = os.path.join(self.state_dir, "marker")
        with open(marker, "w"):
            pass
        t_start = os.stat(marker).st_mtime_ns

        lines = self.run_hugo(None if full_build else plan, self.dest, "vollständig" if full_build else "inkrementell")
        pages, fingerprint = self.parse_manifest(lines)

        if not full_build:
            # Nachprüfung gegen Hugos eigene Angaben: neue Terme, abweichende Pfade, Menüs
            if fingerprint != st.meta("fingerprint"):
                reasons.append("Menüs, Sprachen oder Taxonomien geändert")
                self.stats["mode"] = "vollständig (nach inkrementellem Lauf)"
                full_build = True
                st.set_meta("pending", "full")
                lines = self.run_hugo(None, self.dest, "vollständig")
                pages, fingerprint = self.parse_manifest(lines)
            else:
                by_file = {}
                for p in pages:
                    if p[3]:
                        by_file.setdefault(p[3], []).append(p)
                need = {}
                for path, rule in self.changed_files:
                    for lang, logical, _k, _f, _x, data, _o in by_file.get(path, []):
                        self.expand(need, self.cfg["rules"][rule], lang, logical, data.get("m", []), data.get("r", []))
                missing = {}
                for lang, pats in need.items():
                    for p in pats:
                        if self.defer_on and p in (self.defer_kinds if lang == "#kinds" else self.defer_set):
                            self.held.setdefault(lang, set()).add(p)
                            if self.held_since is None:
                                self.held_since = self.t0
                            continue
                        if not self.covered(plan, lang, p):
                            missing.setdefault(lang, set()).add(p)
                if self.plan_size(missing):
                    merged = {k: set(v) for k, v in plan.items()}
                    for lang, pats in missing.items():
                        merged.setdefault(lang, set()).update(pats)
                    st.set_meta("pending", {k: sorted(v) for k, v in merged.items()})
                    lines = self.run_hugo(missing, self.dest, "Nachlauf")
                    pages, fingerprint = self.parse_manifest(lines)
                    plan = merged
                    self.stats["rerun"] = self.plan_size(missing)

            if not full_build:
                # Harte Nachkontrolle: Jede geplante Seite muss neu geschrieben sein
                stale_pages = self.unrendered(plan, pages, t_start)
                if stale_pages:
                    reasons.append("Hugo hat %d geplante Seiten nicht gerendert (z. B. %s)"
                                   % (len(stale_pages), ", ".join(stale_pages[:3])))
                    self.stats["mode"] = "vollständig (nach inkrementellem Lauf)"
                    full_build = True
                    st.set_meta("pending", "full")
                    lines = self.run_hugo(None, self.dest, "vollständig")
                    pages, fingerprint = self.parse_manifest(lines)

        self.finish(st, pages, fingerprint, plan if not full_build else None, ch, upserts, deleted_rows, t_start)
        return self.summary(0)

    def unrendered(self, plan, pages, t_start):
        """Geplante Seiten, deren vorhandene Ausgabedateien dieser Lauf nicht neu geschrieben hat."""
        multi = len(self.site["languages"]) > 1
        bad = []
        for lang, logical, _k, _f, _x, _d, outs in pages:
            if not self.covered(plan, lang if multi else "", glob_escape(logical)):
                continue
            for o in outs:
                try:
                    if os.stat(os.path.join(self.dest, o)).st_mtime_ns < t_start:
                        bad.append("%s [%s]" % (logical, lang))
                        break
                except OSError:
                    pass
        return bad

    def commit_files(self, st, upserts, deleted_rows):
        db = st.db
        db.execute("BEGIN IMMEDIATE")
        db.executemany("INSERT OR REPLACE INTO files VALUES(?,?,?,?,?,?,?,?)", list(upserts.values()))
        db.executemany("DELETE FROM files WHERE path=?", [(p,) for p in deleted_rows])
        db.execute("COMMIT")

    def finish(self, st, pages, fingerprint, plan, ch, upserts, deleted_rows, t_start):
        """Veraltete Ausgaben entfernen, dann den Zustand in einer Transaktion festschreiben."""
        db = st.db
        new_outs = set()
        for p in pages:
            new_outs.update(p[6])
        old_outs = {r[0] for r in db.execute("SELECT file FROM outs")}
        stale = sorted(old_outs - new_outs)
        removed, kept = 0, 0
        limit = max(50, int(len(old_outs) * self.cfg["mass_delete_ratio"]))
        if len(stale) > limit and not self.a.allow_mass_delete:
            self.warnings.append("%d veraltete Ausgabedateien nicht gelöscht (Schutzgrenze %d) — "
                                 "prüfen und mit --allow-mass-delete wiederholen." % (len(stale), limit))
            new_outs.update(stale)   # bleiben vorgemerkt
            stale = []
        dirs = set()
        for relf in stale:
            removed += self.remove_out(relf, t_start, dirs)
        # gelöschte statische Dateien: nur, wenn die Kopie im Ziel unverändert die alte ist
        static_now = set()
        for relf, size in ch["static_deleted"]:
            if not static_now:
                static_now = {r[0] for r in db.execute("SELECT aux FROM files WHERE aux<>''")} - \
                             {a for a, _ in ch["static_deleted"]}
                static_now.update(v[7] for v in upserts.values() if v[7])
            full = os.path.join(self.dest, relf)
            if relf in new_outs or relf in static_now:
                continue
            try:
                s = os.lstat(full)
            except OSError:
                continue
            if os.path.isfile(full) and not os.path.islink(full) and s.st_size == size and s.st_mtime_ns < t_start:
                os.unlink(full)
                dirs.add(os.path.dirname(full))
                removed += 1
        # Rendermenge bestimmen, verwaiste Blätterseiten gerenderter Listen entfernen
        rendered_pages = written = 0
        direct = {f for f, _ in self.changed_files} if plan is not None else set()
        extra = 0
        pager = self.site["pager_path"]
        for lang, logical, kind, f, _x, _d, outs in pages:
            if plan is not None:
                l = lang if len(self.site["languages"]) > 1 else ""
                if not self.covered(plan, l, glob_escape(logical)):
                    continue
                if f not in direct:
                    extra += 1
            rendered_pages += 1
            for o in outs:
                try:
                    if os.stat(os.path.join(self.dest, o)).st_mtime_ns >= t_start:
                        written += 1
                except OSError:
                    pass
            if kind in ("home", "section", "taxonomy", "term") and outs:
                pdir = os.path.join(self.dest, os.path.dirname(outs[0]), pager)
                if os.path.isdir(pdir):
                    for n in os.listdir(pdir):
                        relf = os.path.relpath(os.path.join(pdir, n, "index.html"), self.dest)
                        if n.isdigit() and relf not in new_outs:
                            removed += self.remove_out(relf, t_start, dirs)
        for d in sorted(dirs, key=len, reverse=True):
            while d.startswith(self.dest + os.sep):
                try:
                    os.rmdir(d)
                except OSError:
                    break
                d = os.path.dirname(d)
        self.stats.update(removed=removed, extra=extra if plan is not None else None,
                          matched_pages=rendered_pages, written=written, site_pages=len(pages))

        db.execute("BEGIN IMMEDIATE")
        db.executemany("INSERT OR REPLACE INTO files VALUES(?,?,?,?,?,?,?,?)", list(upserts.values()))
        db.executemany("DELETE FROM files WHERE path=?", [(p,) for p in deleted_rows])
        # fällig gewordene Dateien: nächsten Termin neu bestimmen
        for path in ch["due"]:
            try:
                with open(path, "rb") as fh:
                    front, _found = split_front_matter(fh.read())
                future = [d for d in front_matter_dates(front) if d > self.t0]
            except OSError:
                future = []
            db.execute("UPDATE files SET due=? WHERE path=?", (min(future) if future else None, path))
        db.execute("DELETE FROM pages")
        db.executemany("INSERT INTO pages VALUES(?,?,?,?,?,?)",
                       [(p[0], p[1], p[2], p[3], p[4], json.dumps(p[5])) for p in pages])
        db.execute("DELETE FROM outs")
        db.executemany("INSERT OR IGNORE INTO outs VALUES(?)", [(o,) for o in new_outs])
        for k, v in (("fingerprint", fingerprint), ("dest", self.dest), ("last_success", self.t0),
                     ("site_config", self.site), ("pending", None),
                     ("deferred", {"since": self.held_since, "plan": {k: sorted(v) for k, v in self.held.items() if v}}
                      if self.plan_size(self.held) else None),
                     ("last_stats", dict(self.stats, runs=self.hugo_runs))):
            db.execute("INSERT OR REPLACE INTO meta VALUES(?,?)", (k, json.dumps(v)))
        db.execute("COMMIT")

    def remove_out(self, relf, t_start, dirs):
        full = os.path.normpath(os.path.join(self.dest, relf))
        if not full.startswith(self.dest + os.sep):
            return 0
        try:
            s = os.lstat(full)
        except OSError:
            return 0
        # nie löschen, was dieser Lauf geschrieben hat, und nichts außer gewöhnlichen Dateien
        if not os.path.isfile(full) or os.path.islink(full) or s.st_mtime_ns >= t_start:
            return 0
        os.unlink(full)
        dirs.add(os.path.dirname(full))
        return 1

    # ── Prüfen, Status, Ausgabe ─────────────────────────────────────────

    def verify(self, st):
        """Vollständiger Referenzbau in ein Arbeitsverzeichnis, Vergleich mit dem Ziel."""
        if st.meta("last_success") is None:
            raise Fail("Kein Bauzustand — zuerst bauen.", 2)
        ref = os.path.join(self.state_dir, "verify-%d" % os.getpid())
        shutil.rmtree(ref, ignore_errors=True)
        os.makedirs(ref)
        ignore = [re.compile(p.encode()) for p in self.cfg["verify_ignore"] + list(self.a.verify_ignore)]

        def norm(data):
            if not ignore:
                return data
            return b"\n".join(l for l in data.split(b"\n") if not any(r.search(l) for r in ignore))
        try:
            self.run_hugo(None, ref, "Referenzbau", dest_static=False)
            differ, missing, same = [], [], 0
            for root, _, names in os.walk(ref):
                for n in names:
                    r = os.path.relpath(os.path.join(root, n), ref)
                    d = os.path.join(self.dest, r)
                    if not os.path.isfile(d):
                        missing.append(r)
                        continue
                    with open(os.path.join(root, n), "rb") as a, open(d, "rb") as b:
                        if norm(a.read()) == norm(b.read()):
                            same += 1
                        else:
                            differ.append(r)
            surplus = [r[0] for r in st.db.execute("SELECT file FROM outs")
                       if not os.path.isfile(os.path.join(ref, r[0])) and os.path.isfile(os.path.join(self.dest, r[0]))]
        finally:
            shutil.rmtree(ref, ignore_errors=True)
        run = self.hugo_runs[-1]
        log("Referenzbau: %.1f s, %d Dateien verglichen" % (run["seconds"], same + len(differ) + len(missing)))
        log("  gleich:      %d" % same)
        for title, lst in (("abweichend", differ), ("fehlt im Ziel", missing), ("überzählig im Ziel", surplus)):
            log("  %-12s %d" % (title + ":", len(lst)))
            for r in sorted(lst)[: self.a.show]:
                log("      " + r)
        if self.a.json:
            log(json.dumps({"same": same, "differ": differ, "missing": missing, "surplus": surplus}))
        return 3 if (differ or missing or surplus) else 0

    def status(self, st):
        last = st.meta("last_stats")
        log("Zustand:        %s" % st.path)
        log("Hugo:           %s (%s)" % (self.hugo, ".".join(map(str, self.site["version"]))))
        log("Ziel:           %s" % (st.meta("dest") or "—"))
        ls = st.meta("last_success")
        log("Letzter Erfolg: %s" % (datetime.fromtimestamp(ls).strftime("%d.%m.%Y %H:%M:%S") if ls else "—"))
        log("Offener Lauf:   %s" % ("ja" if st.meta("pending") else "nein"))
        for t in ("files", "pages", "outs"):
            log("%-15s %d" % (t + ":", st.db.execute("SELECT count(*) FROM %s" % t).fetchone()[0]))
        if last and self.a.json:
            log(json.dumps(last, ensure_ascii=False))
        return 0

    def summary(self, code):
        s = self.stats
        s["seconds"] = round(time.time() - self.t0, 2)
        s["runs"] = self.hugo_runs
        s["warnings"] = self.warnings
        if self.a.json:
            log(json.dumps(s, ensure_ascii=False))
            return code
        if self.a.quiet and code == 0 and not self.warnings:
            return code
        log("Hugo-Bau: %s" % s["mode"])
        for r in s.get("reasons", []):
            log("  Grund für vollständigen Bau: %s" % r)
        log("  Inhaltsdateien gesamt:      %d" % s.get("total", 0))
        log("  neu:                        %d" % s.get("new", 0))
        log("  verändert:                  %d" % s.get("changed", 0))
        log("  gelöscht:                   %d" % s.get("deleted", 0))
        log("  zeitgesteuert fällig:       %d" % s.get("due", 0))
        log("  unverändert:                %d" % s.get("unchanged", 0))
        if s.get("static"):
            log("  statische Dateien geändert: %d" % s["static"])
        if "site_pages" in s:
            log("  Seiten der Webseite:        %d" % s["site_pages"])
            if s.get("extra") is not None:
                log("  zusätzlich betroffen:       %d" % s["extra"])
            log("  Seiten im Renderumfang:     %d (neu geschriebene Ausgabedateien: %d)" % (s["matched_pages"], s["written"]))
            log("  veraltete Dateien entfernt: %d" % s.get("removed", 0))
        if s.get("deferred_flushed"):
            log("  zurückgestellte Muster jetzt gerendert: %d" % s["deferred_flushed"])
        if s.get("deferred"):
            log("  zurückgestellt:             %d Muster, fällig ab %s (sofort mit --flush)"
                % (s["deferred"], datetime.fromtimestamp(s["deferred_due"]).strftime("%d.%m.%Y %H:%M:%S")))
        if "patterns" in s:
            log("  Pfadmuster im Plan:         %d" % s["patterns"])
            for lang, pats in s.get("plan", {}).items():
                log("    %s: %s%s" % (lang, ", ".join(pats[:12]), " …" if len(pats) > 12 else ""))
        for r in self.hugo_runs:
            log("  Hugo (%s): %.2f s — Einlesen %.2f s, Indexieren %.2f s, Rendern %.2f s; laut Hugo %s Ausgaben gerendert"
                % (r["label"], r["seconds"], r.get("process", 0), r.get("assemble", 0), r.get("render", 0),
                   r.get("pages", "?")))
        log("  Gesamtdauer:                %.2f s" % s["seconds"])
        for w in self.warnings:
            log("  Hinweis: %s" % w)
        return code


def main():
    ap = argparse.ArgumentParser(description="Inkrementeller Hugo-Bau über --renderSegments.",
                                 epilog="Alles nach „--“ wird unverändert an Hugo weitergegeben.")
    ap.add_argument("-s", "--source", default=".", help="Projektverzeichnis (Vorgabe: aktuelles Verzeichnis)")
    ap.add_argument("-d", "--destination", help="Zielverzeichnis (Vorgabe: publishDir des Projekts)")
    ap.add_argument("--hugo", help="Pfad zum Hugo-Programm")
    ap.add_argument("--state-dir", help="Verzeichnis für den Bauzustand (Vorgabe: <Projekt>/.hugo-inkrement)")
    ap.add_argument("--settings", help="Einstellungsdatei (Vorgabe: <Projekt>/hugo-inkrement.json)")
    ap.add_argument("--full", action="store_true", help="vollständigen Bau erzwingen")
    ap.add_argument("--dry-run", action="store_true", help="nur anzeigen, was gebaut würde")
    ap.add_argument("--verify", action="store_true", help="Ziel mit einem vollständigen Referenzbau vergleichen")
    ap.add_argument("--verify-ignore", action="append", default=[], metavar="REGEX",
                    help="Zeilen, die beim Vergleich nicht zählen (mehrfach möglich)")
    ap.add_argument("--status", action="store_true", help="Bauzustand anzeigen")
    ap.add_argument("--flush", action="store_true", help="zurückgestellte Listenseiten sofort rendern")
    ap.add_argument("--rehash", action="store_true", help="Vorfilter (Größe, Änderungszeit) übergehen, alles neu hashen")
    ap.add_argument("--allow-mass-delete", action="store_true", help="Schutzgrenze beim Entfernen veralteter Dateien aufheben")
    ap.add_argument("--wait", action="store_true", help="auf einen laufenden Bau warten statt abzubrechen")
    ap.add_argument("--show", type=int, default=20, help="Anzahl gelisteter Dateien bei --verify")
    ap.add_argument("--json", action="store_true", help="Zusammenfassung als JSON")
    ap.add_argument("--quiet", action="store_true", help="bei Erfolg ohne Hinweise nichts ausgeben")
    argv = sys.argv[1:]
    hugo_args = []
    if "--" in argv:
        i = argv.index("--")
        argv, hugo_args = argv[:i], argv[i + 1:]
    args = ap.parse_args(argv)
    args.hugo_args = hugo_args
    try:
        return Build(args).run()
    except Fail as e:
        if getattr(args, "json", False):
            log(json.dumps({"mode": "fehlgeschlagen", "error": str(e)}, ensure_ascii=False))
        else:
            print("Fehler: %s" % e, file=sys.stderr)
        return e.code


if __name__ == "__main__":
    sys.exit(main())
