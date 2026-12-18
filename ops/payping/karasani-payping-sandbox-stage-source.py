#!/usr/bin/python3
"""Stage a reviewed Git commit into the isolated PayPing Sandbox; never deploy or execute it."""
import io
import os
import pathlib
import re
import shutil
import subprocess
import sys
import tarfile

REPO_URLS = {
    "https://github.com/karasaniarman-hub/karasani-payping-crm.git",
    "https://github.com/karasaniarman-hub/karasani-payping-crm",
    "git@github.com:karasaniarman-hub/karasani-payping-crm.git",
}
BRANCH = "assistant/sandbox-deploy-path"
RUNNER_WORK = pathlib.Path("/opt/actions-runner/_work").resolve()
SANDBOX = pathlib.Path("/opt/karasani/staging/payping-crm-app-sbx-20261210").resolve()
RELEASES = SANDBOX / "releases"
MAX_ARCHIVE = 150 * 1024 * 1024
MAX_FILES = 8000
MAX_EXPANDED = 300 * 1024 * 1024
DENY_PARTS = {".git", "private", "uploads", "invoices", "logs", "backups", "secrets"}
DENY_SUFFIXES = {".pem", ".key", ".p12", ".pfx"}

def git(src, *args):
    return subprocess.run(["git", "-C", str(src), *args], check=True,
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True).stdout.strip()

def main():
    if os.geteuid() != 0:
        raise SystemExit("ERROR: must run as root")
    lines = sys.stdin.read().splitlines()
    if len(lines) != 3:
        raise SystemExit("ERROR: expected checkout path, branch name, and full commit SHA on stdin")
    src_raw, branch, expected = lines
    if branch != BRANCH:
        raise SystemExit("ERROR: deployment branch is not allowlisted")
    if not re.fullmatch(r"[0-9a-f]{40}", expected):
        raise SystemExit("ERROR: invalid full commit SHA")
    src = pathlib.Path(src_raw).resolve(strict=True)
    if not src.is_dir() or not src.is_relative_to(RUNNER_WORK):
        raise SystemExit("ERROR: source must be inside the self-hosted Runner workspace")
    if git(src, "remote", "get-url", "origin") not in REPO_URLS:
        raise SystemExit("ERROR: unexpected Git origin")
    if git(src, "rev-parse", "HEAD") != expected:
        raise SystemExit("ERROR: checked-out commit does not match requested SHA")
    if git(src, "status", "--porcelain"):
        raise SystemExit("ERROR: checkout is not clean")

    archive = subprocess.run(["git", "-C", str(src), "archive", "--format=tar", expected],
                              check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    if len(archive.stdout) > MAX_ARCHIVE:
        raise SystemExit("ERROR: source archive exceeds size limit")

    RELEASES.mkdir(mode=0o750, parents=True, exist_ok=True)
    if RELEASES.is_symlink() or not RELEASES.is_dir() or RELEASES.stat().st_uid != 0:
        raise SystemExit("ERROR: release directory is not a root-owned real directory")
    dest = RELEASES / expected
    dest.mkdir(mode=0o750, exist_ok=False)
    count = total = 0
    try:
        with tarfile.open(fileobj=io.BytesIO(archive.stdout), mode="r:") as tf:
            for member in tf:
                name = pathlib.PurePosixPath(member.name)
                if name.is_absolute() or not name.parts or any(p in ("", ".", "..") for p in name.parts):
                    raise ValueError("unsafe archive path")
                if any(p in DENY_PARTS for p in name.parts):
                    continue
                base = name.name
                if base.startswith(".env") or pathlib.PurePosixPath(base).suffix.lower() in DENY_SUFFIXES:
                    continue
                target = dest.joinpath(*name.parts)
                if member.isdir():
                    target.mkdir(mode=0o755, parents=True, exist_ok=True)
                    continue
                if not member.isfile():
                    raise ValueError("archive contains a non-regular file")
                count += 1
                total += member.size
                if count > MAX_FILES or total > MAX_EXPANDED:
                    raise ValueError("archive exceeds file or expanded-size limit")
                target.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
                data = tf.extractfile(member).read()
                fd = os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_NOFOLLOW", 0), 0o755 if member.mode & 0o111 else 0o644)
                with os.fdopen(fd, "wb") as out:
                    out.write(data)
        (dest / "DEPLOYED_COMMIT.txt").write_text(expected + "\n", encoding="ascii")
        os.chown(dest, 0, 0)
        print("STAGE_SOURCE=SUCCESS")
        print("COMMIT_SHA=" + expected)
        print("RELEASE_PATH=" + str(dest))
        print("FILES_COPIED=" + str(count))
        print("BYTES_COPIED=" + str(total))
        print("RUNTIME_CHANGED=NO")
    except Exception:
        shutil.rmtree(dest)
        raise

if __name__ == "__main__":
    main()
