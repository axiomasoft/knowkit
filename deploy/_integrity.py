"""Shared non-following SHA-256, inventory, and module-loading helpers for deploy scripts."""

from __future__ import annotations

import hashlib
import importlib.util
import os
from pathlib import Path, PurePosixPath
import stat
from types import ModuleType

_CHUNK_BYTES = 1024 * 1024


def _digest_fd(descriptor: int, error_cls: type[Exception], error_message: str) -> str:
    info = os.fstat(descriptor)
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise error_cls(error_message)
    digest = hashlib.sha256()
    while chunk := os.read(descriptor, _CHUNK_BYTES):
        digest.update(chunk)
    return digest.hexdigest()


def digest_regular(
    path: Path,
    *,
    error_cls: type[Exception] = ValueError,
    error_message: str = "non-regular or linked artifact entry",
) -> str:
    """Hash a single-link regular file without following symlinks."""
    descriptor = os.open(path, os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW)
    try:
        return _digest_fd(descriptor, error_cls, error_message)
    finally:
        os.close(descriptor)


def digest_within(
    root: Path,
    relative: PurePosixPath,
    *,
    error_cls: type[Exception] = ValueError,
    error_message: str = "non-regular or linked artifact entry",
) -> str:
    """Traverse relative components under root using O_NOFOLLOW + dir_fd and hash the regular leaf."""
    flags = os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW
    descriptor = os.open(root, flags | os.O_DIRECTORY)
    try:
        for part in relative.parts:
            child = os.open(part, flags, dir_fd=descriptor)
            os.close(descriptor)
            descriptor = child
        return _digest_fd(descriptor, error_cls, error_message)
    finally:
        os.close(descriptor)


def collect_inventory_paths(
    root: Path,
    *,
    exclude: set[str] | frozenset[str] = frozenset(),
    error_cls: type[Exception] = ValueError,
    error_message: str = "non-regular or linked artifact entry",
) -> set[str]:
    """Walk root validating every non-directory entry is a single-link regular file (including excluded paths)."""
    paths: set[str] = set()
    for path in sorted(root.rglob("*")):
        info = path.lstat()
        if stat.S_ISDIR(info.st_mode):
            continue
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
            raise error_cls(error_message)
        relative = path.relative_to(root).as_posix()
        if relative not in exclude:
            paths.add(relative)
    return paths


def collect_inventory(
    root: Path,
    *,
    exclude: set[str] | frozenset[str] = frozenset(),
    error_cls: type[Exception] = ValueError,
    error_message: str = "non-regular or linked artifact entry",
) -> dict[str, str]:
    """Walk root, reject symlinks/hardlinks/special files (even on excluded names), and hash remaining files."""
    inventory: dict[str, str] = {}
    for path in sorted(root.rglob("*")):
        info = path.lstat()
        if stat.S_ISDIR(info.st_mode):
            continue
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
            raise error_cls(error_message)
        relative = path.relative_to(root).as_posix()
        if relative not in exclude:
            inventory[relative] = digest_regular(
                path, error_cls=error_cls, error_message=error_message
            )
    return inventory


def load_module(name: str, path: Path) -> ModuleType:
    """Safely load a Python module from an explicit file path."""
    spec = importlib.util.spec_from_file_location(name, path)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"cannot load module {name!r} from {path}")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module
