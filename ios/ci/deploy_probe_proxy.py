#!/usr/bin/env python3
"""A proxy in front of the local site that can pretend a deploy, an outage or a server that never
answers (BackAfterDeployTests, NoEndlessLoadingTests).

Every HTML page gets one more `data-turbo-track="reload"` element with a version, as a deploy changes the names of the
build's files; `/en/import` always has a version of its own, like a page with files of its own. `POST /__probe/deploy` raises the version, `/__probe/down` drops every connection until `/__probe/up`.
`/__probe/hang` takes every request and answers none until `/__probe/up` (late, if the app still waits), `/__probe/stuck` does
the same but for the health address, `/__probe/trouble` answers that one 503; `/__probe/empty` gives every page an empty
body until `/__probe/up`, `/__probe/empties` is how many it gave; `/__probe/otherbar` answers again, with another icon among the
top bar's buttons, `/__probe/limited` answers pages 429; `/__probe/posts` is
the number of POSTs of forms since the last hang.

With a third argument - this checkout's `assets/native_visit_limit.js` - the pages run that file too, for a site whose
built files do not have it yet.

A site in the dev environment shows Symfony's toolbar at the bottom of every page, over the page's own buttons there (Log
out, the bar with Discard): it is taken out, no player ever sees it.

    python3 ios/ci/deploy_probe_proxy.py [port, default 8123] [site, default localhost:8080]

and build the app with `MSP_BASE_URL = http:/$()/localhost:8123` (ios/Config/Local.xcconfig).
"""
import http.client
import re
import sys
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 8123
SITE = sys.argv[2] if len(sys.argv) > 2 else "localhost:8080"
SCRIPT = ""
if len(sys.argv) > 3:
    with open(sys.argv[3]) as file:
        SCRIPT = ('<script type="module">if (!window.mspProbeLimit) { window.mspProbeLimit = true;\n'
                  + file.read().replace("export ", "") + "\ninstallNativeVisitLimit(window.Turbo, window); }</script>")
TOOLBAR = re.compile(rb"<!-- START of Symfony Web Debug Toolbar -->.*<!-- END of Symfony Web Debug Toolbar -->", re.S)
HOP_BY_HOP = {"connection", "keep-alive", "transfer-encoding", "content-length", "content-encoding", "upgrade"}
state = {"version": 1, "down": False, "hang": False, "stuck": False, "trouble": False, "posts": 0, "empty": False, "empties": 0, "otherbar": False, "limited": False}


class Probe(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def handle_any(self):
        if self.path.startswith("/__probe/"):
            action = self.path.rsplit("/", 1)[1]
            if action == "deploy":
                state["version"] += 1
            elif action in ("down", "up"):
                state["down"] = action == "down"
                state["hang"] = state["stuck"] = state["trouble"] = state["empty"] = state["otherbar"] = state["limited"] = False
            elif action in ("hang", "stuck", "trouble"):
                state["hang"] = True
                state["stuck"] = action == "stuck"
                state["trouble"] = action == "trouble"
                state["posts"] = 0
            elif action in ("otherbar", "limited"):
                state["hang"] = False
                state[action] = True
            elif action == "empty":
                state["empty"], state["empties"] = True, 0
            elif action in ("posts", "empties"):
                return self.answer(200, [("Content-Type", "text/plain")], str(state[action]).encode())
            return self.answer(200, [("Content-Type", "text/plain")], f"{state}".encode())
        if self.command == "POST" and not self.path.startswith("/native/"):
            state["posts"] += 1
        if state["trouble"] and self.path.startswith("/-/health-check/"):
            return self.answer(503, [], b"")
        if state["hang"] and not (state["stuck"] and self.path.startswith("/-/health-check/")):
            print(f"HANG {time.strftime('%H:%M:%S')} {self.command} {self.path}", flush=True)
            while state["hang"]:
                time.sleep(0.2)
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
        empty = False
        if (response.getheader("Content-Type") or "").startswith("text/html"):
            content = TOOLBAR.sub(b"", content)
            own = "own-" if self.path.startswith("/en/import") else ""
            tracked = f'<meta name="deploy-probe" content="{own}{state["version"]}" data-turbo-track="reload">'
            if state["otherbar"]:
                content = content.replace(b'data-ios-image="magnifyingglass"', b'data-ios-image="magnifyingglass.circle"')
            if state["limited"]:
                return self.answer(429, [("Content-Type", "text/html")], b"<html><body>Limited</body></html>")
            empty = state["empty"] and response.status == 200
            if empty:
                content = re.sub(rb"(<body[^>]*>).*</body>", rb"\1</body>", content, flags=re.S)
            content = content.replace(b"</head>", tracked.encode() + SCRIPT.encode() + b"</head>", 1)
            print(f"v{state['version']} {response.status} {self.command} {self.path}", flush=True)
        self.answer(response.status, [(k, v) for k, v in response.getheaders() if k.lower() not in HOP_BY_HOP], content)
        # Only what arrived: iOS asks again by itself when a connection drops
        if empty:
            state["empties"] += 1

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
