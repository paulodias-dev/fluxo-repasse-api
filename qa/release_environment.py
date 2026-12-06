"""QA-only environment and dependency preparation policy."""
import base64
import secrets
from pathlib import Path

# Whitelist toolchain variables only; never forward application credentials.
TOOL_ENV = {
    "PATH", "HOME", "USER", "LOGNAME", "SHELL", "LANG", "LC_ALL", "LC_CTYPE",
    "TMPDIR", "TMP", "TEMP", "SYSTEMROOT", "COMSPEC", "PATHEXT",
    "JAVA_HOME", "ANDROID_HOME", "ANDROID_SDK_ROOT", "FLUTTER_ROOT",
    "PUB_CACHE", "GRADLE_USER_HOME", "DEVELOPER_DIR", "SSL_CERT_FILE", "SSL_CERT_DIR",
}


def tool_env(env):
    return {key: value for key, value in env.items() if key in TOOL_ENV}


def api_env(env):
    return dict(tool_env(env), APP_ENV="testing", APP_DEBUG="false", QA_MODE="sqlite",
                APP_KEY="base64:" + base64.b64encode(secrets.token_bytes(32)).decode("ascii"),
                JWT_SECRET=secrets.token_hex(48), DB_CONNECTION="sqlite", DB_DATABASE=":memory:",
                DB_URL="", CACHE_STORE="array", MAIL_MAILER="array", QUEUE_CONNECTION="sync",
                SESSION_DRIVER="array", MEDIA_DISK="local", MEDIA_FALLBACK_DISK="local",
                MEDIA_MIRROR_DISK="", MERCADO_PAGO_RECONCILE_ENABLED="false",
                NATIVE_STORE_SANDBOX_ENABLED="false", NATIVE_STORE_NOTIFICATIONS_ENABLED="false",
                FCM_ENABLED="false", EXPO_PUSH_ENABLED="false", APP_URL="http://127.0.0.1")


def web_env(env):
    return dict(tool_env(env), VITE_API_BASE_URL="https://example.invalid/api/v1",
                VITE_GOOGLE_CLIENT_ID="", VITE_APP_THEME_API_URL="https://example.invalid")


def preparation_issues(path: Path, suffix: str):
    issues = []
    if suffix == "api":
        # Laravel may load .env when .env.testing is missing, including provider credentials.
        for name in (".env", ".env.testing", "bootstrap/cache/config.php"):
            entry = path / name
            if entry.exists() or entry.is_symlink():
                issues.append("checkout QA não pode conter " + name)
    else:
        for name in (".env.local", ".env.production.local", ".env.development.local", ".env.test.local"):
            entry = path / name
            if entry.exists() or entry.is_symlink():
                issues.append("configuração local não permitida: " + name)
    for name in ("vendor", "node_modules", ".dart_tool"):
        if (path / name).is_symlink():
            issues.append("diretório de dependências é link: " + name)
    return issues


def dependency_command(suffix):
    if suffix == "api":
        return ["composer", "install", "--no-interaction", "--prefer-dist", "--no-progress", "--no-plugins"]
    if suffix == "flutter":
        return ["flutter", "pub", "get", "--enforce-lockfile"]
    if suffix in ("app", "admin"):
        return ["npm", "ci"]
    raise ValueError("Canal não reconhecido.")
