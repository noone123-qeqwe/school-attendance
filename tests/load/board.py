"""The classroom screen: a teacher puts the current QR here and students read it. Holds text in memory only."""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

SCREENS = {}


class Board(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def reply(self, body=b""):
        self.send_response(200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        self.reply(SCREENS.get(self.path, b""))

    def do_POST(self):
        body = self.rfile.read(int(self.headers.get("Content-Length", 0)))
        SCREENS.clear() if self.path == "/clear" else SCREENS.__setitem__(self.path, body)
        self.reply()

    def log_message(self, *args):
        pass


ThreadingHTTPServer(("", 9000), Board).serve_forever()
