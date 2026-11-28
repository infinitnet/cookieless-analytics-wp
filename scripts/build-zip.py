#!/usr/bin/env python3
"""Deterministic build and verification of the installable plugin ZIP.

Usage:
  python3 -I scripts/build-zip.py version            print the plugin version (header, constant and readme must agree)
  python3 -I scripts/build-zip.py build [--out dist] build dist/<slug>-<version>.zip and dist/<slug>.zip, then verify both
  python3 -I scripts/build-zip.py verify <zip>       verify an existing ZIP

The ZIP holds one top level directory named like the slug. It contains the git tracked files of the plugin
directory without tests and development files. Entry times and permissions are fixed, so the same source gives
the same bytes.
"""
from __future__ import annotations

import argparse
import re
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SLUG = "cookieless-analytics-for-woocommerce"
PLUGIN_DIR = ROOT / SLUG
MAIN = PLUGIN_DIR / f"{SLUG}.php"
README = PLUGIN_DIR / "readme.txt"
FIXED_TIME = (1980, 1, 1, 0, 0, 0)

# Paths (relative to the plugin directory) that never ship.
EXCLUDED_PREFIXES = ("tests/",)
EXCLUDED_NAMES = {".gitkeep", ".DS_Store", "phpunit.xml", "phpunit.xml.dist", "composer.json", "composer.lock"}
ALLOWED_SUFFIXES = {".php", ".txt", ".js", ".json", ".css", ".svg", ".png", ".pot", ".po", ".mo", ".l10n.php"}


def read_versions() -> dict[str, str]:
    main = MAIN.read_text(encoding="utf-8")
    readme = README.read_text(encoding="utf-8")
    header = re.search(r"^\s*\*\s*Version:\s*(\S+)\s*$", main, re.M)
    constant = re.search(r"^const VERSION\s*=\s*'([^']+)';", main, re.M)
    stable = re.search(r"^Stable tag:\s*(\S+)\s*$", readme, re.M)
    return {
        "header": header.group(1) if header else "",
        "constant": constant.group(1) if constant else "",
        "readme": stable.group(1) if stable else "",
    }


def version() -> str:
    v = read_versions()
    if not v["header"] or len(set(v.values())) != 1:
        raise SystemExit(f"version mismatch: {v}")
    return v["header"]


def source_files() -> list[str]:
    try:
        out = subprocess.run(
            ["git", "ls-files", "-z", "--", SLUG],
            cwd=ROOT, check=True, capture_output=True, text=True,
        ).stdout
        files = [f[len(SLUG) + 1:] for f in out.split("\0") if f]
    except (OSError, subprocess.CalledProcessError):
        files = [str(p.relative_to(PLUGIN_DIR)) for p in PLUGIN_DIR.rglob("*") if p.is_file()]
    return sorted(f for f in files if ships(f))


def ships(rel: str) -> bool:
    name = rel.rsplit("/", 1)[-1]
    if rel.startswith(EXCLUDED_PREFIXES) or name in EXCLUDED_NAMES or name.startswith("."):
        return False
    return True


def allowed(rel: str) -> bool:
    return ships(rel) and any(rel.endswith(s) for s in ALLOWED_SUFFIXES)


def build(out_dir: Path) -> list[Path]:
    v = version()
    files = source_files()
    bad = [f for f in files if not allowed(f)]
    if bad:
        raise SystemExit(f"files with a type that does not ship: {bad}")
    out_dir.mkdir(parents=True, exist_ok=True)
    targets = [out_dir / f"{SLUG}-{v}.zip", out_dir / f"{SLUG}.zip"]
    for target in targets:
        with zipfile.ZipFile(target, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as z:
            dirs: set[str] = set()
            for rel in files:
                parts = rel.split("/")[:-1]
                for i in range(len(parts) + 1):
                    d = "/".join([SLUG, *parts[:i]]) + "/"
                    if d not in dirs:
                        dirs.add(d)
                        info = zipfile.ZipInfo(d, FIXED_TIME)
                        info.external_attr = (0o40755 << 16) | 0x10
                        z.writestr(info, b"")
                info = zipfile.ZipInfo(f"{SLUG}/{rel}", FIXED_TIME)
                info.external_attr = 0o100644 << 16
                info.compress_type = zipfile.ZIP_DEFLATED
                z.writestr(info, (PLUGIN_DIR / rel).read_bytes())
        verify(target, v)
    return targets


def verify(path: Path, expected_version: str | None = None) -> None:
    with zipfile.ZipFile(path) as z:
        names = z.namelist()
        if not names:
            raise SystemExit(f"{path}: empty")
        tops = {n.split("/", 1)[0] for n in names}
        if tops != {SLUG}:
            raise SystemExit(f"{path}: top level must be {SLUG}/, found {sorted(tops)}")
        files = [n[len(SLUG) + 1:] for n in names if not n.endswith("/")]
        if f"{SLUG}.php" not in files:
            raise SystemExit(f"{path}: main plugin file missing")
        bad = [f for f in files if not allowed(f)]
        if bad:
            raise SystemExit(f"{path}: unexpected files {bad}")
        main = z.read(f"{SLUG}/{SLUG}.php").decode("utf-8")
        m = re.search(r"^\s*\*\s*Version:\s*(\S+)\s*$", main, re.M)
        if not m or (expected_version and m.group(1) != expected_version):
            raise SystemExit(f"{path}: version header {m.group(1) if m else None} != {expected_version}")
    print(f"ok {path} ({len(files)} files)")


def main() -> None:
    ap = argparse.ArgumentParser()
    sub = ap.add_subparsers(dest="cmd", required=True)
    sub.add_parser("version")
    b = sub.add_parser("build")
    b.add_argument("--out", default=str(ROOT / "dist"))
    vf = sub.add_parser("verify")
    vf.add_argument("zip")
    args = ap.parse_args()
    if args.cmd == "version":
        print(version())
    elif args.cmd == "build":
        build(Path(args.out))
    else:
        verify(Path(args.zip), version())


if __name__ == "__main__":
    sys.exit(main())
