import tempfile
import unittest
from pathlib import Path
from release_environment import api_env, web_env, preparation_issues, dependency_command


class ReleaseEnvironmentTest(unittest.TestCase):
    def test_unknown_credentials_never_inherited(self):
        env = api_env({"PATH": "/bin", "APP_KEY": "production", "JWT_SECRET": "production", "PLACAEFIPE_API_KEY": "secret", "POSTMARK_API_KEY": "secret", "VITE_API_BASE_URL": "https://prod.invalid"})
        self.assertEqual(env["PATH"], "/bin")
        self.assertNotEqual(env["APP_KEY"], "production")
        self.assertNotIn("PLACAEFIPE_API_KEY", env)
        self.assertNotIn("POSTMARK_API_KEY", env)
        self.assertNotIn("VITE_API_BASE_URL", env)
        self.assertEqual(env["DB_DATABASE"], ":memory:")

    def test_browser_build_uses_reserved_origin(self):
        env = web_env({"VITE_API_BASE_URL": "https://prod.invalid", "VITE_GOOGLE_CLIENT_ID": "secret", "AWS_SECRET_ACCESS_KEY": "secret"})
        self.assertEqual(env["VITE_API_BASE_URL"], "https://example.invalid/api/v1")
        self.assertEqual(env["VITE_GOOGLE_CLIENT_ID"], "")
        self.assertNotIn("AWS_SECRET_ACCESS_KEY", env)

    def test_api_dotenv_is_rejected_even_if_empty(self):
        with tempfile.TemporaryDirectory() as root:
            path = Path(root)
            self.assertEqual(preparation_issues(path, "api"), [])
            (path / ".env.testing").touch()
            self.assertTrue(preparation_issues(path, "api"))
            (path / ".env").touch()
            self.assertEqual(len(preparation_issues(path, "api")), 2)

    def test_browser_local_overrides_and_dependency_symlink_rejected(self):
        with tempfile.TemporaryDirectory() as root:
            path = Path(root)
            (path / ".env.production.local").touch()
            (path / "node_modules").symlink_to(path / "missing")
            self.assertEqual(len(preparation_issues(path, "app")), 2)

    def test_install_commands_use_existing_locks(self):
        self.assertEqual(dependency_command("app"), ["npm", "ci"])
        self.assertEqual(dependency_command("admin"), ["npm", "ci"])
        self.assertIn("--enforce-lockfile", dependency_command("flutter"))
        self.assertIn("install", dependency_command("api"))
        self.assertNotIn("update", dependency_command("api"))
        with self.assertRaises(ValueError):
            dependency_command("other")


if __name__ == "__main__":
    unittest.main()
