import json
import shlex
import os
import ssl
import subprocess
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from discover_agent import transport


class Recorder(BaseHTTPRequestHandler):
    requests = []

    def do_POST(self):
        body = self.rfile.read(int(self.headers["Content-Length"]))
        Recorder.requests.append({
            "path": self.path,
            "auth": self.headers.get("Authorization"),
            "type": self.headers.get("Content-Type"),
            "body": json.loads(body),
        })
        reply = json.dumps({"status": "ok"}).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(reply)))
        self.end_headers()
        self.wfile.write(reply)

    def log_message(self, *args):
        pass


def sh(cmd):
    return subprocess.run(cmd, shell=True, check=True, capture_output=True).stdout


class TransportTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        cls.cert = os.path.join(cls.tmp.name, "cert.pem")
        key = os.path.join(cls.tmp.name, "key.pem")
        q_key, q_cert = shlex.quote(key), shlex.quote(cls.cert)
        sh(
            f"openssl req -x509 -newkey rsa:2048 -nodes -keyout {q_key} -out {q_cert} "
            "-days 1 -subj /CN=localhost -addext subjectAltName=DNS:localhost,IP:127.0.0.1"
        )
        # Reference pin computed by openssl, to cross-check our DER parsing.
        cls.pin = sh(
            f"openssl x509 -in {q_cert} -pubkey -noout | openssl pkey -pubin -outform der "
            "| openssl dgst -sha256 -binary | base64"
        ).decode().strip()

        cls.server = ThreadingHTTPServer(("127.0.0.1", 0), Recorder)
        # Rejected handshakes are expected here; keep the test output clean.
        cls.server.handle_error = lambda request, address: None
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(cls.cert, key)
        cls.server.socket = context.wrap_socket(cls.server.socket, server_side=True)
        cls.url = f"https://localhost:{cls.server.server_address[1]}"
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()
        cls.tmp.cleanup()

    def setUp(self):
        Recorder.requests = []

    def test_plain_http_is_refused(self):
        with self.assertRaises(ValueError):
            transport.post_json("http://central.example.com/api", {})

    def test_untrusted_certificate_is_rejected(self):
        with self.assertRaises(ssl.SSLError):
            transport.post_json(self.url + "/api/v1/inventory", {"a": 1}, token="t")
        self.assertEqual(Recorder.requests, [])

    def test_posts_json_with_bearer_token_when_ca_is_trusted(self):
        status, body = transport.post_json(
            self.url + "/api/v1/inventory", {"a": 1}, token="tok", ca_file=self.cert
        )
        self.assertEqual((status, body), (200, {"status": "ok"}))
        self.assertEqual(
            Recorder.requests,
            [{"path": "/api/v1/inventory", "auth": "Bearer tok",
              "type": "application/json", "body": {"a": 1}}],
        )

    def test_matching_pin_is_accepted(self):
        status, _ = transport.post_json(
            self.url + "/x", {}, ca_file=self.cert, pin_sha256=self.pin
        )
        self.assertEqual(status, 200)
        status, _ = transport.post_json(
            self.url + "/x", {}, ca_file=self.cert, pin_sha256="sha256/" + self.pin
        )
        self.assertEqual(status, 200)

    def test_wrong_pin_aborts_before_sending(self):
        with self.assertRaises(transport.PinMismatch):
            transport.post_json(
                self.url + "/x", {"secret": 1}, token="tok", ca_file=self.cert,
                pin_sha256="AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
            )
        self.assertEqual(Recorder.requests, [])


class RawRecorder(BaseHTTPRequestHandler):
    bodies = []

    def do_POST(self):
        RawRecorder.bodies.append(self.rfile.read(int(self.headers["Content-Length"])))
        self.send_response(200)
        self.send_header("Content-Length", "0")
        self.end_headers()

    def log_message(self, *args):
        pass


