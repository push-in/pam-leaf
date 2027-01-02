"""Tests of settings_gate.py: python3 -m unittest discover -s benchmarks"""

import json
import os
import subprocess
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from settings_gate import check  # noqa: E402

BASE = {
    "php": "8.5.14",
    "sapi": "pam",
    "opcache": True,
    "memory_limit": "128M",
    "realpath_cache_size": "4096K",
    "validate_timestamps": False,
    "extensions": 56,
}
# a worker with the tracing JIT, as pam start and conf/ set it
JIT = dict(BASE, jit="tracing", jit_on=True, jit_buffer_size=134217728)
# JIT=off on a PHP that has the JIT: opcache.jit=disable, no buffer
DISABLED = dict(BASE, jit="disable", jit_on=False, jit_buffer_size=0)
# a PHP built without the JIT (PAM's macOS build): no opcache.jit setting at all
NO_JIT = dict(BASE, jit=False, jit_on=False, jit_buffer_size=0)


class SettingsGateTest(unittest.TestCase):
    def test_jit_on_in_both_passes(self):
        self.assertIsNone(check("on", JIT, dict(JIT, sapi="frankenphp", php="8.6.1", extensions=79)))

    def test_jit_off_in_both_passes(self):
        self.assertIsNone(check("off", DISABLED, DISABLED))

    def test_jit_off_passes_a_php_built_without_the_jit_against_a_disabled_one(self):
        self.assertIsNone(check("off", NO_JIT, DISABLED))
        self.assertIsNone(check("off", DISABLED, NO_JIT))

    def test_jit_on_refuses_a_runtime_without_the_jit(self):
        for this in (NO_JIT, DISABLED):
            self.assertIn("the JIT is off", check("on", JIT, this))
        # the first runtime is checked against itself, so it is refused too
        self.assertIn("the JIT is off", check("on", NO_JIT, NO_JIT))

    def test_jit_off_refuses_a_runtime_with_the_jit_on(self):
        self.assertIn("the JIT is on, but JIT=off", check("off", DISABLED, JIT))
        self.assertIn("the JIT is on, but JIT=off", check("off", JIT, JIT))

    def test_opcache_off_is_refused_in_both_modes(self):
        self.assertIn("OPcache is off", check("on", JIT, dict(JIT, opcache=False)))
        self.assertIn("OPcache is off", check("off", DISABLED, dict(DISABLED, opcache=False)))

    def test_other_settings_must_match_in_both_modes(self):
        self.assertIn("'memory_limit': ('128M', '256M')", check("on", JIT, dict(JIT, memory_limit="256M")))
        self.assertIn("'validate_timestamps'", check("off", DISABLED, dict(DISABLED, validate_timestamps=True)))
        self.assertIn("'jit_buffer_size'", check("off", DISABLED, dict(DISABLED, jit_buffer_size=1048576)))

    def test_jit_mode_text_must_match_when_on(self):
        self.assertIn("'jit': ('tracing', 'function')", check("on", JIT, dict(JIT, jit="function")))

    def test_unknown_mode_is_refused(self):
        self.assertIn("JIT must be on or off", check("tracing", JIT, JIT))

    def test_command_line_exit_status_and_message(self):
        script = os.path.join(os.path.dirname(os.path.abspath(__file__)), "settings_gate.py")
        with tempfile.TemporaryDirectory() as d:
            paths = {}
            for name, data in (("first", DISABLED), ("jit", JIT)):
                paths[name] = os.path.join(d, name + ".json")
                with open(paths[name], "w") as f:
                    json.dump(data, f)
            ok = subprocess.run([sys.executable, script, "off", paths["first"], paths["first"]], capture_output=True, text=True)
            self.assertEqual((ok.returncode, ok.stderr), (0, ""))
            refused = subprocess.run([sys.executable, script, "off", paths["first"], paths["jit"]], capture_output=True, text=True)
            self.assertEqual(refused.returncode, 1)
            self.assertIn(f"run.sh: {paths['jit']}: the JIT is on, but JIT=off", refused.stderr)


if __name__ == "__main__":
    unittest.main()
