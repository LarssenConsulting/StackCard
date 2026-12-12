import contextlib
import io
import unittest

from discover_agent import snapshot, trace, util
from discover_agent.sections import core
from discover_agent.sections.core import Collected


def captured(fn):
    err = io.StringIO()
    with contextlib.redirect_stderr(err):
        fn()
    return err.getvalue()


class TraceTest(unittest.TestCase):
    def tearDown(self):
        trace.enabled = False

    def build(self):
        def broken():
            raise RuntimeError("boom")

        def sections_runner(due):
            return core.run_all(due, registry={"kernel": lambda: Collected({"release": "6.8"}, {})})

        snapshot.build_snapshot(collectors={"server": lambda: {"hostname": "web01"}, "mysql": broken},
                                section_runner=sections_runner)

    def test_verbose_off_prints_nothing(self):
        trace.enabled = False
        self.assertEqual(captured(self.build), "")

    def test_verbose_reports_each_collector_and_section(self):
        trace.enabled = True
        out = captured(self.build)
        self.assertRegex(out, r"\[\d\d:\d\d:\d\d\] collecteur server : \d+\.\d s")
        self.assertIn("collecteur mysql : échec après", out)
        self.assertIn("RuntimeError: boom", out)
        self.assertRegex(out, r"section kernel : \d+\.\d s")

    def run_fake(self, elapsed):
        from unittest import mock

        done = mock.Mock(returncode=0, stdout="", stderr="")
        clock = iter([100.0, 100.0 + elapsed])
        with mock.patch.object(util.subprocess, "run", return_value=done), \
                mock.patch.object(util.time, "monotonic", lambda: next(clock)):
            return captured(lambda: util.run(["/usr/bin/apt-get", "-s", "dist-upgrade"]))

    def test_verbose_names_a_slow_command(self):
        trace.enabled = True
        self.assertIn("commande lente (3.5 s) : /usr/bin/apt-get -s dist-upgrade", self.run_fake(3.5))

    def test_a_quick_command_is_not_reported(self):
        trace.enabled = True
        self.assertEqual(self.run_fake(0.2), "")
