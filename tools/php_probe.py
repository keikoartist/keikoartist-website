#!/usr/bin/env python3
"""Test newer PHP versions for keikoartist.com only, in a temporary folder (run by .github/workflows/php-probe.yml).

Security audit DEP-05: PHP 7.4 is end of life. cPanel's "Select PHP Version" changes every site on the hosting account,
so the version is set for this site alone with a handler line in its own .htaccess. Before that, this script finds out
which handler line works: it makes a new folder with a random name in the site folder, one subfolder per handler line
(each with its own .htaccess and a tiny test page), opens each test page once, prints what it reports and deletes the
folder again. It never changes the site's own .htaccess or any other existing file. The test page answers 404 without
this run's random key, never prints a password, path or setting value from the server, and only opens connections to
the services the site already uses (Gmail, Discord, PayPal).

Env: FTP_SERVER, FTP_USERNAME, FTP_PASSWORD, FTP_PORT (optional), FTP_TLS_NAME (optional), DIR (site folder, e.g. public_html/).
"""
import io
import json
import os
import re
import secrets
import sys
import time
import urllib.error
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ftps   # noqa: E402  checked FTPS connection (tools/ftps.py)

SITE = 'https://keikoartist.com/'
VARIANTS = {   # subfolder -> handler (None = the PHP the site uses now)
    'now': None,
    'ea83': 'application/x-httpd-ea-php83',
    'ea83ls': 'application/x-httpd-ea-php83___lsphp',
    'alt83ls': 'application/x-httpd-alt-php83___lsphp',
    'alt83': 'application/x-httpd-alt-php83',
    'ea84': 'application/x-httpd-ea-php84',
    'alt84ls': 'application/x-httpd-alt-php84___lsphp',
}

PROBE = r"""<?php
ini_set('display_errors', '0');
if (!hash_equals('%TOKEN%', (string)($_GET['t'] ?? ''))) { http_response_code(404); exit; }
header('Content-Type: application/json'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
$o = ['v' => PHP_VERSION, 'sapi' => PHP_SAPI];
foreach (['pdo_sqlite', 'curl', 'mbstring', 'gd', 'iconv', 'json', 'hash', 'openssl', 'zlib', 'fileinfo', 'zip', 'intl'] as $e) $o['ext'][$e] = extension_loaded($e);
$o['gd_webp'] = function_exists('gd_info') && !empty(gd_info()['WebP Support']);
$o['gd_jpeg'] = function_exists('gd_info') && !empty(gd_info()['JPEG Support']);
$o['finish'] = function_exists('litespeed_finish_request') ? 'litespeed' : (function_exists('fastcgi_finish_request') ? 'fastcgi' : 'none');
foreach (['display_errors', 'upload_max_filesize', 'post_max_size', 'memory_limit', 'max_execution_time', 'allow_url_fopen', 'file_uploads', 'max_file_uploads'] as $k) $o['ini'][$k] = ini_get($k);
try { $p = new PDO('sqlite::memory:'); $o['sqlite'] = $p->query('select sqlite_version()')->fetchColumn(); } catch (Throwable $e) { $o['sqlite'] = 'error ' . get_class($e); }
$d = dirname(__DIR__, 4) . '/keikoarts-data';   // same folder as the APIs use: dirname(site folder, 2)
$o['data'] = ['dir' => is_dir($d), 'writable' => is_writable($d), 'orders_readable' => is_readable($d . '/orders.sqlite'),
              'chat_readable' => is_readable($d . '/chat.sqlite'), 'settings_readable' => is_readable($d . '/settings.json')];
$o['smtp_gmail_465'] = (function () { $t = microtime(true); $s = @stream_socket_client('ssl://smtp.gmail.com:465', $e, $m, 8); $ok = (bool)$s; $g = $s ? substr((string)fgets($s, 64), 0, 3) : ''; if ($s) fclose($s); return ($ok ? 'ok ' . $g : 'fail') . ' ' . round((microtime(true) - $t) * 1000) . 'ms'; })();
$curl = function ($url, $post = null) {
  if (!function_exists('curl_init')) return 'no curl';
  $c = curl_init($url); $t = microtime(true);
  curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 8]);
  if ($post !== null) curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
  $r = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); $err = curl_errno($c); curl_close($c);
  return $code . ' ' . preg_replace('/[^A-Za-z]/', '', substr((string)$r, 0, 12)) . ($err ? ' curl error ' . $err : '') . ' ' . round((microtime(true) - $t) * 1000) . 'ms';
};
$o['paypal_ipn'] = $curl('https://ipnpb.paypal.com/cgi-bin/webscr', 'cmd=_notify-validate');
$o['discord'] = $curl('https://discord.com/api/v10/gateway');
echo json_encode($o);
"""


def handler_summary(text):
    """Only the directive, handler name and file types of each PHP handler line (setting values could hold paths)."""
    out = []
    for n, line in enumerate(text.splitlines(), 1):
        s = line.strip()
        m = re.match(r'(?i)(AddHandler|SetHandler|AddType)\s+(\S+)(.*)$', s)
        if m and ('php' in s.lower()):
            out.append(f'  line {n}: {m.group(1)} {m.group(2)}{m.group(3)}')
            continue
        m = re.match(r'(?i)(php_value|php_flag|php_admin_value|php_admin_flag)\s+(\S+)', s)
        if m:
            out.append(f'  line {n}: {m.group(1)} {m.group(2)} (value not shown)')
            continue
        if re.search(r'(?i)cpanel-generated handler|php -- (BEGIN|END)|BEGIN KeikoArts|END KeikoArts', s):
            out.append(f'  line {n}: {s[:90]}')
    return out


