#!/usr/bin/env python3
"""Upload the website to Rumahweb over FTP (replaces SamKirkland/FTP-Deploy-Action).

- Uploads only files that changed since the last deploy (sha256 list kept in
  .deploy-state.json on the server). The first run uploads everything once.
- Only touches files tracked in this repo. Files that exist only on the server
  (keikoarts-config.php, chat-data/, .htaccess, old WordPress files, ...) are
  never read, overwritten or deleted.
- A file is deleted on the server only if a previous run of this script
  uploaded it and it has since been removed from the repo.
- Every file upload retries with a fresh connection, so one slow moment on the
  shared host does not fail the whole deploy.
Env: FTP_SERVER, FTP_USERNAME, FTP_PASSWORD, FTP_DIR (default public_html/).
"""
import ftplib, hashlib, io, json, os, posixpath, ssl, subprocess, sys, time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ftps   # noqa: E402  checked FTPS connection (tools/ftps.py)
from ftp_file import missing   # noqa: E402  a 550 that says the file is not there

STATE = '.deploy-state.json'
EXCLUDE_PREFIX = ('.github/', 'docs/', 'tools/')
EXCLUDE_FILES = {'README.md', 'CLAUDE.md', '.gitignore', '.gitattributes'}

HOST = os.environ['FTP_SERVER']
USER = os.environ['FTP_USERNAME']
PWD = os.environ['FTP_PASSWORD']
ROOT = (os.environ.get('FTP_DIR') or 'public_html/').strip()
PORT = int(os.environ.get('FTP_PORT') or 21)


def tracked_files():
    out = subprocess.run(['git', 'ls-files', '-z'], capture_output=True, check=True).stdout
    files = [f.decode() for f in out.split(b'\0') if f]
    return sorted(f for f in files
                  if not f.startswith(EXCLUDE_PREFIX) and f not in EXCLUDE_FILES
                  and not posixpath.basename(f).startswith('.git') and os.path.isfile(f))


# Upload order (28 Dec 2026): files that other PHP files include go first, then the other server files (endpoints,
# data, images), then assets/ (app.js, site.css), pages last. So while a deploy runs (or after one that stopped half
# way) no endpoint calls a function its include does not have yet, a new app.js never calls a server feature that is
# not uploaded yet, and no page asks for a script version that is not on the server yet.
# Include files may only ADD functions: renaming or moving one breaks the old endpoints until they are uploaded too.
INCLUDES_FIRST = ('real-ip.php', 'mail-budget.php', 'chat-bot.php', 'order-pdf.php')


def upload_order(f):
    if f in INCLUDES_FIRST or f.startswith('lib/'):
        return (0, f)
    if f.endswith('.html'):
        return (3, f)
    if f.startswith('assets/'):
        return (2, f)
    return (1, f)


def sha(path):
    h = hashlib.sha256()
    with open(path, 'rb') as fh:
        for chunk in iter(lambda: fh.read(1 << 20), b''):
            h.update(chunk)
    return h.hexdigest()


class Conn:
    def __init__(self):
        self.ftp = None
        self.made = set()

    said = False

    def get(self):
        # Security audit 11 + 23 + 28 Dec 2026 (LAIN-04): always encrypted FTP (FTPS) with a fully checked certificate
        # (tools/ftps.py), never plain FTP and never an unchecked certificate, so the password cannot be read or caught on the way.
        if self.ftp is None:
            f = ftps.connect(HOST, USER, PWD, PORT)
            f.cwd(ROOT)
            f.nlst()   # checks that the encrypted data connection works too
            if not Conn.said:
                print(f'FTP: encrypted (FTPS), certificate checked for {ftps.TLS_NAME}', flush=True)
                Conn.said = True
            self.ftp = f
        return self.ftp

    def drop(self):
        try:
            if self.ftp: self.ftp.close()
        except Exception:
            pass
        self.ftp = None

    def do(self, what, fn, tries=4):
        for i in range(tries):
            try:
                return fn(self.get())
            except ftplib.error_perm:
                raise
            except ssl.SSLCertVerificationError as e:   # a wrong certificate does not get better by retrying
                raise RuntimeError(f'certificate check failed for {ftps.TLS_NAME} ({e.verify_message}). If the hosting moved the account, '
                                   'run ftp-cert-check.yml and set the FTP_TLS_NAME secret to the name it shows.') from None
            except Exception as e:
                self.drop()
                if i == tries - 1:
                    raise
                wait = 10 * (i + 1)
                print(f'  retry {what} in {wait}s ({type(e).__name__}: {str(e)[:80]})', flush=True)
                time.sleep(wait)

    def mkdirs(self, d):
        parts = [p for p in d.split('/') if p]
        for i in range(1, len(parts) + 1):
            sub = '/'.join(parts[:i])
            if sub in self.made:
                continue
            def mk(f, sub=sub):
                try:
                    f.mkd(sub)
                except ftplib.error_perm:
                    pass  # already exists
            self.do('mkdir ' + sub, mk)
            self.made.add(sub)


def main():
    files = tracked_files()
    local = {f: sha(f) for f in files}
    c = Conn()

    buf = io.BytesIO()
    try:
        c.do('read state', lambda f: f.retrbinary('RETR ' + STATE, buf.write))
        old = json.loads(buf.getvalue() or b'{}').get('files', {})
    except ftplib.error_perm as e:
        if not str(e).startswith('550'):
            raise  # e.g. 530 wrong login: stop instead of re-uploading everything
        old = {}
    except ValueError:
        old = {}
    print(f'{len(files)} files in repo, {len(old)} in last deploy state', flush=True)

    changed = sorted((f for f in files if old.get(f) != local[f]), key=upload_order)
    removed = [f for f in old if f not in local]
    print(f'{len(changed)} to upload, {len(removed)} to delete', flush=True)

    t0 = time.time()
    for n, f in enumerate(changed, 1):
        d = posixpath.dirname(f)
        if d:
            c.mkdirs(d)
        def up(ftp, f=f):
            with open(f, 'rb') as fh:
                ftp.storbinary('STOR ' + f, fh)
        c.do('upload ' + f, up)
        print(f'  [{n}/{len(changed)}] {f} ({os.path.getsize(f) // 1024} KB)', flush=True)

    kept = {}   # deletions the server refused: kept in the state so the next deploy tries again instead of forgetting them
    for f in removed:
        try:
            c.do('delete ' + f, lambda ftp, f=f: ftp.delete(f))
            print('  deleted ' + f, flush=True)
        except ftplib.error_perm as e:
            if missing(e):
                print(f'  (already gone: {f})', flush=True)
            else:
                kept[f] = old[f]
                print(f'::warning::could not delete {f} on the server ({str(e)[:60]}); the next deploy tries again', flush=True)

    if changed or removed or not old:
        state = json.dumps({'note': 'written by tools/ftp_deploy.py', 'commit': os.environ.get('GITHUB_SHA', ''),
                            'time': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()), 'files': {**kept, **local}},
                           indent=0, sort_keys=True).encode()
        c.do('write state', lambda ftp: ftp.storbinary('STOR ' + STATE, io.BytesIO(state)))
    c.drop()
    print(f'Done in {time.time() - t0:.0f}s', flush=True)


if __name__ == '__main__':
    try:
        main()
    except Exception as e:
        print(f'::error::FTP deploy failed: {type(e).__name__}: {str(e)[:200]}', flush=True)
        sys.exit(1)
