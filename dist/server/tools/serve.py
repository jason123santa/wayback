#!/usr/bin/env python3
import os, sys, json, subprocess, tempfile, re, mimetypes, urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ROOT = os.environ.get('WB14_ROOT', os.getcwd())
WWW = os.path.join(ROOT, 'www')
DATA = os.path.join(ROOT, 'data')
PHP = os.environ.get('WB14_PHP', 'php')
PHP_INI = os.environ.get('WB14_PHP_INI', os.path.join(DATA, 'php.ini'))
RUNNER = os.path.join(ROOT, 'server', 'tools', 'script_runner.php')
if not os.path.isfile(RUNNER):
    RUNNER = os.path.join(DATA, 'script_runner.php')
PORT = int(os.environ.get('WB14_PORT', '80'))
HOST = os.environ.get('WB14_HOST', '0.0.0.0')

RULES = [
    (re.compile(r'^/Setting/QuietGet/([A-Za-z0-9_]+)/?$', re.I), '/Setting/QuietGet/{0}/index.php'),
    (re.compile(r'^/Mobile/(Login|Home|Games|Logout)/?$', re.I), '/Mobile/{0}.aspx'),
    (re.compile(r'^/mobile/(.*)$', re.I), '/Mobile/{0}'),
    (re.compile(r'^/games/list/?$', re.I), '/games/list.php'),
    (re.compile(r'^/mobileapi/check-app-version/?$', re.I), '/mobileapi/check-app-version.php'),
    (re.compile(r'^/mobileapi/logout/?$', re.I), '/mobileapi/logout.php'),
    (re.compile(r'^/mobileapi/login/?$', re.I), '/mobileapi/login.php'),
    (re.compile(r'^/mobileapi/userinfo/?$', re.I), '/mobileapi/userinfo.php'),
    (re.compile(r'^/mobileapi/signup/?$', re.I), '/mobileapi/signup.php'),
    (re.compile(r'^/IDE/thumbnails/([0-9]+)\.png$', re.I), '/IDE/thumbnail.php?id={0}'),
    (re.compile(r'^/persistence/(getV2|set|increment|getSortedValues)/?$', re.I), '/persistence/index.php'),
    (re.compile(r'^/v1/settings/application/?$', re.I), '/v1/settings/application.php'),
    (re.compile(r'^/v1\.1/avatar-fetch/?$', re.I), '/v1.1/avatar-fetch/index.php'),
    (re.compile(r'^/asset-thumbnail/json/?$', re.I), '/asset-thumbnail/json.php'),
    (re.compile(r'^/asset-thumbnail/image/?$', re.I), '/asset-thumbnail/image.php'),
    (re.compile(r'^/marketplace/productinfo/?$', re.I), '/marketplace/productinfo.php'),
    (re.compile(r'^/Thumbs/([A-Za-z0-9_]+)\.ashx$', re.I), '/Thumbs/thumb.php'),
]

def resolve_path(doc, uri_path):
    # exact
    full = os.path.realpath(os.path.join(doc, uri_path.lstrip('/')))
    if full.startswith(os.path.realpath(doc)) and os.path.isfile(full):
        return full
    # case-insensitive walk
    parts = [p for p in uri_path.strip('/').split('/') if p]
    cur = os.path.realpath(doc)
    for part in parts:
        if part in ('', '.', '..'):
            return None
        exact = os.path.join(cur, part)
        if os.path.exists(exact):
            cur = exact
            continue
        found = False
        try:
            entries = os.listdir(cur)
        except Exception:
            return None
        lower = part.lower()
        for e in entries:
            if e.lower() == lower:
                cur = os.path.join(cur, e)
                found = True
                break
        if not found:
            return None
    real = os.path.realpath(cur)
    if real.startswith(os.path.realpath(doc)) and os.path.isfile(real):
        return real
    return None

def is_script(path):
    ext = os.path.splitext(path)[1].lower()
    return ext in ('.php', '.ashx', '.aspx')

