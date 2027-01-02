"""The PHP settings check of run.sh.

    python3 settings_gate.py MODE FIRST.json THIS.json

FIRST.json and THIS.json are the /settings answers of a live worker of the
first runtime and of the one being checked (the same file for the first).
MODE is run.sh's JIT variable:

- on: OPcache and the JIT must be on in THIS, and every setting below must be
  the same as in FIRST, the JIT mode included;
- off: OPcache must be on and the JIT off in THIS, and every setting but the
  JIT mode text must be the same as in FIRST. A PHP built without the JIT has
  no opcache.jit setting (ini_get() gives false) while one that has the JIT
  reports "disable", and both run the same way.

Exits 0 when THIS passes, and with the reason on stderr otherwise.
"""

import json
import sys

KEYS = ["opcache", "jit", "jit_on", "jit_buffer_size", "validate_timestamps", "memory_limit", "realpath_cache_size"]
MODES = ("on", "off")


def check(mode, first, this):
    """The reason this runtime's settings are refused, or None."""
    if mode not in MODES:
        return f"JIT must be on or off, not {mode!r}"
    if not this["opcache"]:
        return f"OPcache is off: {this}"
    if mode == "on" and not this["jit_on"]:
        return f"the JIT is off (run with JIT=off to compare runtimes without it): {this}"
    if mode == "off" and this["jit_on"]:
        return f"the JIT is on, but JIT=off: {this}"
    keys = KEYS if mode == "on" else [k for k in KEYS if k != "jit"]
    diff = {k: (first[k], this[k]) for k in keys if first[k] != this[k]}
    if diff:
        return f"PHP settings differ from the first runtime's (first, this one): {diff}"
    return None


def main(argv):
    if len(argv) != 4:
        sys.exit("usage: settings_gate.py MODE FIRST.json THIS.json")
    with open(argv[2]) as f:
        first = json.load(f)
    with open(argv[3]) as f:
        this = json.load(f)
    reason = check(argv[1], first, this)
    if reason is not None:
        sys.exit(f"run.sh: {argv[3]}: {reason}")


if __name__ == "__main__":
    main(sys.argv)
