"""Ephemeral loopback origins for the simulator only. No files or external traffic."""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import base64
import json
import os
import plistlib
import socket
import subprocess
import sys
import threading
import uuid
from urllib.parse import parse_qs, urlsplit
from email import policy as mail_policy
from email.parser import BytesParser

work = Path(sys.argv[1])
device = sys.argv[2]
production_deadline = os.environ.get('MYPHP_TEST_DOWNLOAD_DEADLINE') == '1'
documents = ('/control', '/restricted', '/filtered', '/baseline', '/selective')
requests = []
host_requests = []
upgrades = []
storage_cookies = []
icon_headers = []
release = threading.Event()
retired = threading.Event()


class IPv6Server(ThreadingHTTPServer):
    address_family = socket.AF_INET6


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def account(self, title):
        member = title == 'Member'
        fields = '' if member else '<input name="user" value="demo"><input type="password" name="pw">'
        target = '/sign-out' if member else '/sign-in'
        body = f'<!doctype html><title>{title}</title><form method="post" action="{target}">{fields}<button>Submit</button></form>'.encode()
        self.send_response(200)
        if self.path.startswith('/consent/'):
            self.send_header('Set-Cookie', 'return_flow=' + self.path.split('/')[-1] + '; Path=/; HttpOnly')
        if title in ('Challenge', 'Confirm'):
            step = 'challenge' if title == 'Challenge' else 'confirm'
            self.send_header('Set-Cookie', 'return_flow=' + step + '; Path=/; HttpOnly')
        self.send_header('Content-Type', 'text/html')
        self.send_header('Content-Length', str(len(body)))
        self.send_header('Cache-Control', 'no-store')
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        if self.path == '/sign-in' and self.server.server_port == b:
            size = int(self.headers.get('Content-Length', '0'))
            if not 0 < size <= 100 or self.rfile.read(size) != b'user=demo&pw=':
                return self.send_error(400)
            flow = self.headers.get('Cookie', '').removeprefix('return_flow=')
            requests.append((b, self.path, flow))
            if flow in ('identify', 'challenge'):
                return self.account('Challenge' if flow == 'identify' else 'Confirm')
            self.send_response(307 if flow == 'replay' else 303)
            dest = f'127.0.0.1:{b if flow == "third" else a}'
            self.send_header('Location', f'http://{dest}/callback?code=fixture&state=demo')
            self.send_header('Content-Length', '0')
            self.end_headers()
            return
        if self.path == '/multipart':
            length = int(self.headers.get('Content-Length', '0'))
            if not 0 < length < 131072:
                return self.send_error(400)
            prefix = f"Content-Type: {self.headers['Content-Type']}\r\n\r\n".encode()
            message = BytesParser(policy=mail_policy.default).parsebytes(prefix + self.rfile.read(length))
            fields = [(p.get_param('name', header='content-disposition'), p.get_filename(), p.get_payload(decode=True))
                      for p in message.iter_parts()]
            single = [('note', None, b'fixture'), ('files', 'one.txt', b'one')]
            multi = single + [('files', 'sample data.bin', bytes(range(256))*256)]
            if message.get_content_type() != 'multipart/form-data' or fields not in (single, multi):
                return self.send_error(400)
            requests.append((self.server.server_port, self.path, len(fields)-1))
            self.send_response(303)
            self.send_header('Location', '/uploaded')
            self.end_headers()
            return
        if self.path in ('/sign-in', '/sign-out'):
            logout = self.path == '/sign-out'
            length = int(self.headers.get('Content-Length', '0'))
            body = self.rfile.read(length) if 0 < length <= 100 else b''
            signed = self.headers.get('Cookie') == 'fixture_session=one'
            requests.append((self.server.server_port, self.path, signed))
            if not logout and body == b'user=demo&pw=':
                return self.account('Retry')
            if (logout and (not signed or body)) or (not logout and body != b'user=demo&pw=test%2Bpass'):
                return self.send_error(400)
            self.send_response(303)
            cookie = 'fixture_session=; Max-Age=0' if logout else 'fixture_session=one'
            self.send_header('Set-Cookie', cookie + '; Path=/; HttpOnly; SameSite=Strict')
            self.send_header('Location', '/account')
            self.end_headers()
            return
        length = int(self.headers.get('Content-Length', '0'))
        body = self.rfile.read(length) if 0 < length <= 3 else None
        requests.append((self.server.server_port, self.path, body))
        self.send_response(204 if self.path == '/selected' and body in (b'one', b'two') else 400)
        self.end_headers()

    def do_GET(self):
        if self.path in ('/frames', '/foreign-child'):
            requests.append((self.server.server_port, self.path))
            if self.path == '/frames':
                body = (f'<!doctype html><title>Parent</title><body><script>onmessage=e=>{{'
                        f'if (e.origin==="http://127.0.0.1:{b}") document.body.dataset.child=e.data'
                        f'}}</script><iframe name="receiver" src="http://127.0.0.1:{b}/foreign-child"></iframe>').encode()
            else:
                body = (b'<!doctype html><title>Child</title><p>Frame</p><script>'
                        b'if (!window.myphp && !window.webkit?.messageHandlers?.myphp) '
                        b'parent.postMessage("isolated","*")</script>')
            self.send_response(200)
            self.send_header('Content-Type', 'text/html')
            self.send_header('Cache-Control', 'no-store')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        if self.path.startswith('/form/') and self.server.server_port == a:
            requests.append((a, self.path))
            self.send_response(302)
            self.send_header('Set-Cookie', 'flow_state=demo; Path=/; HttpOnly; SameSite=Lax')
            self.send_header('Location', f'http://localhost:{b}/consent/' + self.path.split('/')[-1])
            self.send_header('Content-Length', '0')
            self.end_headers()
            return
        if self.path.startswith('/consent/') and self.server.server_port == b:
            requests.append((b, self.path))
            return self.account('Login')
        path = urlsplit(self.path).path
        if path.startswith(('/begin/', '/authorize/', '/callback')):
            port = self.server.server_port
            requests.append((port, path))
            query = parse_qs(urlsplit(self.path).query)
            self.send_response(302)
            if port == a and path.startswith('/begin/'):
                flow = path.split('/')[-1]
                self.send_header('Set-Cookie', 'flow_state=demo; Path=/; HttpOnly; SameSite=Lax')
                location = f'http://localhost:{b}/authorize/{flow}?state=demo'
            elif port == b and path.startswith('/authorize/') and query == {'state': ['demo']}:
                flow = path.split('/')[-1]
                value = 'error=access_denied' if flow == 'denied' else 'code=fixture'
                state = 'invalid' if flow == 'wrong' else 'demo'
                location = f'http://127.0.0.1:{a}/callback?{value}&state={state}'
            elif port == a and path == '/callback':
                if query == {'state': ['demo'], 'code': ['fixture']} and 'flow_state=demo' in self.headers.get('Cookie', ''):
                    self.send_header('Set-Cookie', 'fixture_session=one; Path=/; HttpOnly; SameSite=Lax')
                self.send_header('Set-Cookie', 'flow_state=; Max-Age=0; Path=/')
                location = '/account'
            else:
                raise AssertionError('unexpected authorization endpoint')
            self.send_header('Cache-Control', 'no-store')
            self.send_header('Location', location)
            self.send_header('Content-Length', '0')
            self.end_headers()
            return
        if self.path == '/account':
            signed = self.headers.get('Cookie') == 'fixture_session=one'
            requests.append((self.server.server_port, self.path, signed))
            return self.account('Member' if signed else 'Login')
        if self.path == '/export-large':
            requests.append((self.server.server_port, self.path))
            self.send_response(200)
            self.send_header('Content-Type', 'application/octet-stream')
            self.send_header('Content-Length', '268435456')
            self.send_header('Accept-Ranges', 'bytes')
            self.send_header('ETag', '"large"')
            self.end_headers()
            for index in range(256):
                self.wfile.write(bytes([index]) * 1048576)
            return
        if self.path.startswith('/range-'):
            resumed = 'Range' in self.headers
            requests.append((self.server.server_port, self.path, self.headers.get('Range'), self.headers.get('If-Range')))
            offset = 262144 if resumed and self.path != '/range-ignored' else 0
            if self.headers.get('Range') == 'bytes=524288-':
                offset = 524288
            self.send_response(206 if offset else 200)
            self.send_header('Content-Type', 'application/octet-stream')
            self.send_header('Content-Length', str(1048576 - offset))
            self.send_header('Accept-Ranges', 'bytes')
            self.send_header('ETag', '"other"' if resumed and (self.path == '/range-change' or self.path.startswith('/range-relaunch') and phase == 'changed') else '"v1"')
            if offset:
                start = 123 if self.path == '/range-wrong' else offset
                self.send_header('Content-Range', f'bytes {start}-1048575/1048576')
            self.end_headers()
            try:
                partial = not resumed or self.path == '/range-ok' and offset == 262144
                self.wfile.write((bytes(range(251))*4178)[offset:offset+262144 if partial else 1048576])
                if partial:
                    self.connection.settimeout(10)
                    self.connection.recv(1)
            except (ConnectionResetError, BrokenPipeError):
                pass
            return
        if self.path in ('/export-no-headers', '/export-stalled'):
            requests.append((self.server.server_port, self.path))
            if self.path == '/export-stalled':
                self.send_response(200)
                self.send_header('Content-Type', 'application/octet-stream')
                self.send_header('Content-Length', '1048576')
                self.end_headers()
                self.wfile.write(b'x' * 262144)
            # Never finish. Wait for WebKit to close the connection.
            self.connection.settimeout(40 if production_deadline else 12)
            try:
                self.connection.recv(1)
            except ConnectionResetError:
                pass
            return
        if self.path in ('/export-stream', '/export-continued'):
            requests.append((self.server.server_port, self.path))
            self.send_response(200)
            self.send_header('Content-Type', 'application/octet-stream')
            self.send_header('Content-Length', '67108864' if self.path == '/export-continued' else '1048576')
            self.end_headers()
            self.wfile.write(b'x' * 262144)
            self.wfile.flush()
            self.connection.settimeout(10)
            try:
                self.connection.recv(1)  # never finish the body: wait for WKDownload cancellation
            except ConnectionResetError:
                pass
            return
        if self.path.startswith('/export'):
            requests.append((self.server.server_port, self.path))
            hops = {'/export-hop': '/export-unexpected', '/export-local': '/export-next',
                    '/export-next': '/export-final', '/export-loop': '/export-loop',
                    '/export-foreign': f'http://127.0.0.1:{b}/export-other'}
            self.send_response(302 if self.path in hops else 200)
            if self.path in hops:
                self.send_header('Location', hops[self.path])
            if self.path == '/export-final':
                self.send_header('Accept-Ranges', 'bytes')
                self.send_header('ETag', '"final"')
            self.send_header('Content-Type', 'text/html' if self.path == '/export-invalid' else 'text/plain')
            self.send_header('Content-Disposition', 'attachment; filename="../../not-allowed.command"')
            sizes = {'/export-big': '268435457', '/export-overlap': '268435456'}
            self.send_header('Content-Length', sizes.get(self.path, '7'))
            self.send_header('Cache-Control', 'no-store')
            self.end_headers()
            self.wfile.write(b'fixture')
            return
        if self.path in ('/upload-form', '/uploaded'):
            requests.append((self.server.server_port, self.path))
            self.send_response(200)
            self.send_header('Content-Type', 'text/html')
            self.send_header('Content-Security-Policy', "default-src 'none'; connect-src 'self'")
            self.end_headers()
            self.wfile.write(b'<!doctype html><title>Synthetic file upload</title><body>'
                             b'<form action="/multipart" method="post" enctype="multipart/form-data">'
                             b'<input name="note" value="fixture"><input name="files" type="file"></form>')
            return
        if self.path in ('/icon-page', '/icon.png', '/icon-redirect', '/oversize'):
            requests.append((self.server.server_port, self.path))
            self.send_response(302 if self.path == '/icon-redirect' else 200)
            self.send_header('Cache-Control', 'no-store')
            if self.path == '/icon-page':
                self.send_header('Set-Cookie', 'private=test; HttpOnly; Path=/')
                self.send_header('Content-Type', 'text/html')
                body = b'<!doctype html><title>Fixture</title><link rel="icon" href="/icon.png">'
            else:
                icon_headers.append((self.headers.get('Cookie'), self.headers.get('Referer')))
                self.send_header('Content-Type', 'image/png')
                if self.path == '/icon-redirect':
                    self.send_header('Location', '/unexpected')
                body = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
                if self.path == '/oversize':
                    body += bytes(131072)
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            try:
                self.wfile.write(body)
            except (BrokenPipeError, ConnectionResetError):
                pass
            return
        if self.path in ('/policy-plain', '/policy-server', '/policy-rule'):
            requests.append((self.server.server_port, self.path))
            body = b"<!doctype html><p id='match'>test</p><script>window.marker=1</script>"
            self.send_response(200)
            if self.path == '/policy-server':
                self.send_header('Permissions-Policy', 'geolocation=()')
                self.send_header('Content-Security-Policy', "script-src 'none'")
            self.send_header('Content-Type', 'text/html')
            self.send_header('Cache-Control', 'no-store')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        if self.path in ('/static', '/child'):
            requests.append((self.server.server_port, self.path))
            body = (b"<!doctype html><title>Static</title><body onload='window.loaded=true'>"
                    b"<main>Readable</main><script>window.inlineRan=true</script>"
                    b"<iframe src='/child'></iframe><button onclick='window.clicked=true'>Click</button>"
                    if self.path == '/static' else b"<!doctype html><p>Child</p><script>parent.childRan=true</script>")
            self.send_response(200)
            self.send_header('Content-Type', 'text/html')
            self.send_header('Cache-Control', 'no-store')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        if self.path.startswith('/authority.js?'):
            host = self.headers['Host']
            host_requests.append((self.path, host, self.server.server_address[0]))
            body = f'markers.push({json.dumps(host)})'.encode()
            self.send_response(200)
            self.send_header('Content-Type', 'text/javascript')
            self.send_header('Cache-Control', 'no-store')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        requests.append((self.server.server_port, self.path))
        if self.path in documents or self.path in ('/frame', '/image', '/script', '/warm.js', '/fetch', '/xhr', '/socket'):
            content = 'text/html'
            body = b'<!doctype html><title>Frame</title>'
            if self.path in documents:
                meta = ''
                if self.path == '/restricted':
                    meta = """<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">"""
                body = f'<!doctype html>{meta}<title>Fixture</title><body>'.encode()
            elif self.path == '/image':
                content = 'image/svg+xml'
                body = b'<svg xmlns="http://www.w3.org/2000/svg" width="7" height="7"/>'
            elif self.path in ('/script', '/warm.js'):
                content = 'text/javascript'
                # currentScript.src names the original URL even after redirects.
                body = f'markers.push("{self.server.server_port}")'.encode()
            elif self.path in ('/fetch', '/xhr'):
                content = 'text/plain'
                body = b'fixture'
            elif self.path == '/socket':
                upgrades.append((self.server.server_port, self.headers.get('Upgrade', '').lower()))
                self.send_error(403)
                return
            self.send_response(200)
            self.send_header('Content-Type', content)
            self.send_header('Cache-Control', 'private, max-age=120' if self.path == '/warm.js' else 'no-store')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        if self.path in ('/storage', '/permissions'):
            self.send_response(200)
            self.send_header('Content-Type', 'text/html; charset=utf-8')
            self.send_header('Cache-Control', 'no-store')
            self.send_header('Content-Security-Policy', "default-src 'none'; script-src 'unsafe-inline'")
            if self.path == '/storage':
                cookies = self.headers.get_all('Cookie', [])
                storage_cookies.append(sorted(pair.strip() for header in cookies for pair in header.split(';')))
                if not cookies:
                    self.send_header('Set-Cookie', f'server={len(storage_cookies)}; Path=/; HttpOnly; Max-Age=3600')
                script = Path('tests/ios_webkit_storage.js').read_text()
            else:
                script = Path('tests/ios_webkit_permissions.js').read_text()
            body = f'<!doctype html><title>{self.path}</title><script>{script}</script>'.encode()
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        if self.path == '/slow':
            (work / 'received').touch()
            if not release.wait(8):
                return
            try:
                self.send_error(503, 'Replaced')
            except (BrokenPipeError, ConnectionResetError):
                pass  # WebKit already closed the connection.
            retired.set()
            return
        if self.path == '/fresh':
            release.set()
        if self.path in ('/one', '/two', '/branch', '/article'):
            self.send_response(200)
            self.send_header('Content-Type', 'text/html; charset=utf-8')
            self.send_header('Cache-Control', 'private, max-age=120')
            body = f"""<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
                <title>{self.path}</title><body style="height:5000px"><form><input id="draft" name="draft"></form>
                <script>addEventListener('pageshow', e => window.restored = e.persisted);
                addEventListener('onscrollend' in window ? 'scrollend' : 'scroll', () => window.settled = scrollY)</script>""".encode()
            if self.path == '/article':
                sections = ''.join(f'<section id="p{i}">Section {i}</section>' for i in range(30))
                body = f"""<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
                    <title>/article</title><style>body {{margin:0}}section {{padding-top:18%;height:120px}}</style>
                    <script>addEventListener('pageshow',e=>window.restored=e.persisted);
                    addEventListener('onscrollend' in window ? 'scrollend' : 'scroll',()=>window.settled=scrollY)</script>{sections}""".encode()
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        if self.path in redirects:
            status, location = redirects[self.path]
            self.send_response(status)
            self.send_header('Location', location)
            body = b''
        else:
            self.send_response(200)
            if self.path == '/attachment':
                self.send_header('Content-Disposition', 'Attachment; filename="fixture.html"')
            if self.path == '/inline':
                self.send_header('Content-Disposition', 'inline; filename="attachment.html"')
            self.send_header('X-Content-Type-Options', 'nosniff')
            if self.path == '/binary':
                self.send_header('Content-Type', 'application/x-myphp-fixture')
                body = b'\x00\x01\x02\x03'
            else:
                self.send_header('Content-Type', 'text/html; charset=utf-8')
                body = b'<!doctype html><title>Fixture</title>'
        self.send_header('Cache-Control', 'no-store')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)


