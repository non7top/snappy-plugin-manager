# Stands in for api.github.com, so a test run costs nothing of GitHub's 60 requests an hour.
# Release downloads and Sigstore stay real.
import http.server
import json
import pathlib
import ssl
import subprocess

OWNER = 'non7top'
DOWNLOADS = f'https://github.com/{OWNER}/snappymail-cache-browser/releases/download/v0.3.0/'
REPOS = {
    'snappymail-cache-browser': (
        "SnappyMail plugin that caches messages and message lists in the browser's local storage",
        [{'tag_name': 'v0.3.0', 'draft': False, 'prerelease': False, 'assets': [
            {'name': name, 'browser_download_url': DOWNLOADS + name}
            for name in ('cache-browser-0.3.0.tgz', 'cache-browser-0.3.0.tgz.cosign.bundle')
        ]}],
    ),
    'snappymail-yandex-smartcaptcha': ('SnappyMail plugin that requires Yandex SmartCaptcha to log in', []),
}
ANSWERS = {f'/repos/{OWNER}/echo/releases?per_page=50': []}
for repo, (description, releases) in REPOS.items():
    ANSWERS[f'/repos/{OWNER}/{repo}'] = {'full_name': f'{OWNER}/{repo}', 'description': description}
    ANSWERS[f'/repos/{OWNER}/{repo}/releases?per_page=50'] = releases


class Handler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        sent = self.headers.get('Authorization', '')
        print(f'authorization=[{sent}] {self.path}', flush=True)
        answer = ANSWERS.get(self.path)
        status, headers = (404 if answer is None else 200), {}
        if sent == 'Bearer ghp_bad':
            status, answer = 401, {'message': 'Bad credentials'}
        elif self.path == '/rate_limit':
            limit = 5000 if sent else 60
            status, answer = 200, {'resources': {'core': {'limit': limit, 'remaining': limit - 1, 'reset': 45240}}}
        # "echo" describes itself with what it was sent, "limited" has used up its requests
        elif self.path == f'/repos/{OWNER}/echo':
            status, answer = 200, {'full_name': f'{OWNER}/echo', 'description': sent}
        elif self.path == f'/repos/{OWNER}/limited':
            status, headers = 403, {'X-RateLimit-Remaining': '0', 'X-RateLimit-Reset': '45240'}
        body = json.dumps(answer).encode()
        self.send_response(status)
        for name, value in headers.items():
            self.send_header(name, value)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)


def openssl(*args):
    subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', *args],
                   check=True, capture_output=True)


openssl('-subj', '/CN=test CA', '-keyout', '/tmp/ca.key', '-out', '/tmp/ca.crt')
openssl('-subj', '/CN=api.github.com', '-addext', 'subjectAltName=DNS:api.github.com',
        '-addext', 'basicConstraints=CA:FALSE', '-CA', '/tmp/ca.crt', '-CAkey', '/tmp/ca.key',
        '-keyout', '/tmp/api.key', '-out', '/tmp/api.crt')

server = http.server.ThreadingHTTPServer(('0.0.0.0', 443), Handler)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain('/tmp/api.crt', '/tmp/api.key')
server.socket = context.wrap_socket(server.socket, server_side=True)
pathlib.Path('/tls/ca.crt').write_bytes(pathlib.Path('/tmp/ca.crt').read_bytes())
server.serve_forever()
