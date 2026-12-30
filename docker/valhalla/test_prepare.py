"""Проверки безопасной подготовки без Docker, сети и настоящей карты."""
import os
import pathlib
import shutil
import subprocess
import tempfile
import unittest


PREPARE = pathlib.Path(__file__).with_name("prepare.sh")
RUN = PREPARE.parents[2] / "run"

FAKE_DOCKER = r'''#!/usr/bin/env python3
import os
import pathlib
import sys

args = sys.argv[1:]
if args[:2] == ["context", "inspect"]:
    print("unix:///local-test.sock")
elif args[:1] == ["info"]:
    if "--format" in args:
        print('["name=rootless"]' if os.getenv("FAKE_ROOTLESS") else '["name=seccomp"]')
elif args[:2] == ["image", "inspect"]:
    pass
elif args[:1] == ["run"] and "--memory" not in args:
    print("6000 2147483648 104857600" if os.getenv("FAKE_LIMITED_CGROUP") else "6000 max 0")
elif args[:1] == ["run"]:
    if os.getenv("FAKE_BUILD_FAIL"):
        sys.exit(1)
    mount = next(value for value in args if value.startswith("type=bind,src=") and value.endswith(",dst=/work"))
    work = pathlib.Path(mount[len("type=bind,src="):-len(",dst=/work")])
    ready = work / "ready"
    ready.mkdir()
    for name in ("valhalla.json", "valhalla_tiles.tar", "admins.sqlite"):
        (ready / name).write_text("test")
    if os.getenv("FAKE_GRAPH_RACE"):
        graph = work.parent / "graph"
        graph.mkdir()
        (graph / "sentinel").write_text("keep")
else:
    raise RuntimeError(f"Unexpected docker call: {args}")
'''

FAKE_CURL = r'''#!/usr/bin/env python3
import hashlib
import os
import pathlib
import sys

args = sys.argv[1:]
data = b"synthetic-map"
if any(value.endswith(".md5") for value in args):
    print(("0" * 32 if os.getenv("FAKE_BAD_MD5") else hashlib.md5(data).hexdigest()) + "  map.osm.pbf")
else:
    pathlib.Path(args[args.index("-o") + 1]).write_bytes(data)
    pathlib.Path(args[args.index("--dump-header") + 1]).write_text("HTTP/1.1 200 OK\r\nLast-Modified: Mon, 28 Dec 2026 23:23:42 GMT\r\n\r\n")
    print("https://example.invalid/ural-261228.osm.pbf", end="")
'''


class PrepareTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix="route-prepare-")
        self.root = pathlib.Path(self.temp.name)
        directory = self.root / "docker" / "valhalla"
        directory.mkdir(parents=True)
        shutil.copy(PREPARE, directory / "prepare.sh")
        shutil.copy(RUN, self.root / "run")
        self.bin = self.root / "bin"
        self.bin.mkdir()
        for name, content in (("docker", FAKE_DOCKER), ("curl", FAKE_CURL)):
            path = self.bin / name
            path.write_text(content)
            path.chmod(0o755)

    def tearDown(self):
        self.temp.cleanup()

    def run_prepare(self, **extra):
        return self.run_command(["bash", str(self.root / "docker/valhalla/prepare.sh")], **extra)

    def run_command(self, command, **extra):
        env = os.environ.copy()
        env.pop("DOCKER_HOST", None)
        env.pop("DOCKER_CONTEXT", None)
        env["PATH"] = f"{self.bin}:{env['PATH']}"
        env.update(extra)
        return subprocess.run(command, env=env, capture_output=True, text=True)

    def test_success_publishes_a_complete_graph_as_symlink(self):
        result = self.run_prepare()
        self.assertEqual(0, result.returncode, result.stderr)
        data = self.root / ".routing-data"
        graph = data / "graph"
        self.assertTrue(graph.is_symlink())
        self.assertEqual("test", (graph / "valhalla_tiles.tar").read_text())
        source = (graph / "source.txt").read_text()
        self.assertIn("ural-261228.osm.pbf", source)
        self.assertIn("Mon, 28 Dec 2026 23:23:42 GMT", source)
        self.assertFalse((data / ".prepare.lock").exists())

    def test_existing_graph_is_not_modified(self):
        graph = self.root / ".routing-data" / "graph"
        graph.mkdir(parents=True)
        (graph / "sentinel").write_text("keep")
        result = self.run_prepare()
        self.assertNotEqual(0, result.returncode)
        self.assertEqual("keep", (graph / "sentinel").read_text())
        self.assertFalse((graph / "ready").exists())

    def test_bad_checksum_keeps_download_without_publishing(self):
        result = self.run_prepare(FAKE_BAD_MD5="1")
        data = self.root / ".routing-data"
        self.assertNotEqual(0, result.returncode)
        self.assertTrue((data / "work/map.osm.pbf.part").exists())
        self.assertFalse((data / "graph").exists())
        self.assertFalse((data / ".prepare.lock").exists())

    def test_build_failure_keeps_work_without_publishing(self):
        result = self.run_prepare(FAKE_BUILD_FAIL="1")
        data = self.root / ".routing-data"
        self.assertNotEqual(0, result.returncode)
        self.assertTrue((data / "work/map.osm.pbf").exists())
        self.assertFalse((data / "graph").exists())
        self.assertFalse((data / ".prepare.lock").exists())

    def test_remote_docker_is_rejected(self):
        result = self.run_prepare(DOCKER_HOST="tcp://remote.invalid:2375")
        self.assertNotEqual(0, result.returncode)
        self.assertFalse((self.root / ".routing-data").exists())

    def test_graph_created_during_build_is_not_overwritten(self):
        result = self.run_prepare(FAKE_GRAPH_RACE="1")
        graph = self.root / ".routing-data/graph"
        self.assertNotEqual(0, result.returncode)
        self.assertEqual("keep", (graph / "sentinel").read_text())
        self.assertFalse((graph / "ready").exists())

    def test_limited_cgroup_is_rejected_before_download(self):
        result = self.run_prepare(FAKE_LIMITED_CGROUP="1")
        self.assertNotEqual(0, result.returncode)
        self.assertFalse((self.root / ".routing-data/work").exists())

    def test_rootless_docker_is_rejected(self):
        result = self.run_prepare(FAKE_ROOTLESS="1")
        self.assertNotEqual(0, result.returncode)
        self.assertFalse((self.root / ".routing-data/work").exists())

    def test_start_without_graph_fails_before_compose(self):
        result = self.run_command(["bash", str(self.root / "run"), "routing-start"])
        self.assertNotEqual(0, result.returncode)
        self.assertIn("Нет файла графа", result.stderr)


if __name__ == "__main__":
    unittest.main()
