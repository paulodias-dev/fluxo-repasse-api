import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec=importlib.util.spec_from_file_location("release_code_check",Path(__file__).with_name("release_code_check.py"))
module=importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)

class ReleaseContractTest(unittest.TestCase):
    def test_exact_origin(self):
        self.assertTrue(module.origin_matches("git@github.com:paulodias-dev/fluxo-repasse-api.git","fluxo-repasse-api"))
        self.assertFalse(module.origin_matches("https://github.com/other/fluxo-repasse-api","fluxo-repasse-api"))
        self.assertFalse(module.origin_matches("https://github.com/paulodias-dev/fluxo-repasse-api-old","fluxo-repasse-api"))

    def test_lock_requires_both_store_packages(self):
        self.assertFalse(module.native_lock_ok("  in_app_purchase:\n    version: 3.0"))
        self.assertTrue(module.native_lock_ok("  in_app_purchase:\n    version: 3.0\n  in_app_purchase_android:\n    version: 0.5"))

    def test_missing_repository_never_ready(self):
        with tempfile.TemporaryDirectory() as root:
            _, result=module.preflight(Path(root),"flutter")
            self.assertEqual(result["preflight"],"blocked")
            self.assertIsNone(result["sha"])

    def test_failed_gate_not_reported_passed(self):
        with patch.object(module.subprocess,"run",return_value=module.subprocess.CompletedProcess(["test"],3)):
            self.assertEqual(module.run_gate(Path("."),"test",["test"],{})["status"],"failed")

if __name__=="__main__":
    unittest.main()