class WireFormatTest(unittest.TestCase):
    """The body is what the 16 MiB cap measures: compact UTF-8."""

    def post(self, payload):
        RawRecorder.bodies = []
        with tempfile.TemporaryDirectory() as tmp:
            cert, key = os.path.join(tmp, "c.pem"), os.path.join(tmp, "k.pem")
            sh(f"openssl req -x509 -newkey rsa:2048 -nodes -keyout {shlex.quote(key)} -out {shlex.quote(cert)} "
               "-days 1 -subj /CN=localhost -addext subjectAltName=DNS:localhost")
            server = ThreadingHTTPServer(("127.0.0.1", 0), RawRecorder)
            self.addCleanup(server.server_close)
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(cert, key)
            server.socket = context.wrap_socket(server.socket, server_side=True)
            thread = threading.Thread(target=server.serve_forever, daemon=True)
            thread.start()
            try:
                transport.post_json(f"https://localhost:{server.server_address[1]}/x", payload, ca_file=cert)
            finally:
                server.shutdown()
                thread.join()
        return RawRecorder.bodies[0]

    def test_compact_utf8(self):
        self.assertEqual(self.post({"a": 1, "b": ["é"]}), '{"a":1,"b":["é"]}'.encode("utf-8"))

    def test_a_lone_surrogate_cannot_stop_the_send(self):
        self.assertEqual(json.loads(self.post({"hostname": "web\udcff"})), {"hostname": "web?"})



class ConnectAnyTest(unittest.TestCase):
    """connect_any: every address gets CONNECT_TIMEOUT, and a total failure names each one."""

    V4 = (2, 1, 6, "", ("192.0.2.10", 443))
    V6 = (10, 1, 6, "", ("2001:db8::10", 443, 0, 0))

    def resolver(self, *infos):
        return lambda host, port, *args, **kwargs: list(infos)

    def test_tries_every_address_with_the_connect_timeout(self):
        calls = []

        class Sock:
            def settimeout(self, value):
                calls.append(("settimeout", value))

        def connector(address, timeout):
            calls.append((address[0], timeout))
            if address[0] == "192.0.2.10":
                raise TimeoutError("timed out")
            return Sock()

        transport.connect_any("central.example.com", 443, 300,
                              resolver=self.resolver(self.V4, self.V6), connector=connector)

        self.assertEqual(calls, [
            ("192.0.2.10", transport.CONNECT_TIMEOUT),
            ("2001:db8::10", transport.CONNECT_TIMEOUT),
            ("settimeout", 300),
        ])

    def test_lists_every_failed_address(self):
        def connector(address, timeout):
            if address[0] == "192.0.2.10":
                raise TimeoutError("timed out")
            raise OSError(__import__("errno").ENETUNREACH, "Network is unreachable")

        with self.assertRaises(transport.CentralUnreachable) as caught:
            transport.connect_any("central.example.com", 443, 300,
                                  resolver=self.resolver(self.V4, self.V6), connector=connector)

        self.assertEqual(str(caught.exception),
                         "Central injoignable : 192.0.2.10:443 délai dépassé (15 s) ; "
                         "[2001:db8::10]:443 réseau injoignable")
        self.assertIsInstance(caught.exception, OSError)

    def test_dns_failure_is_reported(self):
        import socket

        def resolver(*args, **kwargs):
            raise socket.gaierror(-2, "Name or service not known")

        with self.assertRaises(transport.CentralUnreachable) as caught:
            transport.connect_any("central.example.com", 443, 300, resolver=resolver,
                                  connector=lambda *a: self.fail("no connection without an address"))

        self.assertEqual(str(caught.exception),
                         "Central injoignable : résolution DNS de central.example.com impossible "
                         "(Name or service not known)")

    def test_post_json_reports_an_unreachable_central(self):
        import errno
        from unittest import mock

        refused = OSError(errno.ECONNREFUSED, "Connection refused")
        with mock.patch.object(transport.socket, "getaddrinfo", self.resolver(self.V4)), \
                mock.patch.object(transport.socket, "create_connection", side_effect=refused), \
                self.assertRaises(transport.CentralUnreachable) as caught:
            transport.post_json("https://central.example.com/api/v1/inventory", {})
        self.assertEqual(str(caught.exception), "Central injoignable : 192.0.2.10:443 connexion refusée")

if __name__ == "__main__":
    unittest.main()
