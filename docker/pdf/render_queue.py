#!/usr/bin/env python3
"""
Render a batch of lesson PDFs described by a queue directory.

Author: Tim Rice

The PHP worker cannot run programs, so it writes the work out as files:

    <queue>/manifest.json     what to render, one entry per lesson
    <queue>/<id>/lesson.html  that lesson's body
    <queue>/<id>/lesson.pdf   where this script puts the result
    <queue>/result.json       what happened, read back by the PHP worker

Cron drives the steps in order (see lms-build-lesson-pdfs.sh).

Usage:  python3 render_queue.py /tmp/lms-pdf-queue.XXXX
"""

import json
import pathlib
import sys
import traceback

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from build_pdf import LOGO_DEFAULT, render_lesson  # noqa: E402


def main() -> int:
    if len(sys.argv) < 2:
        print("usage: render_queue.py <queue-dir>", file=sys.stderr)
        return 2

    queue = pathlib.Path(sys.argv[1])
    manifest_path = queue / "manifest.json"
    if not manifest_path.is_file():
        print("no manifest in " + str(queue), file=sys.stderr)
        return 2

    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    logo = manifest.get("logo") or LOGO_DEFAULT
    results = []

    for entry in manifest.get("lessons", []):
        lesson_id = entry.get("lesson_id")
        try:
            render_lesson(
                entry["html"],
                entry["out"],
                entry.get("title", ""),
                entry.get("chapter", ""),
                entry.get("course", ""),
                logo,
            )
            out = pathlib.Path(entry["out"])
            if not out.is_file() or out.stat().st_size == 0:
                raise RuntimeError("renderer produced no output")
            results.append({"lesson_id": lesson_id, "status": "ok"})
        except Exception as exc:  # one bad lesson must not stop the batch
            results.append({
                "lesson_id": lesson_id,
                "status": "error",
                # Last line only; no full traceback in the database.
                "message": (traceback.format_exception_only(type(exc), exc)[-1] or str(exc)).strip()[:400],
            })

    (queue / "result.json").write_text(
        json.dumps({"results": results}, ensure_ascii=False),
        encoding="utf-8",
    )
    failed = sum(1 for r in results if r["status"] != "ok")
    print("rendered {} lesson(s), {} failed".format(len(results), failed))
    return 0


if __name__ == "__main__":
    sys.exit(main())
