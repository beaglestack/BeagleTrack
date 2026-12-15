#!/usr/bin/env python3
"""Exercise disposable Docker and native Apache installations with synthetic data."""
import argparse
from concurrent.futures import ThreadPoolExecutor
from http.cookiejar import CookieJar
import json
import os
from pathlib import Path
import secrets
import re
import subprocess
import tempfile
from threading import Barrier
import time
import urllib.error
import urllib.request
from urllib.parse import urlencode
import zipfile


ROOT = Path(__file__).resolve().parents[1]
DATA = "/var/lib/beagletrack"
APP = "/opt/beagletrack"


def docker(*args, env=None, data=None, check=True):
    return subprocess.run(
        ["docker", *args], input=data, capture_output=True, check=check, cwd=ROOT, env=env,
    )


def output(*args, **kwargs):
    return docker(*args, **kwargs).stdout.decode().strip()


def wait_http(port, mount="", expected=200):
    url = f"http://127.0.0.1:{port}{mount}/?api=health"
    for _ in range(90):
        try:
            with urllib.request.urlopen(url, timeout=1) as response:
                status = response.status
                assert json.load(response)["ok"] is True
        except urllib.error.HTTPError as error:
            status = error.code
        except (OSError, TimeoutError):
            time.sleep(0.5)
            continue
        if status == expected:
            return
        time.sleep(0.5)
    raise RuntimeError(f"Healthcheck did not return HTTP {expected}")


def run_http_suite(name, mount, password):
    docker("exec", "-i", name, "sh", "-c", "cat > /tmp/beagle-http.php", data=(ROOT / "tests/http.php").read_bytes())
    result = output(
        "exec", "-i", name, "php", "/tmp/beagle-http.php", "http://127.0.0.1:8080" + mount,
        "release-fixture", "--setup", data=(password + "\n").encode(),
    )
    print(result)


def runtime_state(name):
    return output("exec", name, "php", "-r", f"""
        require '{APP}/app/bootstrap.php';
        $db=database();
        $secret=$db->query('SELECT secret FROM seedbox WHERE id=1')->fetchColumn();
        echo $db->query('PRAGMA user_version')->fetchColumn(), ' ',
             $db->query('SELECT COUNT(*) FROM admins')->fetchColumn(), ' ',
             hash('sha256', encryptionKey()), ' ', decryptSecret($secret);
    """)


def docker_smoke(image, platform):
    project = "beagle-smoke-" + secrets.token_hex(5)
    name = project + "-beagletrack-1"
    restored_volume = project + "-restored"
    env = {**os.environ, "BEAGLETRACK_IMAGE": image, "DOCKER_DEFAULT_PLATFORM": platform,
           "BEAGLETRACK_PORT": "0", "BEAGLETRACK_BIND_IP": "127.0.0.1", "APP_COOKIE_SECURE": "auto"}
    compose = ("compose", "--project-name", project)
    try:
        print(output("run", "--rm", "--platform", platform, "--entrypoint", "php",
                     "-v", f"{ROOT}:/source:ro", image, "/source/tests/run.php").splitlines()[-1])
        docker(*compose, "up", "-d", "--pull", "never", env=env)
        port = output(*compose, "port", "beagletrack", "8080", env=env).rsplit(":", 1)[1]
        wait_http(port)
        run_http_suite(name, "", secrets.token_hex(16))
        docker("exec", name, "php", "-r", f"""
            require '{APP}/app/bootstrap.php';
            saveSeedbox(database(), ['origin'=>'http://192.168.150.10:9091','client'=>'transmission',
                'username'=>'smoke-account','api_key'=>'smoke-value']);
        """)
        state = runtime_state(name)
        assert state.startswith("10 1 ") and state.endswith(" smoke-value")
        for operation in (("restart",), ("up", "-d", "--force-recreate", "--pull", "never")):
            docker(*compose, *operation, env=env)
            port = output(*compose, "port", "beagletrack", "8080", env=env).rsplit(":", 1)[1]
            wait_http(port)
            assert runtime_state(name) == state
        # Stage a version 8 schema in this disposable volume, then verify the release upgrades it.
        docker("exec", name, "php", "-r", f"""
            require '{APP}/app/bootstrap.php';
            database()->exec('ALTER TABLE app_preferences DROP COLUMN theme; PRAGMA user_version=8');
        """)
        docker(*compose, "up", "-d", "--force-recreate", "--pull", "never", env=env)
        port = output(*compose, "port", "beagletrack", "8080", env=env).rsplit(":", 1)[1]
        wait_http(port)
        assert runtime_state(name) == state
        # Never print the storage key or backup. Stream both into a separate volume.
        docker("exec", name, "php", APP + "/bin/admin.php", "backup", DATA + "/fixture-backup.sqlite")
        backup = docker("exec", name, "cat", DATA + "/fixture-backup.sqlite").stdout
        key = docker("exec", name, "cat", DATA + "/secrets/encryption.key").stdout
        docker("volume", "create", restored_volume)
        run = ("run", "--rm", "-i", "--platform", platform, "-v", restored_volume + ":" + DATA, image)
        docker(*run, "php", "-r", f"""
            require '{APP}/app/bootstrap.php';
            $key=stream_get_contents(STDIN);
            createInstallationSecret('encryption.key', static fn()=>trim($key));
        """, data=key)
        docker(*run, "php", APP + "/bin/admin.php", "restore", data=backup)
        restored = output(*run, "php", "-r", f"""
            require '{APP}/app/bootstrap.php';
            $db=database();
            echo $db->query('PRAGMA integrity_check')->fetchColumn(), ' ',
                 $db->query('SELECT COUNT(*) FROM admins')->fetchColumn(), ' ',
                 decryptSecret($db->query('SELECT secret FROM seedbox')->fetchColumn());
        """)
        assert restored == "ok 1 smoke-value"
        print("Docker: setup, authentication, restart, recreation, schema upgrade and backup/restore passed.")
    except Exception:
        print(output(*compose, "logs", "--tail", "35", env=env, check=False))
        raise
    finally:
        docker(*compose, "down", "--volumes", env=env, check=False)
        docker("volume", "rm", restored_volume, check=False)


