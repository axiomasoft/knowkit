"""Restore process settings after each offline parser job, including failures."""

from contextlib import contextmanager
import logging
import os
import resource

from .protocol import Refusal

MAX_DOCLING_PAGES_CEILING = 1000
DEFAULT_DOCLING_MEMORY_BYTES = 2 * 1024 * 1024 * 1024


def current_rss_bytes() -> int:
    """Return current process resident set size (RSS) in bytes."""
    try:
        with open("/proc/self/statm", "r", encoding="ascii") as handle:
            fields = handle.read().split()
        if len(fields) >= 2:
            return int(fields[1]) * os.sysconf("SC_PAGE_SIZE")
    except OSError:
        pass
    return int(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss) * 1024


@contextmanager
def docling_resource_caps(
    max_pages: int,
    max_memory_bytes: int,
    *,
    enforce_absolute_rss: bool = False,
):
    """Validate and enforce Docling page and memory caps fail-closed."""
    if isinstance(max_pages, bool) or not isinstance(max_pages, int) or max_pages < 1 or max_pages > MAX_DOCLING_PAGES_CEILING:
        raise Refusal("page_limit")
    if isinstance(max_memory_bytes, bool) or not isinstance(max_memory_bytes, int) or max_memory_bytes < 1:
        raise Refusal("memory_limit")

    baseline_rss = current_rss_bytes()

    def check_memory(extra_bytes: int = 0) -> None:
        rss = current_rss_bytes()
        if enforce_absolute_rss and rss + extra_bytes > max_memory_bytes:
            raise Refusal("memory_limit")
        if (rss - baseline_rss) + extra_bytes > max_memory_bytes:
            raise Refusal("memory_limit")

    try:
        yield check_memory
        check_memory()
    except MemoryError:
        raise Refusal("memory_limit") from None


@contextmanager
def offline_environment(native_root=None):
    values = dict(HOME=os.environ.get("HOME", "/tmp"), HF_HUB_OFFLINE="1",
                  TRANSFORMERS_OFFLINE="1", OMP_NUM_THREADS="2",
                  OPENBLAS_NUM_THREADS="2", MKL_NUM_THREADS="2")
    if native_root is not None:
        values["TESSDATA_PREFIX"] = str(native_root / "tessdata")
    previous = dict(os.environ)
    previous_logging = logging.root.manager.disable
    try:
        os.environ.update(values)
        logging.disable(logging.CRITICAL)
        yield
    finally:
        logging.disable(previous_logging)
        # Imports (for example native imaging libraries) can mutate keys too.
        for key in os.environ.keys() - previous.keys():
            os.environ.pop(key, None)
        os.environ.update(previous)
