#!/usr/bin/env python3
"""Get, put or delete one file on the hosting over checked FTPS (tools/ftps.py). Used by htaccess.yml.

Usage: ftp_file.py get REMOTE LOCAL | ftp_file.py put LOCAL REMOTE | ftp_file.py delete REMOTE
REMOTE is relative to the FTP home folder, e.g. public_html/.htaccess.
Exit 0 = done, 2 = the file is not on the server (get / delete), 1 = any other problem (nothing is printed about the login).
Env: FTP_SERVER, FTP_USERNAME, FTP_PASSWORD, FTP_PORT (optional), FTP_TLS_NAME (optional).
"""
import ftplib
import os
import posixpath
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ftps   # noqa: E402  (tools/ftps.py)


def missing(e):
    """True only for a 550 that says the file is not there; any other 550 (no permission, ...) is a real error,
    so htaccess.yml stops instead of building .htaccess from our block alone."""
    t = str(e).lower()
    return t.startswith('550') and any(w in t for w in ('no such file', 'not found', 'does not exist', "doesn't exist"))


def main(argv):
    if len(argv) < 3 or argv[1] not in ('get', 'put', 'delete') or (argv[1] != 'delete' and len(argv) < 4):
        print(__doc__)
        return 64
    op = argv[1]
    remote = argv[3] if op == 'put' else argv[2]
    folder, name = posixpath.split(remote)
    f = ftps.connect(os.environ['FTP_SERVER'], os.environ['FTP_USERNAME'], os.environ['FTP_PASSWORD'], int(os.environ.get('FTP_PORT') or 21))
    try:
        if folder:
            f.cwd(folder)
        if op == 'get':
            data = []
            try:
                f.retrbinary('RETR ' + name, data.append)
            except ftplib.error_perm as e:
                if missing(e):
                    return 2
                raise
            with open(argv[3], 'wb') as out:
                out.write(b''.join(data))
        elif op == 'put':
            with open(argv[2], 'rb') as src:
                f.storbinary('STOR ' + name, src)
        else:
            try:
                f.delete(name)
            except ftplib.error_perm as e:
                if missing(e):
                    return 2
                raise
        return 0
    finally:
        try:
            f.quit()
        except Exception:
            f.close()


if __name__ == '__main__':
    try:
        sys.exit(main(sys.argv))
    except Exception as e:
        print(f'FTP {sys.argv[1] if len(sys.argv) > 1 else ""} failed: {type(e).__name__}: {str(e)[:200]}', file=sys.stderr)
        sys.exit(1)