def setup_race(image, platform):
    name = "beagle-race-" + secrets.token_hex(5)
    volume = name + "-data"
    try:
        docker("run", "-d", "--platform", platform, "--name", name,
               "-p", "127.0.0.1::8080", "-v", f"{volume}:{DATA}", image)
        port = output("port", name, "8080/tcp").rsplit(":", 1)[1]
        wait_http(port)
        url = f"http://127.0.0.1:{port}/"
        barrier = Barrier(2, timeout=15)

        class NoRedirect(urllib.request.HTTPRedirectHandler):
            def redirect_request(self, *args, **kwargs):
                return None

        def claim(username):
            browser = urllib.request.build_opener(
                urllib.request.HTTPCookieProcessor(CookieJar()), NoRedirect())
            with browser.open(url, timeout=10) as response:
                token = re.search(rb'name="csrf-token" content="([a-f0-9]{64})"', response.read())[1].decode()
            password = secrets.token_hex(16)
            form = urlencode(dict(action="setup", csrf=token, username=username,
                                  password=password, password_confirmation=password))
            barrier.wait()
            try:
                with browser.open(url, data=form.encode(), timeout=12) as response:
                    return response.status
            except urllib.error.HTTPError as error:
                return error.code

        with ThreadPoolExecutor(max_workers=2) as pool:
            assert sorted(pool.map(claim, ("race-first", "race-second"))) == [303, 409]
        assert output("exec", name, "php", "-r",
                      'require "app/bootstrap.php"; echo database()->query("SELECT count(*) FROM admins")->fetchColumn();') == "1"
        with urllib.request.urlopen(url, timeout=5) as response:
            assert b'id="setup-form"' not in response.read()
        print("Two concurrent browser setup requests created exactly one administrator.")
    finally:
        docker("rm", "-f", name, check=False)
        docker("volume", "rm", volume, check=False)


def migrate_previous(image, previous_image, platform, legacy_email=False):
    name = "beagle-migration-" + secrets.token_hex(5)
    volume = name + "-data"
    password = secrets.token_hex(16)
    fixture_email = "fixture@example.test"
    secret = secrets.token_hex(16)
    try:
        legacy = ("run", "--rm", "-i", "--platform", platform, "-v", f"{volume}:{DATA}", previous_image)
        init = ("php", "bin/admin.php", "init", "legacy-fixture")
        if legacy_email:
            docker(*legacy, *init, fixture_email, data=(password + "\n").encode())
        else:
            docker(*legacy, *init, data=(password + "\n" + password + "\n").encode())
        docker(*legacy, "php", "-r", """
            require 'app/bootstrap.php';
            saveSeedbox(database(), ['origin'=>'http://192.168.150.10:9091','client'=>'transmission',
                'username'=>'migration-fixture','api_key'=>trim(stream_get_contents(STDIN))]);
        """, data=secret.encode())
        docker("run", "-d", "--platform", platform, "--name", name,
               "-p", "127.0.0.1::8080", "-v", f"{volume}:{DATA}", image)
        port = output("port", name, "8080/tcp").rsplit(":", 1)[1]
        wait_http(port)
        result = output("exec", "-i", name, "php", "-r", """
            require 'app/bootstrap.php';
            [$password, $email, $expected] = explode("\n", stream_get_contents(STDIN));
            $db = database();
            $admin = $db->query('SELECT * FROM admins')->fetch(PDO::FETCH_ASSOC);
            $secret = $db->query('SELECT secret FROM seedbox')->fetchColumn();
            echo ($email === '' || ($admin['email'] ?? null) === $email) && password_verify($password, $admin['password_hash'])
                && decryptSecret($secret) === $expected ? 'ok' : 'error';
        """, data="\n".join((password, fixture_email if legacy_email else "", secret)).encode())
        assert result == "ok"
        with urllib.request.urlopen(f"http://127.0.0.1:{port}/", timeout=5) as response:
            assert b'id="setup-form"' not in response.read()
        print(f"{previous_image} volume retained its administrator and encrypted SeedBox credential.")
    finally:
        docker("rm", "-f", name, check=False)
        docker("volume", "rm", volume, check=False)


