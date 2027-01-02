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

        ok, detail = sumup_solo.parse_print_result(
            0, json.dumps({"status": "error", "error": "printer offline"})
        )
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

    def test_validate_config_rejects_path_chars_in_identifiers(self):
        for bad_merchant in ("MC/123", "MC..1", "MC?x=1", "MC#frag"):
            with self.assertRaises(ValueError):
                sumup_solo.validate_config(
                    {
                        "merchant_code": bad_merchant,
                        "reader_id": "rdr_123",
                        "affiliate_key": "afk_123",
                        "amount_cents": 200,
                    }
                )
        for bad_reader in ("rdr/1", "rdr..2", "rdr?a", "rdr#b"):
            with self.assertRaises(ValueError):
                sumup_solo.validate_config(
                    {
                        "merchant_code": "MC123",
                        "reader_id": bad_reader,
                        "affiliate_key": "afk_123",
                        "amount_cents": 200,
                    }
                )

    def test_get_transaction_status_rejects_non_dict_json_and_quotes_merchant(self):
        cfg = {"merchant_code": "MC 123"}
        list_resp = types.SimpleNamespace(status_code=200, json=lambda: ["unexpected"])
        with mock.patch.object(
            sumup_solo.requests, "get", return_value=list_resp
        ) as get_mock:
            status, error = sumup_solo.get_transaction_status(cfg, "tok", "tx1")
            self.assertIsNone(status)
            self.assertEqual(error, "invalid_json")
            called_url = get_mock.call_args.args[0]
            self.assertIn("/merchants/MC%20123/transactions", called_url)

    def test_should_abort_job_on_changed_paid_or_cancelled(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            cfg = {"job_id": "job1", "job_file": job_file, "lock_file": lock_file}

            job_file.write_text(
                json.dumps(
                    {
                        "job_id": "job1",
                        "paid": False,
                        "printed": False,
                        "payment_status": "pending",
                    }
                ),
                encoding="utf-8",
            )
            self.assertFalse(sumup_solo.should_abort_job(cfg))

            job_file.write_text(
                json.dumps(
                    {
                        "job_id": "job2",
                        "paid": False,
                        "printed": False,
                        "payment_status": "pending",
                    }
                ),
                encoding="utf-8",
            )
            self.assertTrue(sumup_solo.should_abort_job(cfg))

            job_file.write_text(
                json.dumps(
                    {
                        "job_id": "job1",
                        "paid": True,
                        "printed": False,
                        "payment_status": "printed",
                    }
                ),
                encoding="utf-8",
            )
            self.assertTrue(sumup_solo.should_abort_job(cfg))

            job_file.write_text(
                json.dumps(
                    {
                        "job_id": "job1",
                        "paid": False,
                        "printed": False,
                        "payment_status": "cancelled",
                    }
                ),
                encoding="utf-8",
            )
            self.assertTrue(sumup_solo.should_abort_job(cfg))

    def test_both_mode_terminal_status_waits_for_qr_channel(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            job_file.write_text(
                json.dumps(
                    {
                        "job_id": "job1",
                        "mode": "both",
                        "qr_status": "pending",
                        "solo_status": "pending",
                        "payment_status": "pending",
                        "paid": False,
                        "printed": False,
                    }
                ),
                encoding="utf-8",
            )
            cfg = {"job_id": "job1", "job_file": job_file, "lock_file": lock_file}
            sumup_solo.update_job_terminal_status(cfg, "failed")
            saved = json.loads(job_file.read_text(encoding="utf-8"))
            self.assertEqual(saved["solo_status"], "failed")
            self.assertEqual(saved["payment_status"], "pending")

            saved["qr_status"] = "expired"
            job_file.write_text(json.dumps(saved), encoding="utf-8")
            sumup_solo.update_job_terminal_status(cfg, "failed")
            saved = json.loads(job_file.read_text(encoding="utf-8"))
            self.assertEqual(saved["payment_status"], "failed")

    def test_finish_print_job_skips_stale_job_id(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            job_file.write_text(
                json.dumps(
                    {
                        "job_id": "newjob",
                        "filename": "a.jpg",
                        "copies": 1,
                        "printed": False,
                    }
                ),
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
                json.dumps(
                    {
                        "job_id": "abc123",
                        "filename": "a.jpg",
                        "copies": 2,
                        "printed": False,
                        "paid": False,
                    }
                ),
                encoding="utf-8",
            )
            cfg = {
                "job_id": "abc123",
                "job_file": job_file,
                "lock_file": lock_file,
                "print_script": Path(tmpdir) / "wrapper.php",
            }
            fake_proc = types.SimpleNamespace(
                returncode=0, stdout=json.dumps({"status": "ok"}), stderr=""
            )
            with mock.patch.object(
                sumup_solo.subprocess, "run", return_value=fake_proc
            ) as run_mock:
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
                    "chk_12345678",
                    {"id": "other_id", "status": "PAID"},
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("id_mismatch", 400))

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {"id": "chk_12345678", "status": "PENDING"},
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("ignored", 200))

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_other123",
                    {
                        "id": "chk_other123",
                        "status": "PAID",
                        "amount": 2.0,
                        "currency": "EUR",
                    },
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("mismatch", 200))

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {
                        "id": "chk_12345678",
                        "status": "PAID",
                        "amount": 1.0,
                        "currency": "EUR",
                    },
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("amount_mismatch", 400))

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {
                        "id": "chk_12345678",
                        "status": "PAID",
                        "amount": 2.0,
                        "currency": "USD",
                    },
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("currency_mismatch", 400))

                run_mock.assert_not_called()

    def test_marks_print_failed_on_soft_json_error(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            script = Path(tmpdir) / "wrapper.php"
            self._write_job(job_file)

            fake_proc = types.SimpleNamespace(
                returncode=0, stdout=json.dumps({"status": "error"}), stderr=""
            )
            with mock.patch.object(
                webhook_sumup.subprocess, "run", return_value=fake_proc
            ):
                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {
                        "id": "chk_12345678",
                        "status": "PAID",
                        "amount": 2.0,
                        "currency": "EUR",
                    },
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("print_failed", 500))
                saved = json.loads(job_file.read_text(encoding="utf-8"))
                self.assertTrue(saved["paid"])
                self.assertFalse(saved["printed"])
                self.assertEqual(saved["payment_status"], "print_failed")

    def test_rejects_nan_infinity_and_drift_amounts(self):
        for bad_amount in ("NaN", "Infinity", "2.001", "1.999", True, None, "abc"):
            self.assertFalse(webhook_sumup.amount_matches_cents(bad_amount, 200))
        self.assertTrue(webhook_sumup.amount_matches_cents("2.00", 200))
        self.assertTrue(webhook_sumup.amount_matches_cents(2.0, 200))

    def test_terminal_non_paid_events_respect_both_mode(self):
        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            script = Path(tmpdir) / "wrapper.php"

            self._write_job(
                job_file, mode="both", qr_status="pending", solo_status="pending"
            )
            for status_val in ("FAILED", "CANCELLED", "EXPIRED"):
                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {"id": "chk_12345678", "status": status_val},
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("not_paid", 200))
                saved = json.loads(job_file.read_text(encoding="utf-8"))
                self.assertEqual(saved["qr_status"], status_val.lower())
                self.assertEqual(saved["payment_status"], "pending")

            saved["solo_status"] = "failed"
            job_file.write_text(json.dumps(saved), encoding="utf-8")
            webhook_sumup.process_verified_checkout(
                "chk_12345678",
                {"id": "chk_12345678", "status": "EXPIRED"},
                job_file,
                lock_file,
                script,
            )
            saved = json.loads(job_file.read_text(encoding="utf-8"))
            self.assertEqual(saved["payment_status"], "expired")

    def test_subprocess_timeout_marks_print_failed(self):
        import subprocess

        with tempfile.TemporaryDirectory() as tmpdir:
            job_file = Path(tmpdir) / "current_print.json"
            lock_file = Path(tmpdir) / "current_print.lock"
            script = Path(tmpdir) / "wrapper.php"
            self._write_job(job_file)

            with mock.patch.object(
                webhook_sumup.subprocess,
                "run",
                side_effect=subprocess.TimeoutExpired(cmd=["php"], timeout=60),
            ):
                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {
                        "id": "chk_12345678",
                        "status": "PAID",
                        "amount": 2.0,
                        "currency": "EUR",
                    },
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

            fake_proc = types.SimpleNamespace(
                returncode=0, stdout=json.dumps({"status": "ok"}), stderr=""
            )
            with mock.patch.object(
                webhook_sumup.subprocess, "run", return_value=fake_proc
            ) as run_mock:
                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {
                        "id": "chk_12345678",
                        "status": "PAID",
                        "amount": 2.0,
                        "currency": "EUR",
                    },
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("printed", 200))
                self.assertEqual(run_mock.call_count, 1)

                status, code = webhook_sumup.process_verified_checkout(
                    "chk_12345678",
                    {
                        "id": "chk_12345678",
                        "status": "PAID",
                        "amount": 2.0,
                        "currency": "EUR",
                    },
                    job_file,
                    lock_file,
                    script,
                )
                self.assertEqual((status, code), ("already_printed", 200))
                self.assertEqual(run_mock.call_count, 1)


if __name__ == "__main__":
    unittest.main()
