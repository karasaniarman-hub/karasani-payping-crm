#!/usr/bin/python3
"""Stage a reviewed GitHub Actions checkout into an isolated Sandbox release.
This helper copies files only. It never executes source or changes any runtime.
"""
import os
import pathlib
import re
import shutil
import stat
import sys

BRANCH = "assistant/sandbox-deploy-path"
EXPECTED_SOURCE = pathlib.Path(
    "/opt/actions-runner/karasani-sandbox/karasani-payping-crm/karasani-payping-crm/payping-source"
)
SANDBOX = pathlib.Path("/opt/karasani/staging/payping-crm-app-sbx-20261210")
RELEASES = SANDBOX / "releases"
RUNNER_UID = 1004
MAX_FILES = 8000
MAX_FILE_SIZE = 50 * 1024 * 1024
MAX_EXPANDED = 300 * 1024 * 1024
DENY_DIRS = {".git", "private", "uploads", "invoices", "logs", "backups", "secrets"}
DENY_SUFFIXES = {".pem", ".key", ".p12", ".pfx", ".crt", ".cer"}


def fail(message):
    raise SystemExit("ERROR: " + message)


def ensure_no_symlink_components(path):
    path = pathlib.Path(os.path.abspath(str(path)))
    current = pathlib.Path(path.anchor)
    for part in path.parts[1:]:
        current = current / part
        try:
            if current.is_symlink():
                fail("symlink in trusted path: " + str(current))
        except OSError:
            fail("cannot inspect trusted path: " + str(current))
    return path


def main():
    if os.geteuid() != 0:
        fail("must run as root")
    lines = sys.stdin.read().splitlines()
    if len(lines) != 3:
        fail("expected checkout path, branch name, and full commit SHA on stdin")
    source_arg, branch, commit = lines
    if branch != BRANCH:
        fail("branch is not allowlisted")
    if not re.fullmatch(r"[0-9a-f]{40}", commit):
        fail("invalid full commit SHA")

    source = ensure_no_symlink_components(source_arg)
    expected_source = ensure_no_symlink_components(EXPECTED_SOURCE)
    if source != expected_source:
        fail("checkout path does not match the observed Runner workspace path")
    if not source.is_dir():
        fail("checkout directory is missing")
    if source.stat().st_uid != RUNNER_UID:
        fail("checkout directory is not owned by the dedicated Runner account")

    sandbox = ensure_no_symlink_components(SANDBOX)
    if not sandbox.is_dir():
        fail("official Sandbox source root is missing")
    releases = ensure_no_symlink_components(RELEASES)
    releases.mkdir(mode=0o750, parents=False, exist_ok=True)
    if not releases.is_dir() or releases.stat().st_uid != 0:
        fail("release directory must be a root-owned real directory")

    destination = releases / commit
    try:
        destination.mkdir(mode=0o750, exist_ok=False)
    except FileExistsError:
        fail("this commit already has a release; refusing to overwrite")

    files = 0
    copied_bytes = 0
    try:
        for root, dirs, names in os.walk(source, topdown=True, followlinks=False):
            root_path = pathlib.Path(root)
            kept_dirs = []
            for name in sorted(dirs):
                item = root_path / name
                if name in DENY_DIRS or name.startswith(".env"):
                    continue
                info = item.lstat()
                if stat.S_ISLNK(info.st_mode) or not stat.S_ISDIR(info.st_mode):
                    fail("non-directory or symlink encountered in source tree")
                kept_dirs.append(name)
            dirs[:] = kept_dirs

            relative_root = root_path.relative_to(source)
            target_root = destination / relative_root
            target_root.mkdir(mode=0o755, parents=True, exist_ok=True)

            for name in sorted(names):
                if name.startswith(".env") or pathlib.Path(name).suffix.lower() in DENY_SUFFIXES:
                    continue
                source_file = root_path / name
                info = source_file.lstat()
                if (not stat.S_ISREG(info.st_mode) or stat.S_ISLNK(info.st_mode)
                        or info.st_nlink != 1 or info.st_uid != RUNNER_UID):
                    fail("source contains a non-regular, linked, special, or untrusted-owner file")
                if info.st_size > MAX_FILE_SIZE:
                    fail("individual source file exceeds size limit")
                files += 1
                copied_bytes += info.st_size
                if files > MAX_FILES or copied_bytes > MAX_EXPANDED:
                    fail("source tree exceeds file-count or expanded-size limit")

                target = target_root / name
                fd_in = os.open(source_file, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0))
                fd_out = os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL |
                                 getattr(os, "O_NOFOLLOW", 0),
                                 0o755 if info.st_mode & 0o111 else 0o644)
                with os.fdopen(fd_in, "rb") as src, os.fdopen(fd_out, "wb") as dst:
                    opened = os.fstat(src.fileno())
                    if (not stat.S_ISREG(opened.st_mode) or opened.st_uid != RUNNER_UID
                            or opened.st_nlink != 1 or opened.st_ino != info.st_ino
                            or opened.st_dev != info.st_dev):
                        fail("source file changed during staging")
                    shutil.copyfileobj(src, dst, length=1024 * 1024)

        (destination / "DEPLOYED_COMMIT.txt").write_text(commit + "\n", encoding="ascii")
        (destination / "DEPLOYED_REF.txt").write_text(branch + "\n", encoding="ascii")
        for root, dirs, names in os.walk(destination):
            os.chown(root, 0, 0)
            for name in names:
                os.chown(pathlib.Path(root) / name, 0, 0, follow_symlinks=False)

        print("STAGE_SOURCE=SUCCESS")
        print("COMMIT_SHA=" + commit)
        print("BRANCH=" + branch)
        print("RELEASE_PATH=" + str(destination))
        print("FILES_COPIED=" + str(files))
        print("BYTES_COPIED=" + str(copied_bytes))
        print("RUNTIME_CHANGED=NO")
    except BaseException:
        shutil.rmtree(destination)
        raise


if __name__ == "__main__":
    main()
