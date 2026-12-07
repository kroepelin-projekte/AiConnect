#!/usr/bin/env python3
"""Builds the PDF edition of the AiConnect user manual from docs/Benutzerhandbuch.<lang>.md.

The Markdown file stays the only source: this script adds a cover, a table of contents with page
numbers, running heads, chapter numbering and the configuration screenshots from docs/images, and
renders the result with WeasyPrint.

    python3 -m venv .venv && .venv/bin/pip install weasyprint markdown pillow
    .venv/bin/python docs/pdf/build_pdf.py            # German, docs/Benutzerhandbuch.de.pdf
    .venv/bin/python docs/pdf/build_pdf.py --lang en  # English, docs/Benutzerhandbuch.en.pdf

The screenshots show the German interface; the English edition uses them as they are.
"""
from __future__ import annotations

import argparse
import datetime
import html
import re
import tempfile
from pathlib import Path

import markdown
from PIL import Image
from weasyprint import HTML

PDF_DIR = Path(__file__).resolve().parent
DOCS = PDF_DIR.parent
PLUGIN_ROOT = DOCS.parent
IMAGES = DOCS / "images"

# Longest a screenshot may be on the page, as height / width. Taller ones are cut into parts
# at a blank row, so that the text in them stays at a readable size.
MAX_ASPECT = 1.3

TEXT = {
    "de": {
        "eyebrow": "ILIAS-Plugin · Benutzerhandbuch",
        "subtitle": "KI-Funktionen für ILIAS einrichten, nutzen und betreuen",
        "audience": "Für Nutzende und Administration",
        "version": "Plugin-Version {v} · ILIAS {ilias}",
        "toc": "Inhalt",
        "fig": "Abb.",
        "cont": "Fortsetzung",
        "months": ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August",
                   "September", "Oktober", "November", "Dezember"],
        "about": "Über dieses Handbuch",
    },
    "en": {
        "eyebrow": "ILIAS plugin · User manual",
        "subtitle": "Setting up, using and running AI features in ILIAS",
        "audience": "For users and administrators",
        "version": "Plugin version {v} · ILIAS {ilias}",
        "toc": "Contents",
        "fig": "Fig.",
        "cont": "continued",
        "months": ["January", "February", "March", "April", "May", "June", "July", "August",
                   "September", "October", "November", "December"],
        "about": "About this manual",
    },
}

# Screenshot per section, keyed by the section's anchor. They go at the end of that section.
FIGURES = {
    "de": {
        "der-eigene-verbrauch-profil--ki-nutzung":
            ("profil-ki-nutzung.png", "Profil » KI-Nutzung: Woche, Monat und Bilder"),
        "reiter-plattform-und-modell":
            ("config-plattform.png", "Reiter „Plattform und Modell“ mit dem Zustand der Schlüsseldatei"),
        "reiter-suche-und-index":
            ("config-index.png", "Reiter „Suche und Index“"),
        "reiter-tools":
            ("config-tools.png", "Reiter „Tools“: die eingebauten Fähigkeiten"),
        "reiter-bildgenerierung":
            ("config-bilder.png", "Reiter „Bildgenerierung“"),
        "reiter-mcp":
            ("config-mcp-server.png", "Reiter „MCP“: einen Server hinzufügen (Beispielwerte)"),
        "reiter-token-verbrauch":
            ("config-verbrauch.png", "Reiter „Token Verbrauch“: Kennzahlen und Budgets"),
    },
    "en": {
        "your-own-usage-profile--ai-usage":
            ("profil-ki-nutzung.png", "Profile » AI Usage: week, month and images"),
        "tab-platform-and-model":
            ("config-plattform.png", "Tab “Platform and model” with the state of the key file"),
        "tab-search-and-index":
            ("config-index.png", "Tab “Search and index”"),
        "tab-tools":
            ("config-tools.png", "Tab “Tools”: the built-in capabilities"),
        "tab-image-generation":
            ("config-bilder.png", "Tab “Image generation”"),
        "tab-mcp":
            ("config-mcp-server.png", "Tab “MCP”: adding a server (example values)"),
        "tab-token-usage":
            ("config-verbrauch.png", "Tab “Token Usage”: key figures and budgets"),
    },
}


