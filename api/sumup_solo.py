#!/usr/bin/env python3
"""Start a SumUp Solo reader checkout and poll until completion.

Reads JSON configuration either from stdin or from ``--job-config <path>``
(which is unlinked immediately after reading so secrets never appear in argv
or remain on disk).
"""

from __future__ import annotations

import argparse
import contextlib
import json
import os
import re
import subprocess
import sys
import tempfile
import time
import uuid
from datetime import datetime
from pathlib import Path
from urllib.parse import quote

import requests

try:
    import fcntl
except ImportError:  # pragma: no cover - Windows test environments
    fcntl = None

try:
    import msvcrt
except ImportError:  # pragma: no cover - POSIX runtime
    msvcrt = None

REPO_ROOT = Path(__file__).resolve().parent.parent
DEFAULT_TOKEN_FILE = REPO_ROOT / "config" / "sumup_token.txt"
DEFAULT_PRINT_SCRIPT = REPO_ROOT / "api" / "sumup_print_wrapper.php"

POLL_INTERVAL = 3
DEFAULT_TIMEOUT_SECONDS = 180
MIN_TIMEOUT_SECONDS = 10
MAX_TIMEOUT_SECONDS = 300

API_BASE_V01 = "https://api.sumup.com/v0.1"
API_BASE_V21 = "https://api.sumup.com/v2.1"

SAFE_FILENAME_RE = re.compile(r"^[A-Za-z0-9._-]+$")
PRINT_OK_STATUSES = {"ok", "locking", "queued"}
TERMINAL_NON_PAID_STATUSES = {"failed", "cancelled", "expired"}


def resolve_repo_path(path_value: str | None, default_path: Path) -> Path:
    if not path_value:
        return default_path
    candidate = Path(path_value)
    if candidate.is_absolute():
        return candidate
    return REPO_ROOT / candidate


def ensure_private_dir(path: Path) -> None:
    os.makedirs(path, mode=0o700, exist_ok=True)
    try:
        os.chmod(path, 0o700)
    except OSError:
        pass


def load_access_token(token_file: Path) -> str:
    try:
        token = token_file.read_text(encoding="utf-8").strip()
    except OSError as exc:
        raise RuntimeError(f"Token file unreadable: {exc}") from exc

    if not token:
        raise RuntimeError("Token file is empty")
    return token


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


def is_valid_identifier(value: str) -> bool:
    if not value:
        return False
    return not any(
        bad in value for bad in ("/", "\\", "..", "?", "#", "\r", "\n", "\x00")
    )


def validate_config(raw: dict) -> dict:
    if not isinstance(raw, dict):
        raise ValueError("Configuration payload must be a JSON object")

    merchant_code = str(raw.get("merchant_code", "")).strip()
    reader_id = str(raw.get("reader_id", "")).strip()
    affiliate_key = str(raw.get("affiliate_key", "")).strip()
    currency = str(raw.get("currency", "EUR")).strip().upper() or "EUR"
    description = (
        str(raw.get("description", "Photobooth print")).strip() or "Photobooth print"
    )
    token_file_raw = str(raw.get("token_file", "")).strip() or None
    job_id = str(raw.get("job_id", "")).strip()
    job_file_raw = str(raw.get("job_file", "")).strip() or None
    lock_file_raw = str(raw.get("lock_file", "")).strip() or None
    print_script_raw = str(raw.get("print_script", "")).strip() or None

    try:
        amount_cents = int(raw.get("amount_cents", 0))
    except (TypeError, ValueError) as exc:
        raise ValueError("amount_cents must be an integer") from exc

    try:
        timeout_seconds = int(raw.get("timeout_seconds", DEFAULT_TIMEOUT_SECONDS))
    except (TypeError, ValueError):
        timeout_seconds = DEFAULT_TIMEOUT_SECONDS
    timeout_seconds = max(
        MIN_TIMEOUT_SECONDS, min(MAX_TIMEOUT_SECONDS, timeout_seconds)
    )

    if not is_valid_identifier(merchant_code):
        raise ValueError("merchant_code is missing or invalid")
    if not is_valid_identifier(reader_id):
        raise ValueError("reader_id is missing or invalid")
    if not affiliate_key:
        raise ValueError("affiliate_key is missing")
    if amount_cents <= 0 or amount_cents > 100000:
        raise ValueError("amount_cents is out of range")

    return {
        "merchant_code": merchant_code,
        "reader_id": reader_id,
        "affiliate_key": affiliate_key,
        "amount_cents": amount_cents,
        "currency": currency,
        "description": description,
        "timeout_seconds": timeout_seconds,
        "token_file": resolve_repo_path(token_file_raw, DEFAULT_TOKEN_FILE),
        "job_id": job_id,
        "job_file": Path(job_file_raw) if job_file_raw else None,
        "lock_file": Path(lock_file_raw) if lock_file_raw else None,
        "print_script": resolve_repo_path(print_script_raw, DEFAULT_PRINT_SCRIPT),
    }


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