def guess_type(path, body=None):
    ext = os.path.splitext(path)[1].lower()
    if ext in ('.php', '.ashx', '.aspx'):
        # guess from body
        if body:
            b = body[:256].lstrip()
            if b.startswith(b'{') or b.startswith(b'['):
                return 'application/json'
            if b.startswith(b'--rbxsig') or b.startswith(b'\r\n--rbxsig') or b.startswith(b'--rbxassetid'):
                return 'text/plain'
            if b.startswith(b'<roblox') or b.startswith(b'<html') or b.startswith(b'<!DOCTYPE') or b.startswith(b'<'):
                if b.lower().startswith(b'<roblox'):
                    return 'application/xml'
                return 'text/html; charset=UTF-8'
        return 'text/html; charset=UTF-8'
    mt, _ = mimetypes.guess_type(path)
    return mt or 'application/octet-stream'

class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.0'

    def log_message(self, fmt, *args):
        # keep quiet
        return

    def do_GET(self): self.handle_request()
    def do_POST(self): self.handle_request()
    def do_HEAD(self): self.handle_request(head=True)
    def do_PUT(self): self.handle_request()
    def do_DELETE(self): self.handle_request()
    def do_OPTIONS(self): self.handle_request()

    def handle_request(self, head=False):
        try:
            self._handle(head=head)
        except Exception as e:
            try:
                msg = str(e).encode('utf-8', errors='ignore')
                self.send_response(500)
                self.send_header('Content-Type', 'text/plain')
                self.send_header('Content-Length', str(len(msg)))
                self.end_headers()
                if not head: self.wfile.write(msg)
            except Exception:
                pass

    def _handle(self, head=False):
        parsed = urllib.parse.urlsplit(self.path)
        uri = parsed.path or '/'
        qs = parsed.query or ''

        # rewrite rules
        target = None
        target_qs = qs
        for pat, repl in RULES:
            m = pat.match(uri)
            if m:
                dest = repl
                for i, g in enumerate(m.groups(), 1):
                    dest = dest.replace('{' + str(i-1) + '}', g)
                if '?' in dest:
                    pth, extra = dest.split('?', 1)
                    target = pth
                    target_qs = (qs + '&' + extra) if qs else extra
                else:
                    target = dest
                break

        script_path = None
        script_name = None
        if target is not None:
            script_path = resolve_path(WWW, target)
            script_name = target
            if script_path is None:
                # try as-is
                cand = os.path.realpath(os.path.join(WWW, target.lstrip('/')))
                if os.path.isfile(cand):
                    script_path = cand
        else:
            full = resolve_path(WWW, uri)
            if full:
                if is_script(full):
                    script_path = full
                    script_name = uri
                else:
                    return self.serve_static(full, head=head)
            else:
                # try candidates
                for cand_uri in [uri, uri + '.php', uri.rstrip('/') + '/index.php']:
                    f = resolve_path(WWW, cand_uri)
                    if f and is_script(f):
                        script_path = f
                        script_name = cand_uri
                        break
                if script_path is None:
                    # 404
                    body = b'Not Found'
                    self.send_response(404)
                    self.send_header('Content-Type', 'text/plain')
                    self.send_header('Content-Length', str(len(body)))
                    self.end_headers()
                    if not head: self.wfile.write(body)
                    return

        if not script_path or not is_script(script_path):
            body = b'Not Found'
            self.send_response(404)
            self.send_header('Content-Type', 'text/plain')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            if not head: self.wfile.write(body)
            return

        # read body
        length = int(self.headers.get('Content-Length') or 0)
        raw = self.rfile.read(length) if length > 0 else b''

        # build context for runner
        get_params = dict(urllib.parse.parse_qsl(target_qs, keep_blank_values=True))
        post_params = {}
        ct = self.headers.get('Content-Type', '')
        if raw and 'application/x-www-form-urlencoded' in ct:
            post_params = dict(urllib.parse.parse_qsl(raw.decode('utf-8', errors='ignore'), keep_blank_values=True))

        server_vars = {
            'REQUEST_METHOD': self.command,
            'REQUEST_URI': self.path,
            'QUERY_STRING': target_qs,
            'SCRIPT_FILENAME': script_path,
            'SCRIPT_NAME': script_name,
            'PHP_SELF': script_name,
            'DOCUMENT_ROOT': os.path.realpath(WWW),
            'REMOTE_ADDR': self.client_address[0] if self.client_address else '127.0.0.1',
            'SERVER_NAME': self.headers.get('Host', '127.0.0.1').split(':')[0],
            'SERVER_PORT': str(PORT),
            'HTTP_HOST': self.headers.get('Host', ''),
            'CONTENT_TYPE': ct,
            'CONTENT_LENGTH': str(length) if length else '',
        }
        # pass through HTTP_ headers
        for k, v in self.headers.items():
            hk = 'HTTP_' + k.upper().replace('-', '_')
            if hk not in server_vars:
                server_vars[hk] = v

        ctx = {
            'get': get_params,
            'post': post_params,
            'cookie': {},
            'server': server_vars,
            'raw': raw.decode('latin1'),
        }

        tmpdir = os.path.join(DATA, 'tmp')
        os.makedirs(tmpdir, exist_ok=True)
        fd, ctx_path = tempfile.mkstemp(prefix='ctx-', suffix='.json', dir=tmpdir)
        os.close(fd)
        body_path = ctx_path + '.out'
        with open(ctx_path, 'w', encoding='utf-8') as f:
            json.dump(ctx, f)

        try:
            cmd = [PHP, '-c', PHP_INI, RUNNER, script_path, ctx_path, body_path]
            print('[wb] run', script_name, file=sys.stderr, flush=True)
            proc = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=120)
            out = proc.stdout.decode('utf-8', errors='ignore').strip()
            res = None
            try:
                res = json.loads(out)
            except Exception:
                res = None
            print('[wb] runner done', script_name, 'out=', out[:100], file=sys.stderr, flush=True)

            status = 200
            bf = body_path
            if isinstance(res, dict):
                status = int(res.get('s') or 200)
                bf = res.get('f') or body_path
            if not bf or not os.path.isfile(bf):
                bf = body_path if os.path.isfile(body_path) else None

            body_len = os.path.getsize(bf) if bf and os.path.isfile(bf) else 0
            # sniff content type from first bytes
            sniff = b''
            if bf and os.path.isfile(bf) and body_len > 0:
                with open(bf, 'rb') as f:
                    sniff = f.read(256)
            ctype = guess_type(script_path, sniff)
            if script_name.lower().startswith('/asset'):
                if sniff[:1] in (b'<', b'{', b'[') or sniff.startswith(b'--'):
                    ctype = guess_type(script_path, sniff)
                else:
                    ctype = 'application/octet-stream'
            if script_name.lower().startswith('/data/'):
                ctype = 'application/octet-stream'

            print('[wb] send', status, ctype, body_len, file=sys.stderr, flush=True)
            reason = 'OK' if status == 200 else 'Response'
            hdr = ('HTTP/1.0 %d %s\r\n' % (status, reason)).encode('utf-8')
            hdr += ('Content-Type: %s\r\n' % ctype).encode('utf-8')
            hdr += ('Content-Length: %d\r\n' % body_len).encode('utf-8')
            hdr += b'Cache-Control: no-store\r\n'
            hdr += b'Connection: close\r\n'
            hdr += b'\r\n'
            self.connection.sendall(hdr)
            if not head and bf and os.path.isfile(bf):
                with open(bf, 'rb') as f:
                    while True:
                        chunk = f.read(65536)
                        if not chunk: break
                        self.connection.sendall(chunk)
            print('[wb] sent', script_name, file=sys.stderr, flush=True)
        finally:
            try: os.unlink(ctx_path)
            except Exception: pass
            try: os.unlink(body_path)
            except Exception: pass

    def serve_static(self, path, head=False):
        try:
            with open(path, 'rb') as f:
                data = f.read()
        except Exception:
            body = b'Not Found'
            self.send_response(404)
            self.send_header('Content-Type', 'text/plain')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            if not head: self.wfile.write(body)
            return
        ctype = mimetypes.guess_type(path)[0] or 'application/octet-stream'
        self.send_response(200)
        self.send_header('Content-Type', ctype)
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        if not head:
            self.wfile.write(data)

if __name__ == '__main__':
    print('[WayBack] Web server listening on http://' + HOST + ':' + str(PORT))
    print('[WayBack] www=' + WWW)
    sys.stdout.flush()
    server = ThreadingHTTPServer((HOST, PORT), Handler)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