def native_smoke(package, image, platform):
    with tempfile.TemporaryDirectory(prefix="beagle-native-") as raw:
        work = Path(raw)
        work.chmod(0o755)
        with zipfile.ZipFile(package) as archive:
            archive.extractall(work)
        app = "/opt/native/beagletrack"
        for mount in ("", "/tracker"):
            name = "beagle-native-" + secrets.token_hex(5)
            volume = name + "-data"
            conf = work / "apache.conf"
            conf.write_text(f"""ServerName localhost
<VirtualHost *:8080>
    DocumentRoot {"/var/www/html" if mount else app + "/public"}
    {f'Alias {mount}/ {app}/public/' if mount else ""}
    <Directory {app}/public>
        AllowOverride None
        Options -Indexes
        DirectoryIndex index.php
        Require all granted
    </Directory>
</VirtualHost>
""", encoding="ascii")
            try:
                docker("run", "-d", "--platform", platform, "--name", name, "-p", "127.0.0.1::8080",
                       "-v", f"{work}:/opt/native:ro",
                       "-v", f"{conf}:/etc/apache2/sites-available/000-default.conf:ro",
                       "-v", volume + ":" + DATA, image)
                port = output("port", name, "8080/tcp").rsplit(":", 1)[1]
                wait_http(port, mount)
                run_http_suite(name, mount, secrets.token_hex(16))
                prefix = f"http://127.0.0.1:{port}{mount}/"
                for path in ("beagletrack.sqlite", "secrets/encryption.key", ".git/config", "bin/admin.php"):
                    try:
                        urllib.request.urlopen(prefix + path, timeout=3).close()
                    except urllib.error.HTTPError as error:
                        assert error.code in {403, 404}, error.code
                    else:
                        raise AssertionError(f"Private path unexpectedly accessible: {path}")
                docker("exec", name, "php", app + "/bin/admin.php", "backup", DATA + "/native-test.sqlite")
                backup = docker("exec", name, "cat", DATA + "/native-test.sqlite").stdout
                key = docker("exec", name, "cat", DATA + "/secrets/encryption.key").stdout
                docker("exec", name, "mkdir", "-m", "700", "/tmp/native-restored")
                target = ("exec", "-i", "-e", "APP_DATA_DIR=/tmp/native-restored", name, "php")
                docker(*target, "-r", f"""
                    require '{app}/app/bootstrap.php';
                    $value=stream_get_contents(STDIN);
                    createInstallationSecret('encryption.key', static fn()=>trim($value));
                """, data=key)
                docker(*target, app + "/bin/admin.php", "restore", data=backup)
                restore_state = output(*target, "-r", f"""
                    require '{app}/app/bootstrap.php';
                    $db=database();
                    echo $db->query('PRAGMA integrity_check')->fetchColumn(), ' ', adminExists($db);
                """)
                assert restore_state == "ok 1"
                print(f"Native ZIP on Apache at {mount or '/'}: setup, login, relative paths, private storage and restore passed.")
            except Exception:
                print(output("logs", "--tail", "35", name, check=False))
                raise
            finally:
                docker("rm", "-f", name, check=False)
                docker("volume", "rm", volume, check=False)
        name = "beagle-native-blocked-" + secrets.token_hex(5)
        try:
            docker("run", "-d", "--platform", platform, "--name", name, "-p", "127.0.0.1::8080",
                   "-v", f"{work}:/opt/native:ro",
                   "-v", f"{conf}:/etc/apache2/sites-available/000-default.conf:ro",
                   "--tmpfs", "/var/www/html:uid=33,gid=33,mode=0755",
                   "-e", "APP_DATA_DIR=/var/www/html", image)
            port = output("port", name, "8080/tcp").rsplit(":", 1)[1]
            wait_http(port, "/tracker", expected=503)
            try:
                urllib.request.urlopen(f"http://127.0.0.1:{port}/tracker/", timeout=3).close()
            except urllib.error.HTTPError as error:
                assert error.code == 503 and b'id="setup-form"' not in error.read()
            else:
                raise AssertionError("Setup was offered with public storage")
            print("Native ZIP rejects writable storage inside the effective document root.")
        finally:
            docker("rm", "-f", name, check=False)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--image", required=True)
    parser.add_argument("--zip", type=Path)
    parser.add_argument("--platform", default="linux/amd64")
    parser.add_argument("--rc01-image")
    parser.add_argument("--previous-image", action="append", default=[])
    options = parser.parse_args()
    try:
        docker_smoke(options.image, options.platform)
        setup_race(options.image, options.platform)
        if options.rc01_image:
            migrate_previous(options.image, options.rc01_image, options.platform, legacy_email=True)
        for previous_image in options.previous_image:
            migrate_previous(options.image, previous_image, options.platform)
        if options.zip:
            native_smoke(options.zip, options.image, options.platform)
    except subprocess.CalledProcessError as error:
        if error.stdout:
            print(error.stdout.decode(errors="replace"))
        if error.stderr:
            print(error.stderr.decode(errors="replace"))
        raise
