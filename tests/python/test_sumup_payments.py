import importlib.util
import json
import sys
import tempfile
import types
import unittest
from pathlib import Path
from unittest import mock

REPO_ROOT = Path(__file__).resolve().parents[2]
API_DIR = REPO_ROOT / "api"


def _ensure_optional_stubs() -> None:
    if "requests" not in sys.modules:
        try:
            import requests  # noqa: F401
        except ImportError:
            requests_stub = types.ModuleType("requests")
            requests_stub.RequestException = Exception
            requests_stub.post = lambda *a, **kw: None
            requests_stub.get = lambda *a, **kw: None
            sys.modules["requests"] = requests_stub

    if "flask" not in sys.modules:
        try:
            import flask  # noqa: F401
        except ImportError:
            flask_stub = types.ModuleType("flask")

            class _FakeFlask:
                def __init__(self, _name):
                    pass

                def route(self, *_args, **_kwargs):
                    return lambda fn: fn

            flask_stub.Flask = _FakeFlask
            flask_stub.jsonify = lambda payload: payload
            flask_stub.request = types.SimpleNamespace(get_json=lambda **_kw: {})
            sys.modules["flask"] = flask_stub


def _load_module(name: str, filename: str):
    _ensure_optional_stubs()
    spec = importlib.util.spec_from_file_location(name, API_DIR / filename)
    module = importlib.util.module_from_spec(spec)
    assert spec and spec.loader
    spec.loader.exec_module(module)
    return module


create_checkout = _load_module("create_checkout_mod", "create_checkout.py")
sumup_solo = _load_module("sumup_solo_mod", "sumup_solo.py")
webhook_sumup = _load_module("webhook_sumup_mod", "webhook_sumup.py")


class CreateCheckoutTests(unittest.TestCase):
    def test_validate_config_accepts_valid_payload(self):
        cfg = create_checkout.validate_config(
            {
                "merchant_code": "MC12345",
                "amount_cents": 250,
                "return_url": "https://example.ngrok-free.app/sumup/webhook",
            }
        )
        self.assertEqual(cfg["merchant_code"], "MC12345")
        self.assertEqual(cfg["amount_cents"], 250)
        self.assertEqual(cfg["currency"], "EUR")

    def test_validate_config_rejects_http_return_url(self):
        with self.assertRaises(ValueError):
            create_checkout.validate_config(
                {
                    "merchant_code": "MC12345",
                    "amount_cents": 200,
                    "return_url": "http://example.com/sumup/webhook",
                }
            )

    def test_validate_config_rejects_crlf_and_invalid_amount(self):
        with self.assertRaises(ValueError):
            create_checkout.validate_config(
                {
                    "merchant_code": "MC12345",
                    "amount_cents": 200,
                    "return_url": "https://example.com/hook\r\nX-Test: 1",
                }
            )
        with self.assertRaises(ValueError):
            create_checkout.validate_config(
                {
                    "merchant_code": "MC12345",
                    "amount_cents": 0,
                    "return_url": "https://example.com/hook",
                }
            )