def get(url):
    try:
        with urllib.request.urlopen(urllib.request.Request(url, headers={'User-Agent': 'keikoarts-php-probe'}), timeout=40) as r:
            return r.status, r.read(4000).decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.read(600).decode('utf-8', 'replace')
    except Exception as e:   # timeout, connection reset
        return 0, f'{type(e).__name__}: {str(e)[:120]}'


def main():
    host, user, pwd = os.environ['FTP_SERVER'], os.environ['FTP_USERNAME'], os.environ['FTP_PASSWORD']
    port = int(os.environ.get('FTP_PORT') or 21)
    root = (os.environ.get('DIR') or 'public_html/').strip()
    f = ftps.connect(host, user, pwd, port)
    f.cwd(root)
    print(f'FTP: encrypted (FTPS), certificate checked for {ftps.TLS_NAME}', flush=True)

    buf = io.BytesIO()
    try:
        f.retrbinary('RETR .htaccess', buf.write)
        print('PHP lines in the site .htaccess (values hidden):')
        print('\n'.join(handler_summary(buf.getvalue().decode('utf-8', 'replace'))) or '  none')
    except Exception as e:
        print(f'could not read .htaccess: {str(e)[:80]}')

    base = 'phpprobe-' + secrets.token_hex(6)
    token = secrets.token_hex(16)
    made = []   # (kind, path) to delete afterwards, newest first
    results = {}
    try:
        f.mkd(base); made.append(('dir', base))
        for name, handler in VARIANTS.items():
            d = f'{base}/{name}'
            f.mkd(d); made.append(('dir', d))
            if handler:
                ht = f'<IfModule mime_module>\n  AddHandler {handler} .php\n</IfModule>\n'
                f.storbinary(f'STOR {d}/.htaccess', io.BytesIO(ht.encode())); made.append(('file', f'{d}/.htaccess'))
            f.storbinary(f'STOR {d}/p.php', io.BytesIO(PROBE.replace('%TOKEN%', token).encode())); made.append(('file', f'{d}/p.php'))
        time.sleep(3)
        for name, handler in VARIANTS.items():
            code, body = get(f'{SITE}{base}/{name}/p.php?t={token}')
            if code == 200 and body.lstrip().startswith('{'):
                try:
                    results[name] = json.loads(body)
                    r = results[name]
                    missing = [e for e in ('pdo_sqlite', 'curl', 'mbstring', 'gd', 'iconv', 'json', 'hash') if not r['ext'].get(e)]
                    print(f'\n[{name}] {handler or "(the PHP the site uses now)"}\n  PHP {r["v"]} ({r["sapi"]}), sqlite {r["sqlite"]}, finish: {r["finish"]}, '
                          f'gd webp {r["gd_webp"]}, jpeg {r["gd_jpeg"]}\n  extensions missing: {", ".join(missing) or "none"}; '
                          f'optional: ' + ', '.join(f'{k} {"yes" if v else "no"}' for k, v in r['ext'].items() if k not in ('pdo_sqlite', 'curl', 'mbstring', 'gd', 'iconv', 'json', 'hash')) +
                          f'\n  ini: ' + ', '.join(f'{k}={v}' for k, v in r['ini'].items()) +
                          f'\n  data folder: ' + ', '.join(f'{k} {v}' for k, v in r['data'].items()) +
                          f'\n  Gmail SMTP {r["smtp_gmail_465"]}; PayPal IPN check {r["paypal_ipn"]}; Discord {r["discord"]}', flush=True)
                    continue
                except (ValueError, KeyError) as e:
                    pass
            kind = 'source code returned (handler not known here)' if '<?php' in body else body[:160].replace('\n', ' ')
            print(f'\n[{name}] {handler}: HTTP {code} - {kind}', flush=True)
    finally:
        todo = list(reversed(made))
        for attempt in (1, 2):   # second round on a new connection if the first one broke (slow hosting)
            if attempt == 2:
                if not todo:
                    break
                try:
                    f.close()
                except Exception:
                    pass
                f = ftps.connect(host, user, pwd, port)
                f.cwd(root)
            left_todo = []
            for kind, path in todo:
                try:
                    f.delete(path) if kind == 'file' else f.rmd(path)
                except Exception as e:
                    left_todo.append((kind, path))
                    if attempt == 2:
                        print(f'::warning::could not remove {path}: {str(e)[:80]}', flush=True)
            todo = left_todo
        try:
            left = [n for n in f.nlst() if n.rstrip('/').split('/')[-1] == base]
        except Exception:
            left = ['(could not list)']
        print(f'\ncleanup: test folder {"REMOVED" if not left else "STILL THERE: " + str(left)}', flush=True)
        try:
            f.quit()
        except Exception:
            f.close()

    good = [n for n, r in results.items() if n != 'now' and r['v'].startswith('8.3') and all(r['ext'].get(e) for e in ('pdo_sqlite', 'curl', 'mbstring', 'gd', 'iconv', 'json', 'hash'))
            and r['data']['writable'] and r['data']['orders_readable']]
    print('\nRESULT: PHP 8.3 works for this site with: ' + (', '.join(f'{n} ({VARIANTS[n]})' for n in good) if good else 'no handler (nothing to switch to yet)'))


if __name__ == '__main__':
    try:
        main()
    except Exception as e:
        print(f'::error::PHP probe failed: {type(e).__name__}: {str(e)[:200]}', flush=True)
        sys.exit(1)