def slugify(value: str, separator: str = "-") -> str:
    """GitHub's anchor rule, which the manual's own links are written against.

    Lower case, every character that is neither a word character, a space nor a hyphen dropped,
    each space turned into a hyphen. Umlauts stay, and "A – B" becomes "a--b".
    """
    value = re.sub(r"<[^>]+>", "", value).strip().lower()
    value = re.sub(r"[^\w\- ]", "", value)
    return value.replace(" ", separator)


def plugin_versions() -> tuple[str, str]:
    src = (PLUGIN_ROOT / "plugin.php").read_text(encoding="utf-8")
    version = re.search(r'\$version\s*=\s*"([^"]+)"', src)
    ilias = re.search(r'\$ilias_min_version\s*=\s*"(\d+)', src)
    return (version.group(1) if version else "?", ilias.group(1) if ilias else "?")


def split_tall(path: Path, workdir: Path) -> list[Path]:
    """Cuts a screenshot taller than MAX_ASPECT into parts, each cut on a uniformly coloured row."""
    im = Image.open(path).convert("RGB")
    w, h = im.size
    limit = int(w * MAX_ASPECT)
    if h <= limit * 1.08:
        return [path]
    gray = im.convert("L")
    count = -(-h // limit)
    step = h / count

    def blank(y: int) -> bool:
        lo, hi = gray.crop((0, y, w, y + 1)).getextrema()
        return hi - lo <= 2

    # Parts of about equal height, each cut on the blank row nearest to its target, so that no
    # part is left holding a single button.
    parts, top = [], 0
    for k in range(1, count):
        target = int(step * k)
        reach = int(step * 0.2)
        cut = next((y for d in range(reach) for y in (target - d, target + d) if blank(y)), target)
        parts.append((top, cut))
        top = cut
    parts.append((top, h))
    out = []
    for i, (a, b) in enumerate(parts, 1):
        p = workdir / f"{path.stem}-{i}.png"
        im.crop((0, a, w, b)).save(p, optimize=True)
        out.append(p)
    return out


def figure_html(name: str, caption: str, t: dict, workdir: Path) -> str:
    src = IMAGES / name
    if not src.exists():
        return ""
    files = split_tall(src, workdir)
    blocks = []
    for i, f in enumerate(files):
        cap = html.escape(caption)
        if i:
            cap += f" ({t['cont']})"
        cls = "shot" + (" cont" if i else "")
        blocks.append(
            f'<figure class="{cls}"><img src="{f.as_uri()}" alt="">'
            f'<figcaption>{"<span class=fignum></span>" if not i else ""}{cap}</figcaption></figure>'
        )
    return "\n".join(blocks)


def convert(md_text: str, lang: str, workdir: Path) -> tuple[str, str, list[tuple[int, str, str]]]:
    """Returns (intro html, body html, toc entries)."""
    t = TEXT[lang]
    # The title and the hand-written table of contents are replaced by the cover and a
    # generated one with page numbers.
    md_text = re.sub(r"^# .*\n", "", md_text, count=1)
    md_text = re.sub(r"^## (Inhaltsverzeichnis|Table of contents)\n.*?(?=^## )", "", md_text,
                     flags=re.S | re.M)

    md = markdown.Markdown(
        extensions=["tables", "fenced_code", "sane_lists", "toc"],
        extension_configs={"toc": {"slugify": slugify, "toc_depth": "2-3"}},
    )
    body = md.convert(md_text)

    # Rules between chapters: chapters start on a new page anyway.
    body = re.sub(r"<hr\s*/?>", "", body)

    # Links to other files of the repository mean nothing in a PDF; keep the text.
    body = re.sub(r'<a href="(?!#|https?:)[^"]*">(.*?)</a>', r'<span class="docref">\1</span>', body)

    # Paragraphs after a heading's first line that begin with a bold lead-in read as small
    # headings; mark them so the stylesheet can keep them with what follows.
    body = re.sub(r"<p><strong>", '<p class="lead-in"><strong>', body)

    # Tables whose first column holds a short term get a narrower first column.
    body = body.replace("<table>", '<table class="data">')

    # Screenshots at the end of their section: before the next heading of the same or higher level.
    figures = FIGURES.get(lang, {})
    heads = list(re.finditer(r'<h([2-4]) id="([^"]+)">', body))
    inserts = []
    for i, m in enumerate(heads):
        anchor = m.group(2)
        if anchor not in figures:
            continue
        level = int(m.group(1))
        end = len(body)
        for n in heads[i + 1:]:
            if int(n.group(1)) <= level:
                end = n.start()
                break
        inserts.append((end, figure_html(*figures[anchor], t, workdir)))
    for pos, block in sorted(inserts, reverse=True):
        body = body[:pos] + block + body[pos:]

    # Whatever stands before the first chapter is the introduction.
    first = body.find("<h2")
    intro, body = body[:first], body[first:]

    toc = [(int(lvl), anchor, re.sub(r"<[^>]+>", "", title))
           for lvl, anchor, title in re.findall(r'<h([23]) id="([^"]+)">(.*?)</h\1>', body)]
    return intro, body, toc


def build(lang: str, out: Path) -> None:
    t = TEXT[lang]
    version, ilias = plugin_versions()
    today = datetime.date.today()
    date = f"{t['months'][today.month - 1]} {today.year}"
    md_text = (DOCS / f"Benutzerhandbuch.{lang}.md").read_text(encoding="utf-8")

    with tempfile.TemporaryDirectory() as tmp:
        intro, body, toc = convert(md_text, lang, Path(tmp))
        toc_html = "\n".join(
            f'<li class="l{lvl}"><a href="#{a}">{html.escape(title)}</a></li>' for lvl, a, title in toc
        )
        logo = (DOCS / "Logo.png").as_uri()
        page = f"""<!doctype html>
<html lang="{lang}"><head><meta charset="utf-8">
<title>AiConnect – {html.escape(t['eyebrow'].split('·')[-1].strip())}</title>
<meta name="author" content="Kröpelin Projekt GmbH">
<link rel="stylesheet" href="{(PDF_DIR / 'handbuch.css').as_uri()}">
</head><body>
<section class="cover">
  <img class="cover-logo" src="{logo}" alt="Kröpelin Projekt GmbH">
  <div class="dots"><span></span><span></span></div>
  <div class="cover-title">
    <div class="eyebrow">{t['eyebrow']}</div>
    <h1>AiConnect</h1>
    <div class="subtitle">{t['subtitle']}</div>
  </div>
  <div class="cover-meta"><span>{t['version'].format(v=version, ilias=ilias)} · {date}</span><span>{t['audience']}</span></div>
</section>
<section class="toc">
  <div class="logo-run"><img src="{logo}" alt=""></div>
  <div class="toc-title">{t['toc']}</div>
  <ul>{toc_html}</ul>
  <div class="intro"><div class="intro-title">{t['about']}</div>{intro}</div>
</section>
<main>
<img class="running-logo" src="{logo}" alt="">
{body}
</main>
</body></html>"""
        (Path(tmp) / "handbuch.html").write_text(page, encoding="utf-8")
        HTML(string=page, base_url=str(DOCS)).write_pdf(out)
    print(f"written {out}")


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--lang", choices=sorted(TEXT), default="de")
    ap.add_argument("--out", type=Path)
    args = ap.parse_args()
    build(args.lang, args.out or DOCS / f"Benutzerhandbuch.{args.lang}.pdf")


if __name__ == "__main__":
    main()
