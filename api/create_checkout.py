#!/usr/bin/env python3
"""Create a SumUp hosted checkout session for QR pay-per-print.

Reads JSON configuration from stdin so secrets and tokens are never exposed in
process arguments. Prints a single JSON object containing ``id`` and
``hosted_checkout_url`` to stdout on success.
"""

from __future__ import annotations

import json
import os
import sys
from pathlib import Path
from urllib.parse import urlparse

import requests

REPO_ROOT = Path(__file__).resolve().parent.parent
DEFAULT_TOKEN_FILE = REPO_ROOT / "config" / "sumup_token.txt"
API_BASE_V01 = "https://api.sumup.com/v0.1"


def resolve_repo_path(path_value: str | None, default_path: Path) -> Path:
    if not path_value:
        return default_path
    candidate = Path(path_value)
    if candidate.is_absolute():
        return candidate
    return REPO_ROOT / candidate


def load_access_token(token_file: Path) -> str:
    try:
        token = token_file.read_text(encoding="utf-8").strip()
    except OSError as exc:
        raise RuntimeError(f"Token file unreadable: {exc}") from exc

    if not token:
        raise RuntimeError("Token file is empty")
    return token


def validate_config(raw: dict) -> dict:
    if not isinstance(raw, dict):
        raise ValueError("Configuration payload must be a JSON object")

    merchant_code = str(raw.get("merchant_code", "")).strip()
    return_url = str(raw.get("return_url", "")).strip()
    currency = str(raw.get("currency", "EUR")).strip().upper() or "EUR"
    description = (
        str(raw.get("description", "Photobooth print")).strip() or "Photobooth print"
    )
    checkout_reference = str(raw.get("checkout_reference", "")).strip()
    token_file_raw = str(raw.get("token_file", "")).strip() or None

    try:
        amount_cents = int(raw.get("amount_cents", 0))
    except (TypeError, ValueError) as exc:
        raise ValueError("amount_cents must be an integer") from exc

    if not merchant_code:
        raise ValueError("merchant_code is missing")
    if amount_cents <= 0 or amount_cents > 100000:
        raise ValueError("amount_cents is out of range")
    if any(ch in return_url for ch in ("\r", "\n", "\x00")):
        raise ValueError("return_url contains invalid control characters")
    parsed_return = urlparse(return_url)
    if parsed_return.scheme != "https" or not parsed_return.netloc:
        raise ValueError("return_url must be a valid https URL")

    if not checkout_reference:
        import uuid

        checkout_reference = "PHOTO-" + uuid.uuid4().hex[:12]

    return {
        "merchant_code": merchant_code,
        "amount_cents": amount_cents,
        "return_url": return_url,
        "currency": currency,
        "description": description,
        "checkout_reference": checkout_reference,
        "token_file": resolve_repo_path(token_file_raw, DEFAULT_TOKEN_FILE),
    }


def create_checkout(cfg: dict, access_token: str) -> dict:
    payload = {
        "checkout_reference": cfg["checkout_reference"],
        "amount": round(cfg["amount_cents"] / 100.0, 2),
        "currency": cfg["currency"],
        "merchant_code": cfg["merchant_code"],
        "description": cfg["description"],
        "hosted_checkout": {"enabled": True},
        "return_url": cfg["return_url"],
    }
    headers = {
        "Authorization": f"Bearer {access_token}",
        "Content-Type": "application/json",
    }

    response = requests.post(
        f"{API_BASE_V01}/checkouts",
        json=payload,
        headers=headers,
        timeout=30,
    )
    if response.status_code not in (200, 201):
        raise RuntimeError(
            f"SumUp checkout request failed with HTTP {response.status_code}"
        )

    data = response.json()
    checkout_id = str(data.get("id", "")).strip()
    payment_link = str(data.get("hosted_checkout_url", "")).strip()

    if not checkout_id:
        raise RuntimeError("SumUp checkout response missing id")
    parsed_link = urlparse(payment_link)
    if parsed_link.scheme != "https" or not parsed_link.netloc:
        raise RuntimeError(
            "SumUp checkout response missing valid https hosted_checkout_url"
        )

    return {"id": checkout_id, "hosted_checkout_url": payment_link}


def main() -> int:
    try:
        raw = json.loads(sys.stdin.read() or "{}")
        cfg = validate_config(raw)
        token_override = os.environ.get("SUMUP_ACCESS_TOKEN", "").strip()
        access_token = token_override or load_access_token(cfg["token_file"])
        result = create_checkout(cfg, access_token)
    except (
        ValueError,
        RuntimeError,
        requests.RequestException,
        json.JSONDecodeError,
    ) as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1

    print(json.dumps(result))
    return 0


if __name__ == "__main__":
    sys.exit(main())
