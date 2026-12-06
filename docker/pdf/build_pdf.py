#!/usr/bin/env python3
"""
Render one lesson's HTML into a branded PDF with WeasyPrint.

Installed in the LMS image at /usr/local/lib/lms/build_pdf.py:
  python3 /usr/local/lib/lms/build_pdf.py --html /tmp/lesson.html \
      --title "..." --chapter "Chapter 1: Getting Started" \
      --course "Example Course" --out /tmp/lesson.pdf

Author: Tim Rice
"""

import argparse
import base64
import html
import mimetypes
import pathlib
import re
from weasyprint import HTML, default_url_fetcher


def _data_only_fetcher(url, *args, **kwargs):
    """Resolve data: URIs and refuse everything else."""
    if url.lower().startswith("data:"):
        return default_url_fetcher(url, *args, **kwargs)
    raise ValueError("external references are not loaded in lesson PDFs")

LOGO_DEFAULT = "/usr/local/lib/lms/default-logo.png"

TEMPLATE = """<!doctype html>
<html><head><meta charset="utf-8"><style>
@page {{
  size: Letter;
  margin: 3.0cm 1.7cm 2.1cm 1.7cm;
  @top-center {{ content: element(pageheader); }}
  @bottom-left {{ content: element(pagefooter); }}
  @bottom-right {{ content: "Page " counter(page) " of " counter(pages);
                   font-family: 'DejaVu Sans'; font-size: 8.5pt; color: #777; }}
}}
body {{ font-family: 'DejaVu Sans', sans-serif; font-size: 11pt; line-height: 1.55;
        color: #0E0E0E; }}
.pageheader {{ position: running(pageheader); width: 100%;
              border-bottom: 2px solid #D71105; padding-bottom: 6px; }}
.pageheader img {{ height: 34px; vertical-align: middle; }}
.pageheader .course {{ float: right; margin-top: 12px; font-size: 8.5pt; color: #666; }}
.pagefooter {{ position: running(pagefooter); font-size: 8.5pt; color: #777; }}
h1.ltitle {{ font-size: 20pt; margin: 0 0 3px; color: #0E0E0E; }}
.crumb {{ color: #D71105; font-size: 9.5pt; font-weight: bold; letter-spacing: .6px;
          text-transform: uppercase; margin-bottom: 18px; }}
h2, h3, h4 {{ color: #D71105; margin-top: 20px; padding-bottom: 3px;
              border-bottom: 1px solid #eee; }}
h3 {{ font-size: 13pt; }}
p {{ margin: .5em 0; }}
ul, ol {{ margin: .4em 0 .4em 1.2em; }}
li {{ margin: .25em 0; }}
pre {{ background: #0E0E0E; color: #f5f5f5; padding: 10px 12px; border-radius: 5px;
       font-family: 'DejaVu Sans Mono', monospace; font-size: 9.5pt;
       white-space: pre-wrap; word-wrap: break-word; }}
pre code {{ background: none; color: inherit; padding: 0; }}
code {{ background: #f0f0f0; border-radius: 3px; padding: 1px 4px;
        font-family: 'DejaVu Sans Mono', monospace; font-size: 9pt; }}
blockquote {{ border-left: 3px solid #D71105; margin: 12px 0; padding: 6px 12px;
              background: #faf3f2; color: #333; }}
blockquote p {{ margin: .3em 0; }}
table {{ border-collapse: collapse; width: 100%; margin: 10px 0; }}
td, th {{ border: 1px solid #ccc; padding: 5px 8px; font-size: 10pt; }}
a {{ color: #D71105; text-decoration: none; }}
img {{ max-width: 100%; height: auto; }}
figure {{ margin: 12px 0 16px; page-break-inside: avoid; }}
figcaption {{ font-size: 9pt; color: #555; text-align: center; margin-top: 4px; font-style: italic; }}
details {{ border: 1px solid #e3e3e3; border-left: 3px solid #1D5FD1; border-radius: 5px;
           padding: 6px 10px; margin: 10px 0; background: #f7f9fd; page-break-inside: avoid; }}
summary {{ font-weight: bold; margin-bottom: 4px; }}
</style></head>
<body>
<div class="pageheader"><img src="{logo}"><span class="course">{course}</span></div>
<div class="pagefooter">Author: Tim Rice &nbsp;&middot;&nbsp; {chapter}</div>
<h1 class="ltitle">{title}</h1>
<div class="crumb">{course} &nbsp;&middot;&nbsp; {chapter}</div>
{body}
</body></html>"""


def logo_data_uri(path: str) -> str:
    # Inlined as a data: URI; the media type follows the file (PNG, JPEG, WebP).
    raw = pathlib.Path(path).read_bytes()
    mime = mimetypes.guess_type(path)[0] or "image/png"
    return "data:" + mime + ";base64," + base64.b64encode(raw).decode("ascii")


def render_lesson(
    html_path: str,
    out_path: str,
    title: str,
    chapter: str,
    course: str,
    logo: str = LOGO_DEFAULT,
) -> str:
    """Render one lesson body into a branded PDF and return the output path."""
    body = pathlib.Path(html_path).read_text(encoding="utf-8")
    # Shortcodes are web-only; drop them.
    body = re.sub(r"\[\[(?:trylab|downloads|excelonline)\]\]", "", body)
    doc = TEMPLATE.format(
        logo=logo_data_uri(logo),
        course=html.escape(course),
        chapter=html.escape(chapter),
        title=html.escape(title),
        body=body,
    )
    pathlib.Path(out_path).parent.mkdir(parents=True, exist_ok=True)
    # Fetch nothing while rendering: only data: URIs pass. Lesson HTML must
    # not make this process request URLs or read local files.
    HTML(string=doc, base_url=str(pathlib.Path(out_path).parent),
         url_fetcher=_data_only_fetcher).write_pdf(out_path)
    return out_path


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("--html", required=True, help="lesson body HTML file")
    ap.add_argument("--title", required=True)
    ap.add_argument("--chapter", required=True)
    ap.add_argument("--course", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--logo", default=LOGO_DEFAULT)
    args = ap.parse_args()

    print("wrote", render_lesson(
        args.html, args.out, args.title, args.chapter, args.course, args.logo
    ))


if __name__ == "__main__":
    main()
