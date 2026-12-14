#!/usr/bin/env python3
"""A proxy in front of the local site that can pretend a deploy or an outage (BackAfterDeployTests).

Every HTML page gets one more `data-turbo-track="reload"` element with a version, as a deploy changes the names of the
build's files; `/en/import` always has a version of its own, like a page with files of its own. `POST /__probe/deploy` raises the version, `/__probe/down` drops every connection until `/__probe/up`.

    python3 ios/ci/deploy_probe_proxy.py [port, default 8123] [site, default localhost:8080]

and build the app with `MSP_BASE_URL = http:/$()/localhost:8123` (ios/Config/Local.xcconfig).
"""
import http.client
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 8123
SITE = sys.argv[2] if len(sys.argv) > 2 else "localhost:8080"
HOP_BY_HOP = {"connection", "keep-alive", "transfer-encoding", "content-length", "content-encoding", "upgrade"}
state = {"version": 1, "down": False}


class Probe(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def handle_any(self):
        if self.path.startswith("/__probe/"):
            action = self.path.rsplit("/", 1)[1]
            if action == "deploy":
                state["version"] += 1
            elif action in ("down", "up"):
                state["down"] = action == "down"
            return self.answer(200, [("Content-Type", "text/plain")], f"{state}".encode())
        if state["down"]:
            print(f"DOWN {self.command} {self.path}", flush=True)
            self.close_connection = True
            return self.connection.close()

        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        headers = {k: v for k, v in self.headers.items() if k.lower() not in HOP_BY_HOP | {"accept-encoding"}}
        site = http.client.HTTPConnection(SITE, timeout=60)
        site.request(self.command, self.path, body or None, headers)
        response = site.getresponse()
        content = response.read()
        if (response.getheader("Content-Type") or "").startswith("text/html"):
            own = "own-" if self.path.startswith("/en/import") else ""
            tracked = f'<meta name="deploy-probe" content="{own}{state["version"]}" data-turbo-track="reload">'
            content = content.replace(b"</head>", tracked.encode() + b"</head>", 1)
            print(f"v{state['version']} {response.status} {self.command} {self.path}", flush=True)
        self.answer(response.status, [(k, v) for k, v in response.getheaders() if k.lower() not in HOP_BY_HOP], content)

    def answer(self, status, headers, content):
        self.send_response_only(status)
        for name, value in headers:
            self.send_header(name, value)
        self.send_header("Content-Length", str(len(content)))
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(content)

    do_GET = do_POST = do_HEAD = do_PUT = do_DELETE = handle_any

    def log_message(self, *_):
        pass


if __name__ == "__main__":
    ThreadingHTTPServer(("127.0.0.1", PORT), Probe).serve_forever()
