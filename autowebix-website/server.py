#!/usr/bin/env python3
"""AutoWebix local preview server — mimics the site's .htaccess on Apache.

Usage: python3 server.py [port]   (default 8321, serves autowebix-complete/)
Rules implemented (same as .htaccess):
  - /                -> index.html
  - /about           -> about.html (extensionless)
  - /foo.html        -> 301 to /foo
  - /service-details.html -> 301 /services, /blog-details.html -> 301 /blog,
    /portfolio-details.html -> 301 /portfolio-nexa-store
  - /cloud-solutions, /cybersecurity, /data-analytics, /software-development
    (with or without .html) -> 301 /services
"""
import os
import sys
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, unquote

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'autowebix-complete')
PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 8321

LEGACY_301 = {
    '/service-details': '/services',
    '/blog-details': '/blog',
    '/portfolio-details': '/portfolio-nexa-store',
    '/cloud-solutions': '/services',
    '/cybersecurity': '/services',
    '/data-analytics': '/services',
    '/software-development': '/services',
}


class Handler(SimpleHTTPRequestHandler):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, directory=ROOT, **kwargs)

    def log_message(self, fmt, *args):
        sys.stderr.write('[preview] %s\n' % (fmt % args))

    def do_GET(self):
        p = urlparse(self.path)
        path = unquote(p.path)
        if path == '/':
            self.path = '/index.html'
            return super().do_GET()
        # .html -> clean 301
        if path.endswith('.html'):
            slug = path[:-5]
            target = LEGACY_301.get(slug, slug)
            self.send_response(301)
            self.send_header('Location', target)
            self.end_headers()
            return
        if path in LEGACY_301:
            self.send_response(301)
            self.send_header('Location', LEGACY_301[path])
            self.end_headers()
            return
        # extensionless: /about -> about.html
        if '.' not in os.path.basename(path):
            cand = os.path.join(ROOT, path.lstrip('/') + '.html')
            if os.path.isfile(cand):
                self.path = path + '.html'
                return super().do_GET()
        return super().do_GET()

    def end_headers(self):
        self.send_header('Cache-Control', 'no-store')
        super().end_headers()


if __name__ == '__main__':
    srv = ThreadingHTTPServer(('127.0.0.1', PORT), Handler)
    print(f'AutoWebix preview at http://127.0.0.1:{PORT}/  (root: {ROOT})')
    print('Press Ctrl+C to stop.')
    srv.serve_forever()