class SumUpSoloTests(unittest.TestCase):
    def test_is_valid_filename_blocks_traversal(self):
        self.assertTrue(sumup_solo.is_valid_filename("photo_001.jpg"))
        self.assertFalse(sumup_solo.is_valid_filename("../secret.jpg"))
        self.assertFalse(sumup_solo.is_valid_filename("dir/photo.jpg"))
        self.assertFalse(sumup_solo.is_valid_filename("photo;id.jpg"))

    def test_parse_print_result_checks_json_status_even_on_exit_zero(self):
        ok, detail = sumup_solo.parse_print_result(0, json.dumps({"status": "ok"}))
        self.assertTrue(ok)
        self.assertEqual(detail, "ok")

        ok, detail = sumup_solo.parse_print_result(0, json.dumps({"status": "error", "error": "printer offline"}))
        self.assertFalse(ok)
        self.assertEqual(detail, "printer offline")

        ok, detail = sumup_solo.parse_print_result(1, json.dumps({"status": "ok"}))
        self.assertFalse(ok)
        self.assertEqual(detail, "exit_code_1")

    def test_read_raw_config_unlinks_temp_file(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            cfg_path = Path(tmpdir) / "solo.json"
            cfg_path.write_text(json.dumps({"merchant_code": "MC1"}), encoding="utf-8")
            data = sumup_solo.read_raw_config(str(cfg_path))
            self.assertEqual(data["merchant_code"], "MC1")
            self.assertFalse(cfg_path.exists())

    def test_finish_print_job_skips_stale_job_id(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            job_file.write_text(
                json.dumps({"job_id": "newjob", "filename": "a.jpg", "copies": 1, "printed": False}),
                encoding="utf-8",
            )
            cfg = {
                "job_id": "oldjob",
                "job_file": job_file,
                "lock_file": lock_file,
                "print_script": Path(tmpdir) / "wrapper.php",
            }
            with mock.patch.object(sumup_solo.subprocess, "run") as run_mock:
                self.assertTrue(sumup_solo.finish_print_job(cfg))
                run_mock.assert_not_called()

    def test_finish_print_job_prints_once_and_updates_state(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            job_file.write_text(
                json.dumps({"job_id": "abc123", "filename": "a.jpg", "copies": 2, "printed": False, "paid": False}),
                encoding="utf-8",
            )
            cfg = {
                "job_id": "abc123",
                "job_file": job_file,
                "lock_file": lock_file,
                "print_script": Path(tmpdir) / "wrapper.php",
            }
            fake_proc = types.SimpleNamespace(returncode=0, stdout=json.dumps({"status": "ok"}), stderr="")
            with mock.patch.object(sumup_solo.subprocess, "run", return_value=fake_proc) as run_mock:
                self.assertTrue(sumup_solo.finish_print_job(cfg))
                run_mock.assert_called_once()
                saved = json.loads(job_file.read_text(encoding="utf-8"))
                self.assertTrue(saved["paid"])
                self.assertTrue(saved["printed"])
                self.assertEqual(saved["payment_status"], "printed")
                # Second call must not re-print.
                self.assertTrue(sumup_solo.finish_print_job(cfg))
                self.assertEqual(run_mock.call_count, 1)


class WebhookSumUpTests(unittest.TestCase):
    def _write_job(self, path: Path, **overrides):
        job = {
            "job_id": "job123",
            "checkout_id": "chk_12345678",
            "filename": "photo.jpg",
            "copies": 1,
            "amount_cents": 200,
            "currency": "EUR",
            "paid": False,
            "printed": False,
            "payment_status": "pending",
        }
        job.update(overrides)
        path.write_text(json.dumps(job), encoding="utf-8")

    def test_rejects_unpaid_and_mismatched_checkouts(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            script = Path(tmpdir) / "wrapper.php"
            self._write_job(job_file)

            with mock.patch.object(webhook_sumup.subprocess, "run") as run_mock:
                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678", {"id": "other_id", "status": "PAID"}, job_file, lock_file, script
                )
                self.assertEqual((status, code), ("id_mismatch", 400))

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678", {"id": "chk_12345678", "status": "PENDING"}, job_file, lock_file, script
                )
                self.assertEqual((status, code), ("ignored", 200))

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_other123", {"id": "chk_other123", "status": "PAID", "amount": 2.0, "currency": "EUR"}, job_file, lock_file, script
                )
                self.assertEqual((status, code), ("mismatch", 200))

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678", {"id": "chk_12345678", "status": "PAID", "amount": 1.0, "currency": "EUR"}, job_file, lock_file, script
                )
                self.assertEqual((status, code), ("amount_mismatch", 400))

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678", {"id": "chk_12345678", "status": "PAID", "amount": 2.0, "currency": "USD"}, job_file, lock_file, script
                )
                self.assertEqual((status, code), ("currency_mismatch", 400))

                run_mock.assert_not_called()

    def test_marks_print_failed_on_soft_json_error(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            script = Path(tmpdir) / "wrapper.php"
            self._write_job(job_file)

            fake_proc = types.SimpleNamespace(returncode=0, stdout=json.dumps({"status": "error"}), stderr="")
            with mock.patch.object(webhook_sumup.subprocess, "run", return_value=fake_proc):
                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {"id": "chk_12345678", "status": "PAID", "amount": 2.0, "currency": "EUR"},
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("print_failed", 500))
                saved = json.loads(job_file.read_text(encoding="utf-8"))
                self.assertTrue(saved["paid"])
                self.assertFalse(saved["printed"])
                self.assertEqual(saved["payment_status"], "print_failed")

    def test_prints_verified_paid_checkout_once(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            script = Path(tmpdir) / "wrapper.php"
            self._write_job(job_file)

            fake_proc = types.SimpleNamespace(returncode=0, stdout=json.dumps({"status": "ok"}), stderr="")
            with mock.patch.object(webhook_sumup.subprocess, "run", return_value=fake_proc) as run_mock:
                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {"id": "chk_12345678", "status": "PAID", "amount": 2.0, "currency": "EUR"},
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("printed", 200))
                self.assertEqual(run_mock.call_count, 1)

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {"id": "chk_12345678", "status": "PAID", "amount": 2.0, "currency": "EUR"},
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("already_printed", 200))
                self.assertEqual(run_mock.call_count, 1)


if __name__ == "__main__":
    unittest.main()