def should_abort_job(cfg: dict) -> bool:
    """Return True if the tracked job was superseded, cancelled, paid, or printed."""
    job_file: Path | None = cfg["job_file"]
    lock_file: Path | None = cfg["lock_file"]
    expected_job_id = cfg["job_id"]
    if not job_file or not lock_file or not expected_job_id:
        return False

    with file_lock(lock_file):
        if not job_file.exists():
            return True
        try:
            job = json.loads(job_file.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return False
        if not isinstance(job, dict):
            return False
        if job.get("job_id") != expected_job_id:
            return True
        if job.get("paid") or job.get("printed"):
            return True
        if (
            job.get("payment_status") == "cancelled"
            or job.get("solo_status") == "cancelled"
        ):
            return True
    return False


def start_checkout(cfg: dict, access_token: str) -> tuple[str | None, str]:
    checkout_reference = (
        f"PHOTO-{datetime.now().strftime('%Y%m%d-%H%M%S')}-{uuid.uuid4().hex[:6]}"
    )
    merchant_seg = quote(cfg["merchant_code"], safe="")
    reader_seg = quote(cfg["reader_id"], safe="")
    url = f"{API_BASE_V01}/merchants/{merchant_seg}/readers/{reader_seg}/checkout"
    payload = {
        "affiliate": {
            "app_id": "photobooth.local",
            "key": cfg["affiliate_key"],
            "foreign_transaction_id": checkout_reference,
        },
        "total_amount": {
            "value": cfg["amount_cents"],
            "currency": cfg["currency"],
            "minor_unit": 2,
        },
        "description": cfg["description"],
    }
    headers = {
        "Authorization": f"Bearer {access_token}",
        "Content-Type": "application/json",
    }

    try:
        response = requests.post(url, json=payload, headers=headers, timeout=30)
    except requests.RequestException as exc:
        print(f"ERROR: checkout request failed: {exc}", file=sys.stderr)
        return None, checkout_reference

    if response.status_code not in (200, 201):
        print(
            f"ERROR: checkout failed with HTTP {response.status_code}", file=sys.stderr
        )
        return None, checkout_reference

    try:
        parsed = response.json()
    except ValueError:
        print("ERROR: checkout response was not valid JSON", file=sys.stderr)
        return None, checkout_reference

    if not isinstance(parsed, dict):
        print("ERROR: checkout response was not a JSON object", file=sys.stderr)
        return None, checkout_reference

    data = parsed.get("data", {})
    if not isinstance(data, dict):
        print("ERROR: checkout response data was not a JSON object", file=sys.stderr)
        return None, checkout_reference

    client_transaction_id = str(data.get("client_transaction_id", "")).strip()
    if not client_transaction_id:
        print(
            "ERROR: checkout succeeded without client_transaction_id", file=sys.stderr
        )
        return None, checkout_reference

    return client_transaction_id, checkout_reference


def get_transaction_status(
    cfg: dict, access_token: str, client_transaction_id: str
) -> tuple[str | None, str | None]:
    merchant_seg = quote(cfg["merchant_code"], safe="")
    url = f"{API_BASE_V21}/merchants/{merchant_seg}/transactions"
    try:
        response = requests.get(
            url,
            params={"client_transaction_id": client_transaction_id},
            headers={"Authorization": f"Bearer {access_token}"},
            timeout=20,
        )
    except requests.RequestException as exc:
        return None, f"request_error:{exc}"

    if response.status_code == 404:
        return None, "not_found_yet"

    if response.status_code != 200:
        return None, f"http_{response.status_code}"

    try:
        data = response.json()
    except ValueError:
        return None, "invalid_json"

    if not isinstance(data, dict):
        return None, "invalid_json"

    if "status" in data:
        return str(data["status"]), None

    items = data.get("items") or []
    if isinstance(items, list) and items and isinstance(items[0], dict):
        status = items[0].get("status")
        return (str(status) if status is not None else None), None

    return None, "empty_response"


def update_job_terminal_status(cfg: dict, status: str) -> None:
    job_file: Path | None = cfg["job_file"]
    lock_file: Path | None = cfg["lock_file"]
    expected_job_id = cfg["job_id"]
    if not job_file or not lock_file or not expected_job_id:
        return

    with file_lock(lock_file):
        if not job_file.exists():
            return
        try:
            job = json.loads(job_file.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return
        if not isinstance(job, dict) or job.get("job_id") != expected_job_id:
            return
        if (
            job.get("paid")
            or job.get("printed")
            or job.get("payment_status") == "cancelled"
        ):
            return

        job["solo_status"] = status
        mode = str(job.get("mode", "solo"))
        if mode == "both":
            qr_status = str(job.get("qr_status", "pending"))
            if qr_status in TERMINAL_NON_PAID_STATUSES:
                job["payment_status"] = status
        else:
            job["payment_status"] = status
        atomic_write_json(job_file, job)


def finish_print_job(cfg: dict) -> bool:
    job_file: Path | None = cfg["job_file"]
    lock_file: Path | None = cfg["lock_file"]
    expected_job_id = cfg["job_id"]
    print_script: Path = cfg["print_script"]

    if not job_file or not lock_file:
        return True

    with file_lock(lock_file):
        if not job_file.exists():
            print("INFO: job file not found, nothing to print", file=sys.stderr)
            return True

        try:
            job = json.loads(job_file.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError) as exc:
            print(f"ERROR: could not read job file: {exc}", file=sys.stderr)
            return False

        if not isinstance(job, dict):
            print("ERROR: job file is not a JSON object", file=sys.stderr)
            return False

        if expected_job_id and job.get("job_id") != expected_job_id:
            print(
                "INFO: job_id mismatch, skipping print for stale payment",
                file=sys.stderr,
            )
            return True

        if (
            job.get("payment_status") == "cancelled"
            or job.get("solo_status") == "cancelled"
        ):
            job["late_paid_after_cancel"] = True
            atomic_write_json(job_file, job)
            print(
                "WARNING: solo payment succeeded after job cancellation; print skipped",
                file=sys.stderr,
            )
            return True

        if job.get("printed"):
            print("INFO: job already printed", file=sys.stderr)
            return True

        filename = str(job.get("filename", ""))
        if not is_valid_filename(filename):
            print("ERROR: invalid filename in job file", file=sys.stderr)
            return False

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
            job["solo_status"] = "paid"
            job["payment_status"] = "print_failed"
            atomic_write_json(job_file, job)
            return False

        ok, detail = parse_print_result(result.returncode, result.stdout)
        print(f"INFO: print result ok={ok} detail={detail}", file=sys.stderr)

        job["paid"] = True
        job["printed"] = ok
        job["solo_status"] = "paid"
        job["payment_status"] = "printed" if ok else "print_failed"
        try:
            atomic_write_json(job_file, job)
        except OSError as exc:
            print(f"ERROR: could not update job file: {exc}", file=sys.stderr)
            return False

        return ok


def read_raw_config(job_config_path: str | None) -> dict:
    if job_config_path:
        path = Path(job_config_path)
        try:
            return json.loads(path.read_text(encoding="utf-8"))
        finally:
            try:
                path.unlink()
            except OSError:
                pass
    return json.loads(sys.stdin.read() or "{}")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Run SumUp Solo terminal payment.")
    parser.add_argument(
        "--job-config",
        dest="job_config",
        help="Path to a temporary 0600 JSON config file (deleted immediately after read).",
    )
    args = parser.parse_args(argv)

    try:
        raw = read_raw_config(args.job_config)
        cfg = validate_config(raw)
        token_override = os.environ.get("SUMUP_ACCESS_TOKEN", "").strip()
        access_token = token_override or load_access_token(cfg["token_file"])
    except (OSError, ValueError, RuntimeError, json.JSONDecodeError) as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1

    if should_abort_job(cfg):
        print(
            "INFO: job already resolved or cancelled before starting terminal checkout",
            file=sys.stderr,
        )
        return 0

    tx_id, checkout_reference = start_checkout(cfg, access_token)
    if not tx_id:
        update_job_terminal_status(cfg, "failed")
        return 1

    print(
        f"INFO: checkout started client_transaction_id={tx_id} foreign_transaction_id={checkout_reference}",
        file=sys.stderr,
    )

    deadline = time.monotonic() + cfg["timeout_seconds"]
    saw_404 = False

    while time.monotonic() < deadline:
        if should_abort_job(cfg):
            print(
                "INFO: job resolved, superseded, or cancelled during terminal poll",
                file=sys.stderr,
            )
            return 0

        status, error = get_transaction_status(cfg, access_token, tx_id)

        if status == "SUCCESSFUL":
            return 0 if finish_print_job(cfg) else 4

        if status in ("FAILED", "CANCELLED"):
            update_job_terminal_status(cfg, status.lower())
            return 3

        if error == "not_found_yet":
            saw_404 = True
        elif error:
            print(f"ERROR: status poll failed {error}", file=sys.stderr)

        time.sleep(POLL_INTERVAL)

    update_job_terminal_status(cfg, "expired")
    if saw_404:
        print("ERROR: payment timeout after temporary 404 responses", file=sys.stderr)
    else:
        print("ERROR: payment timeout", file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main())
