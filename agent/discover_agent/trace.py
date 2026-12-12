"""Optional progress lines for `-v`: one timestamped line per step on stderr. Off by default, so the
systemd timer stays silent; it never changes what is collected or sent."""

import contextlib
import sys
import time

enabled = False


def emit(message):
    if enabled:
        print(f"[{time.strftime('%H:%M:%S')}] {message}", file=sys.stderr, flush=True)


@contextlib.contextmanager
def step(label):
    """Time a step: « label… » when it starts, then « label : 1.2 s » (or the error) when it ends."""
    if not enabled:
        yield
        return
    emit(f"{label}…")
    started = time.monotonic()
    try:
        yield
    except BaseException as exc:
        emit(f"{label} : échec après {time.monotonic() - started:.1f} s ({type(exc).__name__}: {exc})")
        raise
    emit(f"{label} : {time.monotonic() - started:.1f} s")
