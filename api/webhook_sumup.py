#!/usr/bin/env python3
"""SumUp webhook receiver for QR pay-per-print.

Never trusts the incoming webhook payload on its own: verifies every
``CHECKOUT_STATUS_CHANGED`` event server-side against SumUp's Checkouts API
before triggering ``sumup_print_wrapper.php`` under an exclusive job lock.
"""

from __future__ import annotations

import contextlib
import json
import os
import re
import subprocess
import sys
import tempfile
from decimal import Decimal, InvalidOperation
from pathlib import Path

import requests
from flask import Flask, jsonify, request

try:
    import fcntl
except ImportError:  # pragma: no cover - Windows test environments
    fcntl = None

try:
    import msvcrt
except ImportError:  # pragma: no cover - POSIX runtime
    msvcrt = None

REPO_ROOT = Path(__file__).resolve().parent.parent
JOB_FILE = Path(
    os.environ.get(
        "PHOTOBOOTH_PAYMENT_JOB_FILE",
        REPO_ROOT / "var" / "run" / "payments" / "current_print.json",
    )
)
LOCK_FILE = Path(
    os.environ.get(
        "PHOTOBOOTH_PAYMENT_LOCK_FILE",
        REPO_ROOT / "var" / "run" / "payments" / "current_print.lock",
    )
)
PRINT_SCRIPT = Path(
    os.environ.get(
        "PHOTOBOOTH_PRINT_SCRIPT", REPO_ROOT / "api" / "sumup_print_wrapper.php"
    )
)
TOKEN_FILE = Path(
    os.environ.get(
        "PHOTOBOOTH_SUMUP_TOKEN_FILE", REPO_ROOT / "config" / "sumup_token.txt"
    )
)

API_BASE_V01 = "https://api.sumup.com/v0.1"
CHECKOUT_ID_RE = re.compile(r"^[A-Za-z0-9_-]{8,128}$")
SAFE_FILENAME_RE = re.compile(r"^[A-Za-z0-9._-]+$")
PRINT_OK_STATUSES = {"ok", "locking", "queued"}
TERMINAL_NON_PAID_STATUSES = {"failed", "cancelled", "expired"}

app = Flask(__name__)


def ensure_private_dir(path: Path) -> None:
    os.makedirs(path, mode=0o700, exist_ok=True)
    try:
        os.chmod(path, 0o700)
    except OSError:
        pass


@contextlib.contextmanager
def file_lock(lock_path: Path):
    ensure_private_dir(lock_path.parent)
    with open(lock_path, "a+b") as handle:
        if fcntl is not None:
            fcntl.flock(handle.fileno(), fcntl.LOCK_EX)
        elif msvcrt is not None:
            handle.seek(0)
            msvcrt.locking(handle.fileno(), msvcrt.LK_LOCK, 1)
        try:
            yield
        finally:
            if fcntl is not None:
                fcntl.flock(handle.fileno(), fcntl.LOCK_UN)
            elif msvcrt is not None:
                handle.seek(0)
                msvcrt.locking(handle.fileno(), msvcrt.LK_UNLCK, 1)


def atomic_write_json(path: Path, data: dict) -> None:
    ensure_private_dir(path.parent)
    fd, tmp_name = tempfile.mkstemp(
        prefix=".payment_", suffix=".tmp", dir=str(path.parent)
    )
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as tmp_file:
            json.dump(data, tmp_file, indent=2)
            tmp_file.flush()
            os.fsync(tmp_file.fileno())
        try:
            os.chmod(tmp_name, 0o600)
        except OSError:
            pass
        os.replace(tmp_name, path)
    except Exception:
        try:
            os.unlink(tmp_name)
        except OSError:
            pass
        raise


def load_access_token(token_file: Path = TOKEN_FILE) -> str:
    env_token = os.environ.get("SUMUP_ACCESS_TOKEN", "").strip()
    if env_token:
        return env_token
    token = token_file.read_text(encoding="utf-8").strip()
    if not token:
        raise RuntimeError("Token file is empty")
    return token


def is_valid_filename(filename: str) -> bool:
    return bool(
        filename
        and filename == os.path.basename(filename)
        and ".." not in filename
        and SAFE_FILENAME_RE.fullmatch(filename)
    )


def parse_print_result(returncode: int, stdout: str) -> tuple[bool, str]:
    if returncode != 0:
        return False, f"exit_code_{returncode}"
    text = (stdout or "").strip()
    if not text:
        return False, "empty_output"
    try:
        payload = json.loads(text)
    except json.JSONDecodeError:
        return False, "invalid_json"
    if not isinstance(payload, dict):
        return False, "invalid_json"
    status = str(payload.get("status", ""))
    if status in PRINT_OK_STATUSES:
        return True, status
    return False, str(payload.get("error", status or "print_error"))


def amount_matches_cents(raw_amount: object, expected_amount_cents: int) -> bool:
    if expected_amount_cents <= 0 or raw_amount is None or isinstance(raw_amount, bool):
        return False
    try:
        remote_amount = Decimal(str(raw_amount).strip())
    except InvalidOperation:
        return False
    if not remote_amount.is_finite():
        return False
    return remote_amount * 100 == Decimal(expected_amount_cents)


