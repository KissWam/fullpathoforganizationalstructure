#!/usr/bin/env python3
"""Check that every __('...', 'fullpathoforganizationalstructure') literal in the
plugin source has a translation entry in the zh_CN MO file. Also flags dynamic
__(expr,...) calls (type/confidence) which rely on token keys being present."""
import os
import re
import struct

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DOMAIN = "fullpathoforganizationalstructure"

src_files = []
for root, dirs, files in os.walk(BASE):
    dirs[:] = [d for d in dirs if d not in (".workbuddy", "tools", "verify", "locales")]
    for fn in files:
        if fn.endswith((".php", ".twig")):
            src_files.append(os.path.join(root, fn))

# match __('literal', 'fullpathoforganizationalstructure') or __("literal", ...)
lit_re = re.compile(r"__\(\s*(['\"])([^'\"]*?)\1\s*,\s*['\"]" + re.escape(DOMAIN) + r"['\"]\s*\)")
dyn_re = re.compile(r"__\(\s*\$?[\w.]+[^\n]*?,\s*['\"]" + re.escape(DOMAIN) + r"['\"]\s*\)")

used_literals = set()
dynamic = []
for p in src_files:
    s = open(p, encoding="utf-8").read()
    for m in lit_re.finditer(s):
        used_literals.add(m.group(2))
    for m in dyn_re.finditer(s):
        dynamic.append((os.path.relpath(p, BASE), m.group(0)[:80]))

# read MO msgids
mo_path = os.path.join(BASE, "locales", "zh_CN.mo")
data = open(mo_path, "rb").read()
magic, rev, n, o_off, t_off, hsz, hoff = struct.unpack_from("<7I", data, 0)
mo_ids = set()
for i in range(n):
    ln, off = struct.unpack_from("<2I", data, o_off + i * 8)
    mo_ids.add(data[off:off + ln].decode("utf-8"))

missing = sorted(x for x in used_literals if x not in mo_ids)
print("Scanned {} source files, {} literal msgids, {} MO entries".format(len(src_files), len(used_literals), n))
if dynamic:
    print("Dynamic __() calls (verify token keys manually):")
    for f, code in dynamic:
        print("  {}: {}".format(f, code))
if missing:
    print("MISSING translations ({}):".format(len(missing)))
    for x in missing:
        print("  - " + repr(x))
    raise SystemExit(1)
print("OK: all literal msgids are covered by zh_CN.mo")

# verify dynamic token keys
tokens = ["ADD", "RENAME", "MOVE", "DELETE", "high", "medium", "low"]
miss_tok = [t for t in tokens if t not in mo_ids]
if miss_tok:
    print("MISSING dynamic token keys:", miss_tok)
    raise SystemExit(1)
print("OK: dynamic token keys covered:", ", ".join(tokens))
