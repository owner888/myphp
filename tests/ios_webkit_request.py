"""Loopback-only WKNavigationAction metadata experiment. No production network grants."""
from http.server import BaseHTTPRequestHandler, HTTPServer
import subprocess
import sys
import threading
import uuid

receipts = []
labels = [str(uuid.uuid4()), str(uuid.uuid4())]


class Handler(BaseHTTPRequestHandler):
    timeout = 5

    def log_message(self, *args):
        pass

    def do_GET(self):
        raw = self.requestline + str(self.headers)
        receipts.append((self.path, any(tag in raw for tag in labels + ['myphp.fixture.navigation'])))
        if self.path in ('/start', '/hop'):
            self.send_response(302 if self.path == '/start' else 307)
            self.send_header('Location', '/hop' if self.path == '/start' else '/final')
        else:
            self.send_response(200)
        self.send_header('Content-Type', 'text/html')
        self.send_header('Cache-Control', 'no-store')
        self.send_header('Content-Security-Policy', "default-src 'none'")
        self.end_headers()
        if self.path == '/final':
            self.wfile.write(b'<!doctype html><title>Fixture</title>')


with HTTPServer(('127.0.0.1', 0), Handler) as server:
    threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        subprocess.run(['xcrun', 'simctl', 'spawn', sys.argv[1], sys.argv[2],
                        str(server.server_port), *labels], timeout=25, check=True)
    finally:
        server.shutdown()
if receipts != [('/start', False), ('/hop', False), ('/final', False)]:
    sys.exit('unexpected targets, request count or metadata on the wire')
print('PASS: identical URL replacement, 302/307, script and reload refusal; three GETs without request metadata')