def fetch_checkout(checkout_id: str, token_file: Path = TOKEN_FILE) -> dict:
    access_token = load_access_token(token_file)
    response = requests.get(
        f"{API_BASE_V01}/checkouts/{checkout_id}",
        headers={"Authorization": f"Bearer {access_token}"},
        timeout=20,
    )
    if response.status_code != 200:
        raise RuntimeError(
            f"SumUp checkout lookup failed with HTTP {response.status_code}"
        )
    data = response.json()
    if not isinstance(data, dict):
        raise RuntimeError("SumUp checkout response was not a JSON object")
    return data


def process_verified_checkout(
    checkout_id: str,
    checkout: dict,
    job_file: Path = JOB_FILE,
    lock_file: Path = LOCK_FILE,
    print_script: Path = PRINT_SCRIPT,
) -> tuple[str, int]:
    if not isinstance(checkout, dict):
        return "invalid_payload", 400

    remote_id = str(checkout.get("id", "")).strip()
    remote_status = str(checkout.get("status", "")).strip().upper()
    if remote_id != checkout_id:
        return "id_mismatch", 400

    if remote_status in ("FAILED", "CANCELLED", "EXPIRED"):
        terminal = remote_status.lower()
        with file_lock(lock_file):
            if job_file.exists():
                job = json.loads(job_file.read_text(encoding="utf-8"))
                if (
                    isinstance(job, dict)
                    and job.get("checkout_id") == checkout_id
                    and not job.get("paid")
                    and not job.get("printed")
                    and job.get("payment_status") != "cancelled"
                ):
                    job["qr_status"] = terminal
                    mode = str(job.get("mode", "qr"))
                    if mode == "both":
                        solo_status = str(job.get("solo_status", "pending"))
                        if solo_status in TERMINAL_NON_PAID_STATUSES:
                            job["payment_status"] = terminal
                    else:
                        job["payment_status"] = terminal
                    atomic_write_json(job_file, job)
        return "not_paid", 200

    if remote_status != "PAID":
        return "ignored", 200

    with file_lock(lock_file):
        if not job_file.exists():
            return "no_job", 200

        job = json.loads(job_file.read_text(encoding="utf-8"))
        if not isinstance(job, dict):
            return "invalid_job", 200

        expected_checkout_id = str(job.get("checkout_id", "")).strip()
        if not expected_checkout_id or expected_checkout_id != checkout_id:
            return "mismatch", 200

        if (
            job.get("payment_status") == "cancelled"
            or job.get("qr_status") == "cancelled"
        ):
            job["late_paid_after_cancel"] = True
            atomic_write_json(job_file, job)
            print(
                f"WARNING: checkout {checkout_id} paid after cancellation; print skipped",
                file=sys.stderr,
            )
            return "cancelled_after_payment", 200

        if job.get("printed"):
            return "already_printed", 200

        expected_amount_cents = int(job.get("amount_cents", 0))
        expected_currency = str(job.get("currency", "EUR")).strip().upper()
        remote_currency = str(checkout.get("currency", "")).strip().upper()

        if not amount_matches_cents(checkout.get("amount"), expected_amount_cents):
            return "amount_mismatch", 400
        if remote_currency != expected_currency:
            return "currency_mismatch", 400

        filename = str(job.get("filename", ""))
        if not is_valid_filename(filename):
            return "invalid_job", 200

        try:
            copies = max(1, min(100, int(job.get("copies", 1))))
        except (TypeError, ValueError):
            copies = 1

        cmd = ["php", str(print_script), filename, str(copies)]
        try:
            result = subprocess.run(
                cmd,
                capture_output=True,
                text=True,
                cwd=str(print_script.parent),
                timeout=60,
            )
        except (OSError, subprocess.SubprocessError) as exc:
            print(f"ERROR: print command failed to run: {exc}", file=sys.stderr)
            job["paid"] = True
            job["printed"] = False
            job["qr_status"] = "paid"
            job["payment_status"] = "print_failed"
            atomic_write_json(job_file, job)
            return "print_failed", 500

        ok, _detail = parse_print_result(result.returncode, result.stdout)

        job["paid"] = True
        job["printed"] = ok
        job["qr_status"] = "paid"
        job["payment_status"] = "printed" if ok else "print_failed"
        atomic_write_json(job_file, job)

        return ("printed", 200) if ok else ("print_failed", 500)


@app.route("/sumup/webhook", methods=["POST"])
def sumup_webhook():
    try:
        data = request.get_json(force=True, silent=True)
        if not isinstance(data, dict):
            return jsonify({"status": "invalid_payload"}), 400

        if data.get("event_type") != "CHECKOUT_STATUS_CHANGED":
            return jsonify({"status": "ignored"}), 200

        checkout_id = str(data.get("id", "")).strip()
        if not CHECKOUT_ID_RE.fullmatch(checkout_id):
            return jsonify({"status": "invalid_checkout_id"}), 400

        checkout = fetch_checkout(checkout_id)
        status, http_code = process_verified_checkout(checkout_id, checkout)
        return jsonify({"status": status}), http_code
    except (
        OSError,
        RuntimeError,
        ValueError,
        requests.RequestException,
        subprocess.SubprocessError,
    ):
        return jsonify({"status": "error"}), 500


if __name__ == "__main__":
    app.run(host="127.0.0.1", port=5000)
