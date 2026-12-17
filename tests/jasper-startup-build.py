import os
from pathlib import Path
import subprocess
import tempfile
import unittest
import xml.etree.ElementTree as ET


SCRIPT = Path(__file__).resolve().parents[1] / "src/modules/phpgwapi/inc/jasper/v7/build-if-missing.sh"


class StartupBuildTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.project = self.root / "v7"
        self.project.mkdir()
        (self.project / "pom.xml").touch()
        self.bin = self.root / "bin"
        self.bin.mkdir()
        maven = self.bin / "mvn"
        maven.write_text(
            "#!/bin/bash\n"
            "printf '%s\\n' \"$@\" > \"$TEST_ROOT/args\"\n"
            "while [ \"$#\" -gt 0 ]; do if [ \"$1\" = -s ]; then cp \"$2\" \"$TEST_ROOT/settings.xml\"; break; fi; shift; done\n"
            "if [ -e \"$TEST_ROOT/fail\" ]; then exit 1; fi\n"
            "mkdir -p \"$TEST_ROOT/v7/target/classes\" \"$TEST_ROOT/v7/target/dependency\"\n"
            "touch \"$TEST_ROOT/v7/target/classes/JasperEngine.class\" "
            "\"$TEST_ROOT/v7/target/classes/CustomJasperReport.class\" "
            "\"$TEST_ROOT/v7/target/dependency/jasperreports-7.1.1.jar\"\n"
        )
        maven.chmod(0o755)
        self.env = os.environ.copy()
        self.env.update(PATH=str(self.bin) + os.pathsep + self.env["PATH"], TEST_ROOT=str(self.root))
        self.env.pop("JASPER_MAVEN_SETTINGS", None)
        for key in ("http_proxy", "https_proxy", "HTTP_PROXY", "HTTPS_PROXY", "no_proxy", "NO_PROXY"):
            self.env.pop(key, None)

    def run_build(self):
        return subprocess.run(
            ["bash", str(SCRIPT), str(self.project)],
            env=self.env, text=True, capture_output=True,
        )

    def test_build_then_skip(self):
        self.assertEqual(self.run_build().returncode, 0)
        self.assertFalse((self.project / ".build-incomplete").exists())
        (self.root / "args").unlink()
        self.assertEqual(self.run_build().returncode, 0)
        self.assertFalse((self.root / "args").exists())

    def test_failed_build_is_retried(self):
        (self.root / "fail").touch()
        self.assertNotEqual(self.run_build().returncode, 0)
        self.assertTrue((self.project / ".build-incomplete").exists())
        (self.root / "fail").unlink()
        self.assertEqual(self.run_build().returncode, 0)
        self.assertFalse((self.project / ".build-incomplete").exists())

    def test_configured_settings_and_missing_dependency(self):
        settings = self.root / "settings.xml"
        settings.touch()
        self.env["JASPER_MAVEN_SETTINGS"] = str(settings)
        self.assertEqual(self.run_build().returncode, 0)
        self.assertIn(f"-s\n{settings}\n", (self.root / "args").read_text())
        (self.project / "target/dependency/jasperreports-7.1.1.jar").unlink()
        (self.root / "args").unlink()
        self.assertEqual(self.run_build().returncode, 0)
        self.assertTrue((self.root / "args").exists())

    def test_unreadable_settings_fails(self):
        self.env["JASPER_MAVEN_SETTINGS"] = str(self.root / "missing.xml")
        result = self.run_build()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("not readable", result.stderr)
        self.assertFalse((self.root / "args").exists())

    def test_proxy_environment_generates_temporary_settings(self):
        self.env["https_proxy"] = "http://test%26user:test%3Cpass@proxy.example:3128"
        self.env["no_proxy"] = "localhost,.internal.example"
        self.env["TMPDIR"] = str(self.root)
        result = self.run_build()
        self.assertEqual(result.returncode, 0, result.stderr)
        proxy = ET.parse(self.root / "settings.xml").find("./proxies/proxy")
        self.assertEqual(proxy.findtext("host"), "proxy.example")
        self.assertEqual(proxy.findtext("port"), "3128")
        self.assertEqual(proxy.findtext("username"), "test&user")
        self.assertEqual(proxy.findtext("password"), "test<pass")
        self.assertEqual(proxy.findtext("nonProxyHosts"), "localhost|internal.example|*.internal.example")
        self.assertEqual(list(self.root.glob("jasper-maven-settings.*")), [])

    def test_explicit_settings_override_proxy(self):
        settings = self.root / "explicit.xml"
        settings.write_text("<settings/>")
        self.env["JASPER_MAVEN_SETTINGS"] = str(settings)
        self.env["https_proxy"] = "invalid://proxy"
        self.assertEqual(self.run_build().returncode, 0)
        self.assertIn(f"-s\n{settings}\n", (self.root / "args").read_text())

    def test_invalid_proxy_fails_without_exposing_credentials(self):
        self.env["https_proxy"] = "socks5://secret:password@proxy.example"
        self.env["TMPDIR"] = str(self.root)
        result = self.run_build()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("unsupported proxy", result.stderr)
        self.assertNotIn("secret", result.stderr)
        self.assertEqual(list(self.root.glob("jasper-maven-settings.*")), [])


if __name__ == "__main__":
    unittest.main()
