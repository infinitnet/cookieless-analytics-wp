#!/usr/bin/env python3
"""Checks the wordpress.org listing assets in .wordpress-org/: the exact file names the plugin directory reads, the
exact pixel size of every PNG (read from the IHDR chunk), one screenshot-<n>.png per caption in the readme's
== Screenshots == section (numbered 1..N, no gaps, no extras), 1280 px wide screenshots, and an icon.svg that is an
SVG document. Exits 1 on any problem.

Usage: python3 -I tools/wporg-assets/check.py
"""

import re
import struct
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
ASSETS = ROOT / ".wordpress-org"
README = ROOT / "cookieless-analytics-for-woocommerce" / "readme.txt"
FIXED = {
    "icon-128x128.png": (128, 128),
    "icon-256x256.png": (256, 256),
    "banner-772x250.png": (772, 250),
    "banner-1544x500.png": (1544, 500),
}


def png_size(path: Path) -> tuple[int, int]:
    data = path.read_bytes()[:24]
    if data[:8] != b"\x89PNG\r\n\x1a\n" or data[12:16] != b"IHDR":
        raise ValueError(f"{path.name} is not a PNG")
    return struct.unpack(">II", data[16:24])


def main() -> int:
    problems = []
    readme = README.read_text(encoding="utf-8")
    section = re.search(r"^== Screenshots ==\s*$(.*?)(?=^== |\Z)", readme, re.M | re.S)
    captions = re.findall(r"^(\d+)\. (.+)$", section.group(1), re.M) if section else []
    numbers = [int(n) for n, _ in captions]
    if numbers != list(range(1, len(numbers) + 1)) or not numbers:
        problems.append(f"screenshot captions are not numbered 1..N: {numbers}")
    expected: dict[str, tuple[int, int] | None] = dict(FIXED)
    for n in numbers:
        expected[f"screenshot-{n}.png"] = None
    for name in sorted(p.name for p in ASSETS.iterdir()):
        if name not in expected and name != "icon.svg":
            problems.append(f"unexpected file {name}")
    for name, size in expected.items():
        path = ASSETS / name
        if not path.exists():
            problems.append(f"missing {name}")
            continue
        w, h = png_size(path)
        ok = (w, h) == size if size else w == 1280
        print(f"{name}: {w}x{h} {'ok' if ok else 'WRONG'}")
        if not ok:
            problems.append(f"{name} is {w}x{h}")
    svg = ASSETS / "icon.svg"
    if svg.exists():
        text = svg.read_text(encoding="utf-8")
        ok = text.lstrip().startswith("<svg") and 'viewBox="0 0 256 256"' in text
        print(f"icon.svg: {'ok' if ok else 'WRONG'}")
        if not ok:
            problems.append("icon.svg is not a 256 by 256 SVG")
    for n, caption in captions:
        print(f"caption {n}: {caption}")
    for p in problems:
        print(f"PROBLEM {p}")
    print("PASS" if not problems else "FAIL")
    return 1 if problems else 0


if __name__ == "__main__":
    sys.exit(main())