with ThreadingHTTPServer(('127.0.0.1', 0), Handler) as origin, ThreadingHTTPServer(('127.0.0.1', 0), Handler) as other:
    a, b = origin.server_port, other.server_port
    redirects = {
        '/local-script': (302, '/script'),
        '/away-script': (302, '/away-hop'),
        '/away-hop': (307, f'http://127.0.0.1:{b}/script'),
        '/start': (302, '/hop'),
        '/hop': (307, '/final'),
        '/cross': (302, '/turn'),
        '/turn': (307, f'http://127.0.0.1:{b}/other'),
        '/return': (302, f'http://127.0.0.1:{a}/old'),
        '/veto': (302, '/vetoed'),
        '/away-veto': (302, f'http://127.0.0.1:{b}/vetoed'),
        '/download': (302, '/attachment'),
        '/pending': (302, '/retired'),
        '/next': (302, '/winner'),
    }
    for server in (origin, other):
        threading.Thread(target=server.serve_forever, daemon=True).start()

    # Compile a separate probe, not the launcher. Replace only the transport
    # predicate, never authentication callbacks, redirects or origin checks.
    launcher = Path('src/Platform/iOS/launcher')
    (work / 'WebContinuation.h').symlink_to((launcher / 'WebContinuation.h').resolve())
    (work / 'WebCheckpoint.h').symlink_to((launcher / 'WebCheckpoint.h').resolve())
    (work / 'WebDownload.h').symlink_to((launcher / 'WebDownload.h').resolve())
    (work / 'WebUpload.h').symlink_to((launcher / 'WebUpload.h').resolve())
    (work / 'WebIcon.h').symlink_to((launcher / 'WebIcon.h').resolve())
    (work / 'WebSwipe.h').symlink_to((launcher / 'WebSwipe.h').resolve())
    (work / 'WebFind.h').symlink_to((launcher / 'WebFind.h').resolve())
    source = (launcher / 'WebNavigation.h').read_text()
    scheme = '[url.scheme.lowercaseString isEqualToString:@"https"]'
    if source.count(scheme) != 1:
        sys.exit('review the test-only transport adapter')
    loopback = ('[url.scheme isEqualToString:@"http"] && (([url.host isEqualToString:@"127.0.0.1"]'
                f' && (url.port.intValue == {a} || url.port.intValue == {b}))'
                f' || ([url.host isEqualToString:@"localhost"] && url.port.intValue == {b}))')
    # The 26 harness exercises the navigation lifecycle in isolation.
    # Bypass the capability gate only for the two exact loopback origins
    # above. Do not compile this adapter into the launcher or Embed host.
    legacy = sys.argv[3] == '--ios26'
    if legacy:
        del sys.argv[3]

    # Exercise the actual scriptless gate before the independent scripted
    # lifecycle stress tests. Only the transport predicate changes here.
    (work / 'LoopbackNavigation.h').write_text(source.replace(scheme, loopback))
    subprocess.run([*sys.argv[3:], '-I', work, 'tests/ios_webkit_account.m', '-o', work / 'account'], check=True)
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'account', str(a), str(b)], check=True, timeout=35)
    flows = []
    for flow in ('wrong', 'denied', 'approved'):
        flows += [(a, '/begin/' + flow), (b, '/authorize/' + flow), (a, '/callback')]
        flows += [(a, '/account', flow == 'approved')] * 2
    flows += [(a, '/account', False), (a, '/sign-out', True), (a, '/account', False), (a, '/account', False)]
    for flow in ('off', 'replay', 'third', 'consent'):
        flows += [(a, '/form/' + flow), (b, '/consent/' + flow), (b, '/sign-in', flow)]
        allowed = not legacy and flow == 'consent'
        if allowed:
            flows += [(a, '/callback'), (a, '/account', True)]
        flows.append((a, '/account', allowed))
    if not legacy:
        flows += [(a, '/sign-out', True), (a, '/account', False)]
    for limit in (1, 2, 3):
        flows += [(a, '/form/identify'), (b, '/consent/identify')]
        flows += [(b, '/sign-in', stage) for stage in ('identify', 'challenge', 'confirm')]
        allowed = not legacy and limit == 3
        if allowed:
            flows += [(a, '/callback'), (a, '/account', True)]
        flows += [(a, '/account', allowed), (a, '/account', False)]
    flows += [(a, '/frames'), (a, '/frames'), (b, '/foreign-child')]
    if requests != [(a, '/account', False), (a, '/sign-in', False), (a, '/sign-in', False), (a, '/sign-in', False),
                    (a, '/account', True), (a, '/account', True), (a, '/account', False),
                    (a, '/sign-out', True), (a, '/account', False), (a, '/account', False)] + flows:
        sys.exit(f'unexpected account requests: {requests}')
    requests.clear()
    flags = ['-DMYPHP_TEST_DOWNLOAD_DEADLINE=1'] if production_deadline else []
    subprocess.run([*sys.argv[3:], '-I', work, '-framework', 'BackgroundTasks', *flags, 'tests/ios_webkit_download.m', '-o', work / 'export'], check=True)
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'export', str(a)], check=True, timeout=115 if production_deadline else 55)
    expected = [(a, path) for path in ('/upload-form', '/export', '/export-cancel', '/export-hop',
                '/export-local', '/export-next', '/export-final', '/export-foreign', *(['/export-loop'] * 4), '/export-invalid', '/export-big', '/export-no-headers', '/export-stalled', '/export-large', '/export-continued', '/export-stream')]
    for path in ('/range-ok', '/range-change', '/range-ignored', '/range-wrong', '/range-cancel', '/range-io'):
        expected.append((a, path, None, None))
        if path == '/range-cancel':
            expected.append((a, '/export-overlap'))
        if path not in ('/range-cancel', '/range-io'):
            expected.append((a, path, 'bytes=262144-', '"v1"'))
        if path == '/range-ok':
            expected.append((a, path, 'bytes=524288-', '"v1"'))
    expected.extend((a, '/export-away' + suffix) for suffix in ('', '-hidden', '-expire', '-denied'))
    if requests != expected:
        sys.exit(f'unexpected download requests: {requests}')
    requests.clear()
    partition = str(uuid.uuid4())
    for phase in ('seed', 'resume', 'seed', 'changed', 'seed', 'tamper', 'seed', 'clear'):
        subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'export', str(a), phase, partition], check=True, timeout=35)
        expected = [] if phase == 'clear' else [(a, '/upload-form')]
        if phase not in ('clear', 'tamper'):
            expected.append((a, '/range-relaunch?secret=fixture', None if phase == 'seed' else 'bytes=262144-', None))
        if requests != expected:
            sys.exit(f'unexpected deferred requests: {phase}: {requests}')
        requests.clear()
    print('PASS: deferred suffix across processes, validator change, corrupt prefix and partition cleanup')
    print('PASS: explicit WKDownload, exact staging bytes, cleanup, cancel, redirect, MIME, size and replay refusal')
    files = work / 'upload'
    files.mkdir()
    for item in ('one', 'two'):
        (files / (item + '.txt')).write_text(item)
    (files / 'sample data.bin').write_bytes(bytes(range(256))*256)
    (files / 'link').symlink_to(files / 'one.txt')
    subprocess.run([*sys.argv[3:], '-I', work, 'tests/ios_webkit_upload.m', '-o', work / 'selection'], check=True)
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'selection', str(a), files, str(b)], check=True, timeout=35)
    if requests != [(a, '/upload-form'), (a, '/selected', b'one'), (a, '/selected', b'one'), (a, '/selected', b'two'),
                    (a, '/multipart', 1), (a, '/uploaded'), (a, '/upload-form'), (a, '/multipart', 2), (a, '/uploaded')]:
        sys.exit(f'unexpected file picker requests: {requests}')
    requests.clear()
    print('PASS: file input synthetic single/multiple bytes, three exact POSTs; no scene, extra files, directory, link, cancel and stale refusal')
    subprocess.run([*sys.argv[3:], '-I', work, 'tests/ios_webkit_icon.m', '-o', work / 'icon'], check=True)
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'icon', str(a), str(b)], check=True, timeout=25)
    if requests != [(a, '/icon-page'), (a, '/icon.png'), (a, '/icon-redirect'), (a, '/oversize')] or icon_headers != [(None, None)] * 3:
        sys.exit('unexpected icon requests or identifying headers')
    print('PASS: 32px icon, no cookie/referrer, cross-origin, redirect, oversized and SVG refusal')
    requests.clear()
    subprocess.run([*sys.argv[3:], '-I', work, 'tests/ios_webkit_history.m', '-o', work / 'static-history'], check=True)
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'static-history', str(a), str(b), 'static'],
                   check=True, timeout=25)
    if requests != [(a, '/one'), (b, '/two'), (b, '/two')]:
        sys.exit(f'unexpected static history requests: {requests}')
    print('PASS: scriptless native Back/Forward, veto and reload; three requests')
    requests.clear()
    if legacy:
        gate = 'if (!html && !web_isolated_urls_available() && !(web_ios26() && self.scriptless))'
        if source.count(gate) != 1:
            sys.exit('review the test-only capability adapter')
        source = source.replace(gate, 'if (!html && !web_ios26())')
        source = source.replace('supported = web_ios26() && self.scriptless;', 'supported = web_ios26();')
    policy = work / 'policy-store'
    policy.mkdir()
    subprocess.run([*sys.argv[3:], 'tests/ios_webkit_policy.m', '-o', work / 'policy'], check=True)
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'policy', str(a), policy], check=True, timeout=35)
    controls = [(a, '/policy-plain'), (a, '/policy-server')]
    if requests not in (controls, controls + [(a, '/policy-rule')]):
        sys.exit(f'unexpected policy probe requests: {requests}')
    requests.clear()
    subprocess.run([*sys.argv[3:], 'tests/ios_webkit_scriptless.m', '-o', work / 'static'], check=True)
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'static', str(a)], check=True, timeout=25)
    if requests != [(a, '/static'), (a, '/child')] * 2:
        sys.exit('expected the same main and child documents with and without content scripts')
    requests.clear()
    (work / 'LoopbackNavigation.h').write_text(source.replace(scheme, loopback))
    subprocess.run([*sys.argv[3:], '-I', work, 'tests/ios_webkit_http.m', '-o', work / 'http'], check=True)
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'http', str(a), str(b), work / 'received'], check=True, timeout=40)
    expected = [(a, '/start'), (a, '/hop'), (a, '/final'), (a, '/cross'), (a, '/turn'),
                (b, '/return'), (a, '/veto'), (a, '/download'), (a, '/attachment'),
                (a, '/attachment'), (a, '/binary'), (a, '/inline'), (b, '/start'), (b, '/hop'), (b, '/final'),
                (a, '/pending'), (b, '/attachment'), (a, '/pending'), (b, '/next'), (b, '/winner'),
                (a, '/slow'), (b, '/fresh'), (b, '/last'), (a, '/repeat'),
                (a, '/away-veto'), (a, '/cross'), (a, '/turn'), (b, '/other'), (b, '/return'), (a, '/old')]
    if not retired.wait(1):
        sys.exit('server did not retire the slow request')
    if requests != expected:
        sys.exit(f'unexpected HTTP requests: {requests}; expected {expected}')
    print('PASS: loopback 302/307 chains, opt-in cross-origin GETs, no default or vetoed target requests, final URL and recovery')
    print('PASS: redirected and direct attachments, unsupported MIME, one failure each, inline HTML allowed')
    print('PASS: pending redirect replacement, real failure and recovery, delayed GET, rapid and identical URL loads')

    requests.clear()
    subprocess.run([*sys.argv[3:], '-I', work, 'tests/ios_webkit_history.m', '-o', work / 'history'], check=True)
    for second in (a, b):
        subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'history', str(a), str(second), 'geometry'],
                       check=True, timeout=35)
        if requests != [(a, '/one'), (second, '/article')]:
            sys.exit(f'unexpected layout requests: {requests}')
        print('PASS: same-origin' if second == a else 'PASS: cross-origin',
              'history reading center across portrait, narrow, landscape and 150% page zoom')
        requests.clear()
    for second in (a, b):
        subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'history', str(a), str(second)], check=True, timeout=30)
        # The two reloads fetch fresh documents. Back/Forward do not issue GETs
        # and the probe independently checks pageshow.persisted and the live DOM.
        if requests != [(a, '/one'), (second, '/two'), (second, '/two'), (a, '/one'), (a, '/branch')]:
            sys.exit(f'unexpected history requests: {requests}')
        label = 'same-origin' if second == a else 'cross-origin, immediate departure, manual opt-out, script denial and host veto'
        print(f'PASS: {label} history, live DOM, drafts and scroll, reload and forward branch pruning')
        requests.clear()

    subprocess.run([*sys.argv[3:], '-I', work, 'tests/ios_webkit_resources.m', '-o', work / 'resources'], check=True)
    script = Path('tests/ios_webkit_resources.js').resolve()
    marker = work / 'synthetic.txt'
    marker.write_text('synthetic')
    for document in documents:
        scenario = document[1:]
        subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'resources',
                        str(a), str(b), scenario, script, marker], check=True, timeout=20)
        expected = [(a, document)]
        sockets = []
        if scenario in ('control', 'baseline'):
            expected.append((a, '/frame'))
            for port in (a, b):
                expected.extend((port, path) for path in ('/image', '/script', '/fetch', '/xhr', '/socket'))
                sockets.append((port, 'websocket'))
        if scenario == 'selective':
            expected.extend((a, path) for path in ('/frame', '/image', '/script', '/fetch', '/xhr'))
        if scenario in ('baseline', 'selective'):
            # Two warm loads and a later re-allow should still cost one GET.
            expected.extend((a, path) for path in ('/local-script', '/script', '/away-script', '/away-hop', '/warm.js'))
            if scenario == 'baseline':
                expected.append((b, '/script'))
        if sorted(requests) != sorted(expected) or sorted(upgrades) != sorted(sockets):
            sys.exit(f'unexpected {scenario} receipts: {requests}, {upgrades}')
        print(f'PASS: {scenario}: {len(requests)} GETs including {len(upgrades)} WebSocket upgrade requests')
        requests.clear()
        upgrades.clear()
    # Keep the port identical: only the URL host differs. Either family is
    # valid for localhost. Never probe an existing service or a LAN address.
    addresses = {entry[4][0] for entry in socket.getaddrinfo('localhost', a, type=socket.SOCK_STREAM)}
    if not addresses or not addresses <= {'127.0.0.1', '::1'}:
        sys.exit('localhost must resolve only to loopback')
    with IPv6Server(('::1', a), Handler) as v6:
        threading.Thread(target=v6.serve_forever, daemon=True).start()
        try:
            subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'resources', str(a), str(b),
                            'hosts', Path('tests/ios_webkit_hosts.js').resolve(), marker], check=True, timeout=20)
        finally:
            v6.shutdown()
    expected = []
    for label, host in [('v4', '127.0.0.1'), ('v6', '[::1]'), ('name', 'localhost')]:
        for phase in ('all', label):
            expected.append(('/authority.js?' + phase, f'{host}:{a}'))
    if sorted((path, host) for path, host, _ in host_requests) != sorted(expected) or requests or upgrades:
        sys.exit(f'unexpected loopback receipts: {host_requests}, {requests}, {upgrades}')
    literals = {f'127.0.0.1:{a}': '127.0.0.1', f'[::1]:{a}': '::1'}
    for _, host, address in host_requests:
        if host in literals and address != literals[host]:
            sys.exit('wrong loopback listener for literal IP')
    print('PASS: exact URL hosts on one port: 3 control GETs, 1 per exception, 0 offline (IPv4, IPv6, localhost)')
    # Without usage strings the CLI has no getUserMedia API. Embed them in
    # this one test executable, not the launcher, and never authorize capture.
    info = work / 'permissions.plist'
    info.write_bytes(plistlib.dumps({
        'CFBundleIdentifier': 'test.local.webkit-delegate-check',
        'NSCameraUsageDescription': 'Simulator denial test only. Do not allow.',
        'NSMicrophoneUsageDescription': 'Simulator denial test only. Do not allow.',
    }))
    subprocess.run([*sys.argv[3:], '-I', work, 'tests/ios_webkit_permissions.m',
                    f'-Wl,-sectcreate,__TEXT,__info_plist,{info}', '-o', work / 'permissions'], check=True)
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'permissions', str(a),
                    Path('tests/ios_webkit_permissions.js').resolve(), str(b)], check=True, timeout=25)
    if requests != [(a, '/permissions')] + ([] if legacy else [(a, '/popup')]):
        sys.exit('unexpected request from permission fixture')
    requests.clear()
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work / 'history', str(a), str(a), 'storage'],
                   check=True, timeout=35)
    expected_cookies = [[], [], ['client=A', 'server=1'], ['client=B', 'server=2'], [],
                        ['client=C', 'server=5'], ['client=B', 'server=2'], [], ['client=D', 'server=8']]
    if requests != [(a, '/storage')] * len(expected_cookies) or storage_cookies != expected_cookies:
        sys.exit('unexpected storage requests or cookie isolation failure')
    print('PASS: nine storage GETs, HttpOnly and script cookies, local/session storage, IndexedDB, cache isolation and release')
    requests.clear()
