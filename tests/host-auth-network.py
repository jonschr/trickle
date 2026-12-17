#!/usr/bin/env python3
"""Host authentication over verified TLS loopback; no WordPress sites or real migrations."""
import base64, hashlib, hmac, json, os, secrets, ssl, subprocess, tempfile, threading, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

seen = []
cookie = "host-fixture-token-one-1234567890"
manifest_count = 0


class Handler(BaseHTTPRequestHandler):
    def handle(self):
        try:
            super().handle()
        except ConnectionResetError:
            # The intentional untrusted-certificate check closes TLS before HTTP.
            pass

    def log_message(self, *args):
        pass

    def do_POST(self):
        global cookie, manifest_count
        size = int(self.headers.get("Content-Length", "0"))
        body = self.rfile.read(size) if size else b""
        if self.headers.get("Transfer-Encoding") == "chunked":
            while True:
                size = int(self.rfile.readline().strip(), 16)
                if not size:
                    self.rfile.readline()
                    break
                body += self.rfile.read(size)
                self.rfile.read(2)
        action = parse_qs(urlsplit(self.path).query)["trickle"][0]
        seen.append({"path": self.path, "action": action, "cookie": self.headers.get("Cookie"),
                     "ua": self.headers.get("User-Agent"), "tls": isinstance(self.connection, ssl.SSLSocket)})
        key = "c" * 64 if self.headers["X-CSM-Key-Id"] == hashlib.sha256(("c" * 64).encode()).hexdigest()[:24] else "a" * 64
        message = "\n".join([action, self.headers["X-CSM-Time"], self.headers["X-CSM-Nonce"],
                             self.headers["X-CSM-Hash"], self.headers["X-CSM-Params"]])
        assert hmac.compare_digest(self.headers["X-CSM-Signature"], hmac.new(key.encode(), message.encode(), hashlib.sha256).hexdigest())
        assert self.headers["Authorization"] == "Basic " + base64.b64encode(b"fixture:basic-secret").decode()
        if urlsplit(self.path).path == "/redirect":
            self.send_response(302)
            self.send_header("Location", f"http://127.0.0.1:{plain.server_port}/leak")
            self.send_header("Content-Length", "0")
            self.end_headers()
            return
        data = {"received": len(body)}
        if action in ["manifest", "version"]:
            assert json.loads(base64.b64decode(self.headers["X-CSM-Params"]))["host_auth"] == "wpengine-v1"
            if action == "version":
                cookie = "host-fixture-token-two-1234567890"
            else:
                manifest_count += 1
            if action == "version" or manifest_count == 1:
                data["platform_auth"] = {"provider": "wpengine", "cookie": cookie}
        if action in ["live_receive", "update_trickle_zip", "live_files"]:
            assert self.headers.get("Cookie") == "wpe-auth=" + cookie
        payload = b"verified download" if action == "live_files" else json.dumps({"ok": True, "data": data}).encode()
        self.send_response(200)
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)


with tempfile.TemporaryDirectory(prefix="trickle-host-auth-") as tmp:
    temp = Path(tmp)
    # Exercise the real request authenticator and host API gate through CGI input.
    receiver = Path(__file__).with_name("host-auth-handshake.php").resolve()
    for label, opt_in, body_flag, writable, tls, tamper, expected in [
        ("old controller", False, False, True, True, False, False),
        ("body-only opt-in", False, True, True, True, False, False),
        ("signed opt-in", True, False, True, True, False, True),
        ("read-only key", True, False, False, True, False, False),
        ("plaintext", True, False, True, False, False, False),
        ("tampered opt-in", True, False, True, True, True, False),
    ]:
        signing_key = ("a" if writable else "b") * 64
        body = json.dumps({"host_auth": "wpengine-v1"} if body_flag else {}).encode()
        params = base64.b64encode(json.dumps({"host_auth": "wpengine-v1"} if opt_in else {}).encode()).decode()
        stamp, nonce = str(int(time.time())), secrets.token_hex(16)
        digest = hashlib.sha256(body).hexdigest()
        signature = hmac.new(signing_key.encode(), "\n".join(["version", stamp, nonce, digest, params]).encode(), hashlib.sha256).hexdigest()
        env = {**os.environ, "REDIRECT_STATUS": "200", "REQUEST_METHOD": "POST", "SCRIPT_FILENAME": str(receiver),
               "CONTENT_LENGTH": str(len(body)), "CONTENT_TYPE": "application/json", "HTTPS": "on" if tls else "off",
               "HTTP_X_CSM_KEY_ID": hashlib.sha256(signing_key.encode()).hexdigest()[:24], "HTTP_X_CSM_TIME": stamp,
               "HTTP_X_CSM_NONCE": nonce, "HTTP_X_CSM_HASH": digest, "HTTP_X_CSM_PARAMS": params,
               "HTTP_X_CSM_SIGNATURE": "0" * 64 if tamper else signature}
        reply = subprocess.run(["php-cgi"], input=body, env=env, capture_output=True, timeout=10)
        assert reply.returncode == 0 and not reply.stderr, reply.stderr
        payload = json.loads(reply.stdout.replace(b"\r\n", b"\n").split(b"\n\n", 1)[1])
        assert payload["offered"] is expected and payload["api_calls"] == int(expected), (label, payload)
        assert bool(payload.get("rejected")) == tamper, (label, payload)
        print("PASS real signed CGI host-auth gate: " + label)
    cert, key = temp / "cert.pem", temp / "key.pem"
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                    "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1,DNS:localhost",
                    "-keyout", str(key), "-out", str(cert)], check=True, capture_output=True)
    secure = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(cert, key)
    secure.socket = context.wrap_socket(secure.socket, server_side=True)
    plain = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    threads = [threading.Thread(target=server.serve_forever, daemon=True) for server in [secure, plain]]
    for thread in threads:
        thread.start()
    try:
        result = subprocess.run(["php", str(Path(__file__).with_suffix(".php")),
                                 f"https://127.0.0.1:{secure.server_port}", str(cert), str(temp),
                                 f"http://127.0.0.1:{plain.server_port}"], capture_output=True, text=True, timeout=60)
        print(result.stdout, end="")
        print(result.stderr, end="")
        if result.returncode:
            raise SystemExit(result.returncode)
        assert len(seen) == 11, seen
        assert all(r["ua"] == "Trickle/fixture (+https://github.com/jonschr/trickle)" for r in seen)
        assert not any("/leak" in r["path"] for r in seen), seen
        assert all(r["cookie"] is None for r in seen if not r["tls"])
        assert [r["cookie"] for r in seen if r["action"] == "observe" and urlsplit(r["path"]).path != "/redirect"] == [None, None, None]
        assert next(r["cookie"] for r in seen if urlsplit(r["path"]).path == "/redirect") == "wpe-auth=redirect-fixture-token-1234567890"
        print("PASS 11 native requests: verified TLS, signed auth, Basic Auth, streamed upload/download, ZIP body, renewal, withdrawal, no HTTP/redirect/key leaks")
    finally:
        for server in [secure, plain]:
            server.shutdown()
            server.server_close()
        for thread in threads:
            thread.join()
