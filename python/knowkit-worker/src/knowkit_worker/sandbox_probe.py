"""Executable preflight, run inside exactly the sandbox used by a job."""

import ctypes
import errno
import os
from pathlib import Path
import socket
import threading

_CLONE_THREAD = 0x00010000
_CLONE_NEWUSER = 0x10000000

_SYSCALL_NUMBERS: dict[str, dict[str, int]] = {
    "x86_64": {
        "clone": 56,
        "pivot_root": 155,
        "chroot": 161,
        "process_vm_readv": 310,
        "fsopen": 430,
    },
    "aarch64": {
        "clone": 220,
        "pivot_root": 41,
        "chroot": 51,
        "process_vm_readv": 270,
        "fsopen": 430,
    },
}


def _check_seccomp_rules() -> bool:
    numbers = _SYSCALL_NUMBERS.get(os.uname().machine)
    if numbers is None:
        return True
    libc = ctypes.CDLL(None, use_errno=True)
    # Passing CLONE_THREAD without CLONE_SIGHAND guarantees kernel copy_process()
    # returns EINVAL (never forks) if seccomp is absent, and EPERM if seccomp blocks it.
    ctypes.set_errno(0)
    if libc.syscall(numbers["clone"], _CLONE_NEWUSER | _CLONE_THREAD, 0, 0, 0, 0) != -1:
        return False
    if ctypes.get_errno() != errno.EPERM:
        return False
    for name in ("pivot_root", "chroot", "process_vm_readv", "fsopen"):
        ctypes.set_errno(0)
        if libc.syscall(numbers[name], 0, 0, 0, 0, 0, 0) != -1:
            return False
        if ctypes.get_errno() != errno.EPERM:
            return False
    seen: list[bool] = []
    thread = threading.Thread(target=lambda: seen.append(True))
    thread.start()
    thread.join(2)
    return seen == [True]


def main() -> int:
    try:
        if os.getuid() == 0 or not Path("/bom.json").is_file():
            return 4
        try:
            socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        except OSError as exc:
            if exc.errno != errno.EPERM:
                return 4
        else:
            return 4
        try:
            Path("/input/probe-write").write_bytes(b"x")
        except OSError as exc:
            if exc.errno not in (errno.EROFS, errno.EACCES):
                return 4
        else:
            return 4
        if not _check_seccomp_rules():
            return 4
        if set(os.environ) - {"PATH", "LANG", "LC_CTYPE", "PYTHONDONTWRITEBYTECODE", "PWD"}:
            return 4
        return 0
    except Exception:
        return 4


if __name__ == "__main__":
    raise SystemExit(main())
