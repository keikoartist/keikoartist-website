<?php
/*
 * KeikoArts orders API.
 *  - POST ?a=submit (multipart form from the website): saves the order + reference files OUTSIDE the
 *    public folder, emails Keiko, and posts the order to Keiko's Discord as a PDF (brief + invoice +
 *    "Pay with PayPal" link), together with the reference images. The client gets an order ID and is asked to
 *    message Keiko on Discord; Keiko confirms the details and forwards the PDF.
 *  - JSON POST {action:...} with the admin token (same login as the chat inbox): list/view/update orders.
 * Optional config in keikoarts-config.php (server only): 'discord_webhook', 'chat_admin_password'.
 */
declare(strict_types=1);
@ini_set('display_errors', '0'); @ini_set('log_errors', '1');   // never show PHP errors to visitors, also when the host has display_errors On (audit 23 Dec 2026)
const KA_API = true;
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');   // API, invoices and tracking pages never appear in search
date_default_timezone_set('Asia/Jakarta');
ini_set('serialize_precision', '-1');

const OWNER_EMAIL    = 'keikoarts22@gmail.com';        // where new orders are emailed
const PAYPAL_EMAIL   = 'theresa.oktavia10@gmail.com';  // PayPal account that receives payments
const MAIL_FROM      = 'orders@keikoartist.com';
const TAX_RATE       = 0.13;                           // 13% PayPal fee, added on every invoice
const COMMERCIAL_FEE = 30.0;                           // commercial / merch rights (Custom Inquiry: when Usage = Commercial)
const MAX_FILES      = 8;
const MAX_FILE_BYTES = 12 * 1024 * 1024;              // files sent directly with the order (old way)
const MAX_UPLOAD_FILE  = 40 * 1024 * 1024;            // files uploaded in pieces in the background
const MAX_ORDER_UPLOAD = 60 * 1024 * 1024;            // all references of one order together
const UPLOAD_CHUNK_MAX = 4 * 1024 * 1024;
const ALLOWED_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf', 'psd', 'clip', 'heic'];
/* the first bytes must match the file type, not only the name (audit 23 Dec 2026, INP-04) */
function file_sig_ok(string $path, string $ext): bool {
  $h = (string)@file_get_contents($path, false, null, 0, 16);
  switch ($ext) {
    case 'jpg': case 'jpeg': return strncmp($h, "\xFF\xD8\xFF", 3) === 0;
    case 'png':  return strncmp($h, "\x89PNG\r\n\x1A\n", 8) === 0;
    case 'gif':  return strncmp($h, 'GIF8', 4) === 0;
    case 'webp': return strncmp($h, 'RIFF', 4) === 0 && substr($h, 8, 4) === 'WEBP';
    case 'pdf':  return strncmp($h, '%PDF-', 5) === 0;
    case 'psd':  return strncmp($h, '8BPS', 4) === 0;
    case 'heic': return substr($h, 4, 4) === 'ftyp';
    case 'clip': return strncmp($h, 'CSFCHUNK', 8) === 0;
  }
  return false;
}
const MAIL_ATTACH_MAX = 15 * 1024 * 1024;              // bigger uploads stay in the admin inbox only
const DISCORD_USER   = 'https://discord.gg/FbgWxMPjf';   // Keiko's Discord server invite
const STATUSES       = ['new', 'paid', 'in_progress', 'done', 'cancelled'];
const NEWYEAR_FROM   = '2026-12-25'; const NEWYEAR_UNTIL = '2026-12-31'; const NEWYEAR_LINE = 'New Year bonus: free stream background';   // switched off on 31 Dec 2026 with SEASON.newYear in index.html; that day still counts for pages that were open and showed it
const ORDER_ID_RE    = '/^[A-Z0-9]{2,12}-\d{4}-\d{4}$/';   // NAME-MMDD-NNNN (client's first name, owner 4 Dec 2026); older orders: REQ-/INV-
const STAGES         = ['Sketch', 'Lineart', 'Coloring', 'Rigging', 'Final files'];   // progress the client sees on the tracking page

function jout(int $code, array $data = []): void {
  header('Content-Type: application/json; charset=utf-8'); http_response_code($code);
  echo json_encode($data + ['ok' => $code === 200], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}
$HTML_MODE = !empty($_GET['html']);   // plain form post (browser without working JavaScript): answer with a page, not JSON
function page(string $title, string $body, bool $client = false): void {
  header('Content-Type: text/html; charset=utf-8');
  echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . htmlspecialchars($title) . ' · KeikoArts</title>'
     . '<style>body{margin:0;font-family:Arial,sans-serif;background:#fff4f8;color:#7a2846}main{max-width:560px;margin:24px auto;background:#fff;border:1px solid #fbd3e0;border-radius:18px;padding:24px}h1{color:#f2628f;font-size:24px;margin:0 0 8px}table{width:100%;border-collapse:collapse;font-size:15px;margin:14px 0}td{padding:6px 0;border-bottom:1px solid #fde9f0}td:last-child{text-align:right}.tot td{font-weight:bold;border:0;padding-top:10px}.pp{display:block;text-align:center;background:#ffc439;color:#003087;font-weight:bold;padding:14px;border-radius:999px;text-decoration:none;margin:16px 0 8px}.muted{color:#98546e;font-size:13px}a.back{color:#c23a69}</style></head><body><main>'
     . $body . '<p class="muted">Questions? ' . ($client ? '<a class="back" href="' . DISCORD_USER . '">Message me on Discord</a> or <a class="back" href="mailto:' . OWNER_EMAIL . '">email me</a>' : '<a class="back" href="' . DISCORD_USER . '">Message me on Discord</a>') . ' · <a class="back" href="/">Back to keikoartist.com</a></p></main></body></html>';
  exit;
}
function fail(int $code, string $msg): void {
  global $HTML_MODE;
  if ($HTML_MODE) { http_response_code($code); page('Order not sent', '<h1>Sorry, your order was not sent</h1><p>' . htmlspecialchars($msg) . '</p><p><a class="back" href="javascript:history.back()">← Go back and try again</a></p>'); }
  jout($code, ['error' => $msg]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !in_array($_GET['a'] ?? '', ['pdf', 'pay', 'track', 'cartget', 'cartremind', 'queue', 'coupon', 'promo', 'reviews', 'dl', 'unwait', 'sdl', 'shop', 'dccfg', 'dcstart', 'dcauth', 'adl'], true)) fail(405, 'POST only');   // GET only for the invoice PDF, pay and tracking links
$hostHdr = strtolower($_SERVER['HTTP_HOST'] ?? '');
$host = preg_replace('/:\d+$/', '', $hostHdr);
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin && strtolower((string)parse_url($origin, PHP_URL_HOST)) !== $host) fail(403, 'bad origin');

$cfgFile = __DIR__ . '/keikoarts-config.php';
ob_start(); $cfg = is_file($cfgFile) ? (include $cfgFile) : []; ob_end_clean();   // ignore stray spaces or newlines printed by the server config file
if (!is_array($cfg)) $cfg = [];
$SITE = preg_match('/^(localhost|127\.0\.0\.1)$/', $host) ? "http://$hostHdr/" : 'https://keikoartist.com/';

/* ---------- storage ---------- */
function data_dir(): string {
  $outside = dirname(__DIR__, 2) . '/keikoarts-data';
  if ((is_dir($outside) || @mkdir($outside, 0700, true)) && is_writable($outside)) return $outside;
  $inside = __DIR__ . '/chat-data';
  if (!is_dir($inside)) @mkdir($inside, 0700, true);
  if (!is_file("$inside/.htaccess")) @file_put_contents("$inside/.htaccess", "Require all denied\nDeny from all\n");
  if (!is_file("$inside/index.html")) @file_put_contents("$inside/index.html", '');
  return $inside;
}
function db(): PDO {
  static $pdo = null; if ($pdo) return $pdo;
  $pdo = new PDO('sqlite:' . data_dir() . '/orders.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=4000;');
  $pdo->exec('CREATE TABLE IF NOT EXISTS orders(
      id TEXT PRIMARY KEY, kind TEXT, status TEXT NOT NULL DEFAULT \'new\', name TEXT, email TEXT, discord TEXT,
      service TEXT, package TEXT, plan TEXT, price REAL, tax REAL, total REAL, due REAL,
      fields TEXT, files TEXT, mailed INTEGER DEFAULT 0, created INTEGER, updated INTEGER)');
  $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_created ON orders(created)');
  $pdo->exec('CREATE TABLE IF NOT EXISTS hits(k TEXT, t INTEGER)');
  $cols = array_column($pdo->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
  foreach (['approved' => 'INTEGER DEFAULT 0', 'paid' => 'REAL DEFAULT 0', 'view_key' => 'TEXT', 'files_removed' => 'INTEGER DEFAULT 0', 'lines' => 'TEXT', 'stage' => "TEXT DEFAULT ''", 'stage_note' => "TEXT DEFAULT ''", 'stage_at' => 'INTEGER DEFAULT 0', 'ref_email' => "TEXT DEFAULT ''", 'billed' => 'REAL DEFAULT 0', 'delivery' => "TEXT DEFAULT ''", 'agreed_at' => 'INTEGER DEFAULT 0'] as $c => $t) if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE orders ADD COLUMN $c $t");
  $pdo->exec('CREATE TABLE IF NOT EXISTS payments(txn_id TEXT PRIMARY KEY, order_id TEXT, amount REAL, currency TEXT, payer TEXT, status TEXT, created INTEGER)');
  $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pay_order ON payments(order_id)');
  $pdo->exec('CREATE TABLE IF NOT EXISTS carts(token TEXT PRIMARY KEY, email TEXT, items TEXT, total REAL, created INTEGER, reminded INTEGER DEFAULT 0, done INTEGER DEFAULT 0)');
  $pdo->exec('CREATE TABLE IF NOT EXISTS reviews(order_id TEXT PRIMARY KEY, name TEXT, stars INTEGER, text TEXT, service TEXT, created INTEGER, approved INTEGER DEFAULT 0)');   // verified reviews: only from a delivered order (tracking link)
  $pdo->exec('CREATE TABLE IF NOT EXISTS waitlist(email TEXT, svc TEXT, token TEXT, created INTEGER, notified INTEGER DEFAULT 0, PRIMARY KEY(email, svc))');   // "Notify me when slots open"
  $pdo->exec('CREATE TABLE IF NOT EXISTS ipn_log(id INTEGER PRIMARY KEY AUTOINCREMENT, created INTEGER, ok INTEGER, note TEXT)');
  if (!in_array('first_ok_at', $cols, true)) {   // when the PayPal check first found an order's payments enough (audit LAIN-12); older orders are filled once from their payments
    try { $pdo->exec('ALTER TABLE orders ADD COLUMN first_ok_at INTEGER DEFAULT 0'); first_ok_fill($pdo); } catch (Throwable $e) {}
  }
  return $pdo;
}

/* ---------- helpers ---------- */
function clean(string $v, int $max): string {
  $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
  return mb_substr(trim($v), 0, $max);
}
require_once __DIR__ . '/real-ip.php';
function client_ip(): string { return ka_ip_key(ka_real_ip()); }   // the visitor's connection for limits: real IP (also behind Cloudflare), an IPv6 /64 network counts as one
require_once __DIR__ . '/mail-budget.php';
function mail_ok(string $kind, bool $perIp = true): bool {   // daily email limit (security audit LAIN-05); Discord hears once a day when it is reached
  return ka_mail_budget(data_dir(), $kind, $perIp ? client_ip() : '', function (string $text) {
    global $cfg; $hook = discord_hook(is_array($cfg) ? $cfg : []);
    if ($hook !== '') discord_post($hook, ['username' => 'KeikoArts', 'allowed_mentions' => ['parse' => []], 'content' => $text]);
  });
}
function rate_limit(string $key, int $max, int $window): void {
  $db = db(); $now = time();
  $db->prepare('DELETE FROM hits WHERE t < ?')->execute([$now - 86400]);
  $k = hash('sha256', $key);
  $st = $db->prepare('SELECT COUNT(*) FROM hits WHERE k = ? AND t > ?'); $st->execute([$k, $now - $window]); $n = (int)$st->fetchColumn();
  $st->closeCursor();   // a read left open turns the next write into "database is locked" when another request wrote meanwhile (audit LAIN-08): close it after a fetch
  if ($n >= $max) fail(429, 'Too many orders from your connection. Please wait a little or message me on Discord.');
  $db->prepare('INSERT INTO hits(k,t) VALUES(?,?)')->execute([$k, $now]);
}
function rrmdir(string $d): void { if (!is_dir($d)) return; foreach (glob("$d/*") ?: [] as $f) is_dir($f) ? rrmdir($f) : @unlink($f); @rmdir($d); }
function cleanup_tmp(): void {   // unfinished background uploads older than a day
  foreach (glob(data_dir() . '/tmp-uploads/*', GLOB_ONLYDIR) ?: [] as $d) if (@filemtime($d) < time() - 86400) rrmdir($d);
}
function safe_file(string $nm, int $n, string $ext): string {
  $base = substr(preg_replace('/[^A-Za-z0-9\-]+/', '_', pathinfo($nm, PATHINFO_FILENAME)) ?: 'file', 0, 40);
  return $n . '-' . (trim($base, '_') ?: 'file') . '.' . $ext;
}
function money2(float $n): string { return '$' . number_format($n, 2); }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function no_links(string $s): string { return trim(preg_replace('~(https?://|www\.)\S*|\S+\.(com|net|org|io|me|ly|xyz|ru|cn)\b\S*~i', '', $s) ?? ''); }
function mime_of(string $ext): string {
  return ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
          'pdf' => 'application/pdf', 'psd' => 'image/vnd.adobe.photoshop', 'clip' => 'application/octet-stream', 'heic' => 'image/heic'][$ext] ?? 'application/octet-stream';
}
/* server-only key for pay links and PayPal amount checks (never the client's view_key, which the client holds) */
function pay_secret(): string {
  $f = data_dir() . '/settings.json';
  for ($i = 0; $i < 3; $i++) {   // a half-written file can only come from an old (non-atomic) writer during a deploy: read again before deciding
    $raw = @file_get_contents($f); $s = $raw === false ? null : json_decode($raw, true);
    if (is_array($s) || !is_file($f)) break;
    usleep(200000);
  }
  if (is_array($s) && preg_match('/^[a-f0-9]{64}$/', (string)($s['pay_secret'] ?? ''))) return (string)$s['pay_secret'];
  if (!is_array($s)) {   // LAIN-14: never write over settings that could not be read; a broken file is kept next to the new one for a repair by hand
    if (is_file($f) && ($raw === false || trim($raw) !== '')) {
      $b = $f . '.broken-' . date('Ymd-His');
      if (!@rename($f, $b)) fail(503, 'Please try again in a minute.');
      error_log("settings.json could not be read, kept as $b");
    }
    $s = [];
  }
  $k = bin2hex(random_bytes(32)); $s['pay_secret'] = $k; save_settings($s);
  return $k;
}
function pay_sig(string $msg): string { return substr(hash_hmac('sha256', $msg, pay_secret()), 0, 16); }
function paypal_link(float $amount, string $id, string $label, string $site, string $key = '', float $before = 0, string $return = ''): string {
  if ($amount <= 0 || !filter_var(PAYPAL_EMAIL, FILTER_VALIDATE_EMAIL)) return '';
  $amt = number_format($amount, 2, '.', '');
  return 'https://www.paypal.com/cgi-bin/webscr?' . http_build_query([
    'cmd' => '_xclick', 'business' => PAYPAL_EMAIL, 'item_name' => mb_substr((strpos($id, 'ASSET-') === 0 ? 'KeikoArts VTuber assets' : 'KeikoArts commission') . " – $label [$id]", 0, 127),
    'item_number' => $id, 'amount' => $amt, 'currency_code' => 'USD', 'no_shipping' => '1', 'rm' => '1',
    'custom' => $key !== '' ? ($c = $amt . '|' . number_format($before, 2, '.', '')) . '|' . pay_sig("exp|$id|$c") : '',   // signed: amount asked + amount already paid when the link was made
    'return' => $return !== '' ? $return : $site . '?paid=1&rid=' . rawurlencode($id), 'cancel_return' => $site, 'notify_url' => $site . 'order-api.php?a=ipn']);
}
function order_label(array $o): string {
  return ($o['kind'] ?? '') === 'custom' ? 'Custom commission, incl. 13% PayPal fee' : trim(($o['service'] ?? '') . ' (' . ($o['package'] ?? '') . ')');
}
function prune_files(): void {   // reference files of finished orders are removed 30 days after the order was marked Done / Cancelled
  $db = db();
  $st = $db->prepare("SELECT id FROM orders WHERE status IN ('done','cancelled') AND updated < ? AND COALESCE(files_removed,0) = 0 AND files <> '[]' LIMIT 50");
  $st->execute([time() - 30 * 86400]);
  foreach ($st->fetchAll() as $r) { rrmdir(data_dir() . '/order-files/' . $r['id']); $db->prepare('UPDATE orders SET files_removed = 1 WHERE id = ?')->execute([$r['id']]); }
}
// At most 300 MB of reference files a day from one connection, both upload paths together (security audit 11 Dec 2026:
// the hosting space could be filled; 29 Dec 2026, INP-04: files sent directly with the order count too, PHP 8.4 accepts 128 MB per request).
// Counted under a file lock; a file that would go over the limit is refused and not counted.
function upload_quota_take(int $bytes): bool {
  $qd = data_dir() . '/upload-quota'; if (!is_dir($qd)) @mkdir($qd, 0700, true);
  $fh = @fopen($qd . '/' . substr(hash('sha256', client_ip() . '|' . date('Ymd')), 0, 32), 'c+');
  if (!$fh) return false;
  flock($fh, LOCK_EX);
  $qb = (int)stream_get_contents($fh) + max(0, $bytes); $ok = $qb <= 300 * 1048576;
  if ($ok) { ftruncate($fh, 0); rewind($fh); fwrite($fh, (string)$qb); fflush($fh); }
  flock($fh, LOCK_UN); fclose($fh);
  if (mt_rand(1, 200) === 1) foreach (glob("$qd/*") ?: [] as $q) if (@filemtime($q) < time() - 172800) @unlink($q);
  return $ok;
}
/* ---- delivery of the finished art (admin "Deliver order"): files in keikoarts-data/deliveries/<id>/, download links on the tracking page for DELIV_DAYS days ---- */
const DELIV_DAYS = 60;
const DELIV_EXT  = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'mp4', 'mov', 'webm', 'zip', 'rar', '7z', 'psd', 'clip', 'pdf', 'moc3', 'txt'];
function deliv_dir(string $id): string { return data_dir() . '/deliveries/' . $id; }
function id_used(PDO $db, string $id): bool {   // an order ID is never given out again: a deleted order can leave its payments, review, prize-code claim, chat or files behind (audit P3)
  foreach (['orders WHERE id', 'payments WHERE order_id', 'reviews WHERE order_id'] as $t) {
    $st = $db->prepare("SELECT 1 FROM $t = ?"); $st->execute([$id]); $hit = $st->fetchColumn(); $st->closeCursor(); if ($hit) return true;
  }
  try { $st = $db->prepare('SELECT 1 FROM coupons_used WHERE order_id = ?'); $st->execute([$id]); $hit = $st->fetchColumn(); $st->closeCursor(); if ($hit) return true; } catch (Throwable $e) {}   // that table exists only after the first prize code
  try { $st = chat_db()->prepare('SELECT 1 FROM conversations WHERE order_id = ?'); $st->execute([$id]); $hit = $st->fetchColumn(); $st->closeCursor(); if ($hit) return true; } catch (Throwable $e) {}
  return is_dir(data_dir() . '/order-files/' . $id) || is_dir(deliv_dir($id));
}
function deliv_files(string $id): array {
  $out = []; $d = deliv_dir($id); if (!is_dir($d)) return $out;
  foreach (glob("$d/*") ?: [] as $f) if (is_file($f)) $out[] = ['name' => basename($f), 'size' => (int)filesize($f)];
  usort($out, function ($a, $b) { return strnatcasecmp($a['name'], $b['name']); });
  return $out;
}
function deliv_info(array $o): array { $d = json_decode((string)($o['delivery'] ?? ''), true); return is_array($d) ? $d : []; }
function deliv_link(array $o, string $name, string $site): string { return $site . 'order-api.php?a=dl&id=' . rawurlencode((string)$o['id']) . '&k=' . $o['view_key'] . '&f=' . rawurlencode($name); }
function deliv_mime(string $name): string {
  $e = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  return ['mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'zip' => 'application/zip', 'rar' => 'application/vnd.rar', '7z' => 'application/x-7z-compressed', 'txt' => 'text/plain'][$e] ?? mime_of($e);
}
function deliv_prune(): void {   // delivered files are removed DELIV_DAYS days after delivery (the client was told to save them)
  foreach (db()->query("SELECT id, delivery FROM orders WHERE delivery <> ''")->fetchAll() as $r) {
    $d = json_decode((string)$r['delivery'], true);
    if (is_array($d) && (int)($d['at'] ?? 0) > 0 && (int)$d['at'] < time() - DELIV_DAYS * 86400 && is_dir(deliv_dir($r['id']))) rrmdir(deliv_dir($r['id']));
  }
}
function dir_bytes(string $d): int { $n = 0; if (!is_dir($d)) return 0; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS)) as $f) $n += $f->getSize(); return $n; }
/* ---- email through the studio's own Gmail (address + App Password saved in admin -> Settings, kept in settings.json outside the public folder) ---- */
function smtp_cfg(): array { $s = settings(); $u = (string)($s['gmail_user'] ?? ''); $p = (string)($s['gmail_pass'] ?? ''); return ($u !== '' && $p !== '') ? [$u, $p] : []; }
function smtp_cmd($fp, ?string $cmd, array $ok): string {
  if ($cmd !== null) fwrite($fp, $cmd . "\r\n");
  $resp = '';
  while (($l = fgets($fp, 600)) !== false) { $resp .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
  if (!in_array((int)substr($resp, 0, 3), $ok, true)) throw new RuntimeException(trim(substr($resp, 0, 160)) ?: 'no answer from the mail server');
  return $resp;
}
function smtp_open(string $user, string $pass) {
  $e = 0; $m = '';
  $fp = @stream_socket_client('ssl://smtp.gmail.com:465', $e, $m, 8);
  if (!$fp) throw new RuntimeException('could not connect to Gmail' . ($m ? " ($m)" : ''));
  stream_set_timeout($fp, 15);
  smtp_cmd($fp, null, [220]); smtp_cmd($fp, 'EHLO keikoartist.com', [250]);
  smtp_cmd($fp, 'AUTH LOGIN', [334]); smtp_cmd($fp, base64_encode($user), [334]); smtp_cmd($fp, base64_encode($pass), [235]);
  return $fp;
}
function smtp_send(string $to, string $raw): bool {
  $c = smtp_cfg(); if (!$c || !filter_var($to, FILTER_VALIDATE_EMAIL)) { $GLOBALS['mail_err'] = 'email is not set up'; return false; }
  try {
    if (empty($GLOBALS['smtp_fp'])) {   // one connection per request, reused for every email of that request
      $GLOBALS['smtp_fp'] = smtp_open($c[0], $c[1]);
      register_shutdown_function(function () { if (!empty($GLOBALS['smtp_fp'])) { @fwrite($GLOBALS['smtp_fp'], "QUIT\r\n"); @fclose($GLOBALS['smtp_fp']); $GLOBALS['smtp_fp'] = null; } });
    }
    $fp = $GLOBALS['smtp_fp'];
    smtp_cmd($fp, 'MAIL FROM:<' . $c[0] . '>', [250]); smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]); smtp_cmd($fp, 'DATA', [354]);
    $raw = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\r\n"], $raw));
    fwrite($fp, $raw . "\r\n.\r\n"); smtp_cmd($fp, null, [250]);
    return true;
  } catch (Throwable $ex) {
    $GLOBALS['mail_err'] = $ex->getMessage();
    if (!empty($GLOBALS['smtp_fp'])) { @fclose($GLOBALS['smtp_fp']); } $GLOBALS['smtp_fp'] = null;
    return false;
  }
}
function qp(string $s): string { return quoted_printable_encode(str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\r\n"], $s)); }
function send_mail(string $to, string $subject, string $html, string $text, string $replyTo = '', array $attach = []): bool {
  $smtp = smtp_cfg();
  if (!$smtp && !function_exists('mail')) return false;
  $b1 = 'mix_' . bin2hex(random_bytes(8)); $b2 = 'alt_' . bin2hex(random_bytes(8));
  $headers = ['From: KeikoArts <' . ($smtp ? $smtp[0] : MAIL_FROM) . '>', 'MIME-Version: 1.0'];
  if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $replyTo;
  $alt = "--$b2\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . qp($text) . "\r\n"   // quoted-printable text, like normal mail programs (base64 text is a small spam signal)
       . "--$b2\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . qp('<!doctype html><html><body>' . $html . '</body></html>') . "\r\n--$b2--\r\n";
  if ($attach) {
    $headers[] = "Content-Type: multipart/mixed; boundary=\"$b1\"";
    $body = "--$b1\r\nContent-Type: multipart/alternative; boundary=\"$b2\"\r\n\r\n" . $alt;
    foreach ($attach as $a) {
      $data = @file_get_contents($a['path']); if ($data === false) continue;
      $body .= "--$b1\r\nContent-Type: {$a['type']}; name=\"{$a['name']}\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"{$a['name']}\"\r\n\r\n" . chunk_split(base64_encode($data));
    }
    $body .= "--$b1--\r\n";
  } else { $headers[] = "Content-Type: multipart/alternative; boundary=\"$b2\""; $body = $alt; }
  $subj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
  $hdr = implode("\r\n", $headers);
  if ($smtp) return smtp_send($to, "To: <$to>\r\nSubject: $subj\r\nDate: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . strrchr($smtp[0], '@') . ">\r\n" . $hdr . "\r\n\r\n" . $body);
  $ok = @mail($to, $subj, $body, $hdr, '-f' . MAIL_FROM);
  if (!$ok) $ok = @mail($to, $subj, $body, $hdr);
  return (bool)$ok;
}
const HOOK_RE = '#^https://(?:ptb\.|canary\.)?(?:discord|discordapp)\.com/api/webhooks/\d+/[\w-]+$#';
function settings(): array { $j = json_decode((string)@file_get_contents(data_dir() . '/settings.json'), true); return is_array($j) ? $j : []; }
function save_settings(array $s): bool {   // LAIN-14: written to a temporary file, then swapped in, so a request reading at the same moment gets the whole old or the whole new file, never an empty one
  $j = json_encode($s, JSON_UNESCAPED_SLASHES); if (!is_string($j)) return false;
  $f = data_dir() . '/settings.json'; $t = $f . '.' . bin2hex(random_bytes(6)) . '.tmp';
  $ok = @file_put_contents($t, $j) === strlen($j); @chmod($t, 0600);
  if (!$ok || !@rename($t, $f)) { @unlink($t); return false; }
  return true;
}
function discord_hook(array $cfg): string { $h = (string)($cfg['discord_webhook'] ?? ''); if (!preg_match(HOOK_RE, $h)) $h = (string)(settings()['discord_webhook'] ?? ''); return preg_match(HOOK_RE, $h) ? $h : ''; }
function dc_plain(string $s): string { return str_replace(['\\', '[', ']'], ['\\\\', '\\[', '\\]'], $s); }   // Discord shows [text](link) as typed, never as a disguised link; it hides the escaping backslashes
function dc_unmask(array $p): array {   // P2 (audit 24 Dec 2026): visitor text in a post (order details, names, chat, reviews) can never show a link under a made-up label
  if (isset($p['content'])) $p['content'] = dc_plain((string)$p['content']);
  foreach ($p['embeds'] ?? [] as $i => $em) {
    if (isset($em['description'])) $p['embeds'][$i]['description'] = dc_plain((string)$em['description']);
    foreach ($em['fields'] ?? [] as $j => $f) if (isset($f['value'])) $p['embeds'][$i]['fields'][$j]['value'] = dc_plain((string)$f['value']);
  }
  return $p;
}
function discord_post(string $hook, array $payload): int {
  if (!function_exists('curl_init')) return 0;
  if (!isset($payload['allowed_mentions'])) $payload['allowed_mentions'] = ['parse' => []];   // LAIN-06 (audit 24 Dec 2026): text from visitors (e.g. a review saying @everyone) never pings anyone
  $payload = dc_unmask($payload);
  $ch = curl_init($hook);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload), CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4]);
  curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return $code;
}
function discord_post_files(string $hook, array $payload, array $files): int {
  if (!function_exists('curl_init') || !class_exists('CURLFile')) return 0;
  if (!isset($payload['allowed_mentions'])) $payload['allowed_mentions'] = ['parse' => []];   // LAIN-06: never pings anyone
  $post = ['payload_json' => json_encode(dc_unmask($payload))];
  foreach (array_values($files) as $i => $f) $post["files[$i]"] = new CURLFile($f['path'], $f['type'], $f['name']);
  $ch = curl_init($hook . '?wait=true');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 6]);
  curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return $code;
}
/* private link to an order's invoice PDF (for Keiko's email and to send to the client). With $total: a PDF with that final price. */
function pdf_link(array $o, string $site, $total = null): string {
  if (!preg_match('/^[a-f0-9]{16}$/', (string)($o['view_key'] ?? ''))) return '';
  $q = ['a' => 'pdf', 'id' => $o['id'], 'k' => $o['view_key']];
  if ($total !== null) { $t = number_format((float)$total, 2, '.', ''); $q['t'] = $t; $q['s'] = pay_sig($o['id'] . '|' . $t); }
  return $site . 'order-api.php?' . http_build_query($q);
}
/* short, safe "pay this invoice" link (keikoartist.com/order-api.php?a=pay...) that opens PayPal with the amount filled in */
/* Spin wheel codes (NY27-… New Year wheel, XMAS-… Christmas wheel before 31 Dec 2026): "10% off" codes take 10% off automatically (owner, 24 Nov 2026); other prizes are freebies Keiko adds by hand. One use per code. */
function coupon_lookup(string $code): array {
  $code = strtoupper(trim($code));
  if (!preg_match('/^(XMAS|NY27)-[A-Z2-9]{5}$/', $code)) return ['valid' => false, 'code' => $code];
  $prize = '';
  foreach (@file(data_dir() . '/spins.csv', FILE_IGNORE_NEW_LINES) ?: [] as $row) { $c = str_getcsv($row, ',', '"', '\\'); if (($c[1] ?? '') === $code) { $prize = (string)($c[2] ?? ''); break; } }
  if ($prize === '') return ['valid' => false, 'code' => $code];
  $db = db(); $db->exec('CREATE TABLE IF NOT EXISTS coupons_used(code TEXT PRIMARY KEY, order_id TEXT, used INTEGER)');
  $st = $db->prepare('SELECT order_id FROM coupons_used WHERE code = ?'); $st->execute([$code]); $used = (string)($st->fetchColumn() ?: '');
  $pct = preg_match('/^(\d+)% off/', $prize, $m) ? (int)$m[1] : 0;
  return ['valid' => true, 'code' => $code, 'prize' => $prize, 'percent' => $pct, 'used' => $used !== ''];
}
/* Stamp card (owner, 2 Dec 2026): every fully paid order = 1 stamp, the client's own orders and orders from friends who used the client's friend code.
   Since 24 Dec 2026 (owner: "Pasang minimum 30") an order counts only from $30 before the PayPal fee, so small orders split up cannot fill a card; older orders keep their stamps.
   A card is full at 5 stamps OR when the orders on it reach $1000 together (before the PayPal fee), whichever comes first: that is 1 free art, then a new card starts.
   Keiko gives the free art by hand; prices and PayPal do not change. */
const STAMPS_PER_CARD = 5;
const STAMP_CARD_USD  = 1000;
const STAMP_MIN_USD   = 30;           // order value before the PayPal fee needed for a stamp (orders from STAMP_RULES_FROM on)
const STAMP_RULES_FROM = 1798045200;  // 24 Dec 2026 00:00 WIB: anti-cheat rules apply to orders from this moment
/* client's first name for codes: "Jessica Ritchie" → JESSICA (letters/digits only, 2–12); '' when unusable */
function name_slug(string $name): string {
  $w = preg_split('/\s+/', trim(no_links($name)))[0] ?? '';
  $a = function_exists('iconv') ? (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $w) : $w;
  $s = substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $a)), 0, 12);
  return strlen($s) >= 2 ? $s : '';
}
function stamp_db(): PDO {
  $d = db(); $d->exec('CREATE TABLE IF NOT EXISTS stamp_codes(email TEXT PRIMARY KEY, code TEXT UNIQUE, created INTEGER, given INTEGER DEFAULT 0, notified INTEGER DEFAULT 0)');
  static $mig = false;
  if (!$mig) { $mig = true; $cols = array_column($d->query('PRAGMA table_info(stamp_codes)')->fetchAll(), 'name');
    if (!in_array('alias', $cols, true)) $d->exec("ALTER TABLE stamp_codes ADD COLUMN alias TEXT DEFAULT ''");
    if (!in_array('named', $cols, true)) $d->exec('ALTER TABLE stamp_codes ADD COLUMN named INTEGER DEFAULT 0'); }
  return $d;
}
function name_code(PDO $d, string $slug): string {   // FRIEND-JESSICA, FRIEND-JESSICA2, … (free in both columns)
  $q = $d->prepare('SELECT 1 FROM stamp_codes WHERE code = ? OR alias = ?');
  for ($i = 1; $i < 100; $i++) { $c = 'FRIEND-' . $slug . ($i > 1 ? $i : ''); $q->execute([$c, $c]); if (!$q->fetchColumn()) return $c; }
  return '';
}
function stamp_code(string $email): string {   // the client's own friend code, made once per email: FRIEND-<first name> (owner, 4 Dec 2026)
  $e = strtolower(trim($email)); if (!filter_var($e, FILTER_VALIDATE_EMAIL)) return '';
  $d = stamp_db(); $st = $d->prepare('SELECT code, named FROM stamp_codes WHERE email = ?'); $st->execute([$e]); $row = $st->fetch() ?: null; $st->closeCursor(); $c = $row ? (string)$row['code'] : '';
  $nq = db()->prepare('SELECT name FROM orders WHERE lower(email) = ? ORDER BY created DESC LIMIT 1'); $nq->execute([$e]); $slug = name_slug((string)($nq->fetchColumn() ?: '')); $nq->closeCursor();
  if ($c !== '' && (int)$row['named'] === 0 && $slug !== '') {   // older random code (FRIEND-WATB9): switch to the name, the old code keeps working as alias
    $nc = name_code($d, $slug);
    if ($nc !== '') { try { $d->prepare('UPDATE stamp_codes SET alias = code, code = ?, named = 1 WHERE email = ?')->execute([$nc, $e]); return $nc; } catch (Throwable $x) {} }
  }
  if ($c !== '') return $c;
  if ($slug !== '' && ($nc = name_code($d, $slug)) !== '') { try { $d->prepare('INSERT INTO stamp_codes(email, code, created, named) VALUES(?,?,?,1)')->execute([$e, $nc, time()]); return $nc; } catch (Throwable $x) { $st->execute([$e]); $got = (string)($st->fetchColumn() ?: ''); $st->closeCursor(); if ($got !== '') return $got; } }
  $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  for ($i = 0; $i < 8; $i++) {
    $c = 'FRIEND-'; for ($j = 0; $j < 5; $j++) $c .= $abc[random_int(0, 31)];
    try { $d->prepare('INSERT INTO stamp_codes(email, code, created) VALUES(?,?,?)')->execute([$e, $c, time()]); return $c; }
    catch (Throwable $x) { $st->execute([$e]); $got = (string)($st->fetchColumn() ?: ''); $st->closeCursor(); if ($got !== '') return $got; }
  }
  return '';
}
function stamp_owner(string $code): string {
  $code = strtoupper(trim($code)); if (!preg_match('/^FRIEND-[A-Z0-9]{2,14}$/', $code)) return '';
  $st = stamp_db()->prepare('SELECT email FROM stamp_codes WHERE code = ? OR alias = ?'); $st->execute([$code, $code]); return (string)($st->fetchColumn() ?: '');
}
function stamp_card(string $email): array {
  $e = strtolower(trim($email)); $out = ['code' => '', 'stamps' => 0, 'amount' => 0.0, 'earned' => 0, 'given' => 0, 'notified' => 0, 'left' => 0, 'own' => 0, 'friends' => 0];
  if (!filter_var($e, FILTER_VALIDATE_EMAIL)) return $out;
  $d = stamp_db();
  $st = $d->prepare("SELECT email, status, total, tax, paid, kind, approved, created FROM orders WHERE (lower(email) = ? OR lower(ref_email) = ?) AND status <> 'cancelled' AND COALESCE(kind,'') <> 'shop' ORDER BY created");   // asset-shop purchases give no stamps
  $st->execute([$e, $e]);
  $n = 0; $amt = 0.0;
  foreach ($st->fetchAll() as $r) {
    $total = (float)$r['total'];
    if (!($r['status'] === 'done' || ($total > 0 && (float)$r['paid'] + 0.01 >= $total))) continue;   // only fully paid (or finished) orders count
    if ((int)$r['created'] >= STAMP_RULES_FROM) {   // anti-cheat (24 Dec 2026)
      if (($r['kind'] ?? '') === 'custom' && !(int)$r['approved'] && $r['status'] !== 'done') continue;   // a Custom Inquiry counts once Keiko agreed its price
      if (round($total - (float)$r['tax'], 2) + 0.001 < STAMP_MIN_USD) continue;   // small orders give no stamp
    }
    $friend = strtolower(trim((string)$r['email'])) !== $e;
    $out[$friend ? 'friends' : 'own']++;
    $n++; $amt += max(0, round($total - (float)$r['tax'], 2));
    if ($n >= STAMPS_PER_CARD || $amt + 0.001 >= STAMP_CARD_USD) { $out['earned']++; $n = 0; $amt = 0.0; }
  }
  $q = $d->prepare('SELECT code, given, notified FROM stamp_codes WHERE email = ?'); $q->execute([$e]); $c = $q->fetch() ?: [];
  $out['code'] = (string)($c['code'] ?? ''); $out['given'] = (int)($c['given'] ?? 0); $out['notified'] = (int)($c['notified'] ?? 0);
  $out['stamps'] = $n; $out['amount'] = round($amt, 2); $out['left'] = max(0, $out['earned'] - $out['given']);
  return $out;
}
/* after a payment or a status change: tell Keiko (Discord) and the client (email) when a card became full */
function stamp_update(array $cfg, array $emails, string $site): void {
  foreach (array_unique(array_filter(array_map(function ($x) { return strtolower(trim((string)$x)); }, $emails))) as $e) {
    try {
      if (!filter_var($e, FILTER_VALIDATE_EMAIL)) continue;
      stamp_code($e);
      $c = stamp_card($e);
      if ($c['earned'] <= $c['notified']) continue;
      stamp_db()->prepare('UPDATE stamp_codes SET notified = ? WHERE email = ?')->execute([$c['earned'], $e]);
      $sus = stamp_suspect($e);
      $st = db()->prepare('SELECT name FROM orders WHERE lower(email) = ? ORDER BY created DESC LIMIT 1'); $st->execute([$e]); $nm = no_links((string)($st->fetchColumn() ?: '')) ?: 'there'; $st->closeCursor();
      $hook = discord_hook($cfg);
      if ($hook) discord_post($hook, ['username' => 'KeikoArts Orders', 'allowed_mentions' => ['parse' => []], 'embeds' => [[
        'title' => '🎁 Stamp card full · free art earned', 'color' => 0xF2628F,
        'description' => "$nm ($e) filled a stamp card. Free art to give: {$c['left']}.\nOrders counted so far: {$c['own']} own, {$c['friends']} from friends."
                       . ($sus ? "\n⚠️ Check first: some friend orders on this card were paid from the same PayPal account as this client's own orders. The client was NOT emailed: give the free art only if the friends are real." : '')
                       . "\nWhen you have given it: admin → the client's order → Stamp card → \"Free art given\".",
        'footer' => ['text' => 'keikoartist.com/admin → Orders']]]]);
      if (!$sus) send_mail($e, 'You earned a free art ♡ KeikoArts stamp card',
        '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px"><p>Hi ' . h($nm) . ',</p><p><b>Your stamp card is full, so you get 1 free art from me!</b> ♡</p>'
        . '<p>Reply to this email or message me on Discord to tell me what you would like, and I will set it up for you.</p>'
        . '<p>Your friend code is still <b>' . h($c['code']) . '</b>: every friend who orders with it gives you a new stamp.</p><p>— Keiko, KeikoArts</p></div>',
        "Hi $nm,\n\nYour stamp card is full, so you get 1 free art from me!\nReply to this email or message me on Discord to tell me what you would like.\n\nYour friend code is still {$c['code']}: every friend who orders with it gives you a new stamp.\n\n— Keiko, KeikoArts", OWNER_EMAIL);
    } catch (Throwable $x) {}
  }
}
/* friend orders paid by a PayPal account that also paid the client's own orders (or is the client's email): one person with two emails */
function stamp_suspect(string $e): bool {
  try {
    $d = db();
    $q = $d->prepare("SELECT DISTINCT lower(p.payer) FROM payments p JOIN orders o ON o.id = p.order_id WHERE lower(o.email) = ? AND p.payer <> ''"); $q->execute([$e]);
    $mine = array_merge([$e], $q->fetchAll(PDO::FETCH_COLUMN));
    $q = $d->prepare("SELECT DISTINCT lower(p.payer) FROM payments p JOIN orders o ON o.id = p.order_id WHERE lower(o.ref_email) = ? AND lower(o.email) <> ? AND p.payer <> ''"); $q->execute([$e, $e]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $p) if (in_array($p, $mine, true)) return true;
  } catch (Throwable $x) {}
  return false;
}
/* the stamp card box on the client's tracking page */
function stamp_html(string $email, string $site): string {
  $c = stamp_card($email); if ($c['code'] === '') return '';
  $dots = ''; for ($i = 0; $i < STAMPS_PER_CARD; $i++) $dots .= '<i class="' . ($i < $c['stamps'] ? 'on' : '') . '">' . ($i < $c['stamps'] ? '♡' : '') . '</i>';
  $share = $site . '?friend=' . $c['code'];
  return '<style>.stc{margin:22px 0 6px;border:1.5px dashed #f2628f;border-radius:14px;padding:16px;background:#fffafc}.stc h2{margin:0 0 4px;font-size:18px;color:#c23a69}.stc .dots{display:flex;gap:8px;margin:12px 0}.stc i{width:38px;height:38px;border-radius:50%;border:2px solid #fbd3e0;display:grid;place-items:center;font-style:normal;color:#fff;font-size:18px}.stc i.on{background:#f2628f;border-color:#f2628f}.stc code{background:#fff0f5;padding:3px 8px;border-radius:6px;font-weight:bold;color:#c23a69}.stc .gift{background:#e8f7ee;color:#1d7a43;border-radius:8px;padding:8px 12px;font-weight:bold}</style>'
    . '<div class="stc"><h2>Your stamp card</h2><p class="muted" style="margin:0">Every paid order of $' . STAMP_MIN_USD . '+ is 1 stamp, yours or a friend\'s who uses your code. 5 stamps, or $' . number_format(STAMP_CARD_USD) . ' in orders together, = 1 free art.</p>'
    . '<div class="dots">' . $dots . '</div>'
    . '<p style="margin:0 0 8px">' . $c['stamps'] . ' of ' . STAMPS_PER_CARD . ' stamps · ' . money2($c['amount']) . ' of ' . money2(STAMP_CARD_USD) . '</p>'
    . ($c['left'] > 0 ? '<p class="gift">You have ' . $c['left'] . ' free art' . ($c['left'] > 1 ? 's' : '') . ' waiting! Reply to my email or message me on Discord to claim.</p>' : '')
    . '<p style="margin:10px 0 4px">Your friend code: <code>' . h($c['code']) . '</code></p><p style="margin:0;font-size:13px;word-break:break-all">Share this link: <a class="back" href="' . h($share) . '">' . h($share) . '</a></p></div>';
}
function track_link(array $o, string $site): string { return preg_match('/^[a-f0-9]{16}$/', (string)($o['view_key'] ?? '')) ? $site . 'order-api.php?a=track&id=' . rawurlencode((string)$o['id']) . '&k=' . $o['view_key'] : ''; }
/* order chat (owner, 24 Dec 2026: send progress "lewat chat", a button to chat with the client): one chat per order, kept with
   the website chats (chat.sqlite, admin -> Chats); the client reads and answers it on the order page (tracking link) */
function chat_db(): PDO {
  static $c = null; if ($c) return $c;
  $c = new PDO('sqlite:' . data_dir() . '/chat.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $c->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=4000; PRAGMA foreign_keys=ON;');
  $c->exec('CREATE TABLE IF NOT EXISTS conversations(
      id TEXT PRIMARY KEY, token_hash TEXT NOT NULL, name TEXT, email TEXT, page TEXT,
      status TEXT NOT NULL DEFAULT \'open\', created INTEGER, updated INTEGER,
      unread_admin INTEGER NOT NULL DEFAULT 0, unread_visitor INTEGER NOT NULL DEFAULT 0, last_ping INTEGER NOT NULL DEFAULT 0)');
  $c->exec('CREATE TABLE IF NOT EXISTS messages(
      id INTEGER PRIMARY KEY AUTOINCREMENT, conv_id TEXT NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
      sender TEXT NOT NULL, agent TEXT, body TEXT NOT NULL, created INTEGER NOT NULL)');
  $c->exec('CREATE INDEX IF NOT EXISTS idx_msg_conv ON messages(conv_id, id)');
  $cols = array_column($c->query('PRAGMA table_info(conversations)')->fetchAll(), 'name');
  foreach (['discord' => 'TEXT', 'order_id' => "TEXT NOT NULL DEFAULT ''", 'link' => "TEXT NOT NULL DEFAULT ''"] as $k => $t) if (!in_array($k, $cols, true)) $c->exec("ALTER TABLE conversations ADD COLUMN $k $t");
  $c->exec('CREATE INDEX IF NOT EXISTS idx_conv_order ON conversations(order_id)');
  return $c;
}
function order_chat(array $o, bool $create): ?array {   // the chat of this order; null when there is none yet and $create is false
  global $SITE;
  $st = chat_db()->prepare('SELECT * FROM conversations WHERE order_id = ? ORDER BY created LIMIT 1'); $st->execute([(string)$o['id']]);
  $r = $st->fetch(); $st->closeCursor(); if (!$create) return $r ?: null;
  if (!preg_match('/^[a-f0-9]{16}$/', (string)($o['view_key'] ?? ''))) {   // orders from before client keys: make one, so the client can open the chat on the order page
    $o['view_key'] = bin2hex(random_bytes(8)); db()->prepare('UPDATE orders SET view_key = ? WHERE id = ?')->execute([$o['view_key'], $o['id']]);
  }
  if ($r) {   // a chat made before the order had its key links to the website chat: point it at the order page
    $link = track_link($o, $SITE) . '#chat';
    if ((string)($r['link'] ?? '') !== $link) { chat_db()->prepare('UPDATE conversations SET link = ? WHERE id = ?')->execute([$link, $r['id']]); $r['link'] = $link; }
    return $r;
  }
  $id = bin2hex(random_bytes(12)); $now = time();   // no visitor token: the client opens this chat only through the order page
  chat_db()->prepare('INSERT INTO conversations(id, token_hash, name, email, discord, page, created, updated, order_id, link) VALUES(?,?,?,?,?,?,?,?,?,?)')
    ->execute([$id, hash('sha256', random_bytes(32)), mb_substr(trim((string)$o['name']), 0, 60) ?: 'Client', (string)$o['email'], dc_user_of($o), 'Order ' . $o['id'], $now, $now, (string)$o['id'], track_link($o, $SITE) . '#chat']);
  $st->execute([(string)$o['id']]); $r = $st->fetch(); $st->closeCursor(); return $r ?: null;
}
function order_chat_post(string $conv, string $sender, string $body, string $agent = ''): void {
  $now = time(); $c = chat_db();
  $c->prepare('INSERT INTO messages(conv_id, sender, agent, body, created) VALUES(?,?,?,?,?)')->execute([$conv, $sender, $agent !== '' ? $agent : null, $body, $now]);
  $c->prepare($sender === 'visitor' ? "UPDATE conversations SET updated = ?, unread_admin = unread_admin + 1, status = 'open' WHERE id = ?"
                                    : 'UPDATE conversations SET updated = ?, unread_visitor = unread_visitor + 1 WHERE id = ?')->execute([$now, $conv]);
}
function order_chat_html(array $o, string $flash): string {   // the "Messages" box on the client's order page
  $cv = null; try { $cv = order_chat($o, false); } catch (Throwable $e) {}
  $rows = [];
  if ($cv) { $st = chat_db()->prepare("SELECT sender, agent, body, created FROM messages WHERE conv_id = ? AND sender IN ('admin','visitor') ORDER BY id DESC LIMIT 100"); $st->execute([$cv['id']]); $rows = array_reverse($st->fetchAll()); }
  $li = '';
  foreach ($rows as $m) {
    $mine = $m['sender'] === 'visitor';
    $txt = nl2br(h((string)$m['body']), false);
    if (!$mine) $txt = preg_replace('~https?://[^\s<]+~', '<a href="$0" target="_blank" rel="noopener nofollow">$0</a>', $txt);   // links only in Keiko's own messages
    $li .= '<li class="' . ($mine ? 'c' : 'k') . '"><span>' . ($mine ? 'You' : h((string)($m['agent'] ?: 'Keiko'))) . ' · <time data-t="' . (int)$m['created'] . '">' . date('M j', (int)$m['created']) . '</time></span><p>' . $txt . '</p></li>';
  }
  $note = ['sent' => 'Sent ✓ Keiko gets a notification and answers here. You get an email when she does.', 'empty' => '!Please write a message first.', 'wait' => '!Too many messages in a short time. Please wait a little, or message me on Discord.'][$flash] ?? '';
  return '<style>.chat{border:1px solid #fbd3e0;border-radius:14px;padding:14px 16px;margin:16px 0;background:#fffafc}.chat h2{margin:0 0 6px;font-size:18px;color:#c93a6a}'
    . '.cml{list-style:none;margin:10px 0;padding:0;display:flex;flex-direction:column;gap:8px;max-height:420px;overflow:auto}.cml li{max-width:88%;padding:8px 12px;border-radius:12px;background:#fff0f5}'
    . '.cml li.c{align-self:flex-end;background:#f3ecfa}.cml span{display:block;font-size:12px;color:#98546e;margin-bottom:2px}.cml p{margin:0;white-space:normal;overflow-wrap:anywhere}.cml a{color:#c93a6a}'
    . '.chat textarea{width:100%;box-sizing:border-box;border:1px solid #f3c2d3;border-radius:10px;padding:10px;font:inherit;font-size:16px;min-height:80px;resize:vertical}'
    . '.chat button{margin-top:8px;background:#c93a6a;color:#fff;border:0;border-radius:999px;padding:10px 22px;font-weight:bold;font-size:15px;cursor:pointer}.chat .ok{color:#2f8a4e;font-weight:bold}.chat .bad{color:#c0392b;font-weight:bold}</style>'
    . '<div class="chat" id="chat"><h2>Messages</h2>'
    . ($li !== '' ? '<ul class="cml">' . $li . '</ul>' : '<p class="muted">Questions about your order? Write to Keiko here. You get an email when she replies.</p>')
    . ($note !== '' ? '<p class="' . ($note[0] === '!' ? 'bad' : 'ok') . '">' . h(ltrim($note, '!')) . '</p>' : '')
    . '<form method="post" action="order-api.php?a=omsg"><input type="hidden" name="id" value="' . h((string)$o['id']) . '"><input type="hidden" name="k" value="' . h((string)$o['view_key']) . '">'
    . '<label for="cmT" class="muted" style="display:block;margin-bottom:4px">Your message</label><textarea id="cmT" name="text" maxlength="2000" required placeholder="Write to Keiko…"></textarea><button type="submit">Send</button></form></div>'
    . '<script>document.querySelectorAll(".cml time[data-t]").forEach(function(t){try{t.textContent=new Date(t.getAttribute("data-t")*1000).toLocaleString([],{month:"short",day:"numeric",hour:"2-digit",minute:"2-digit"})}catch(e){}});'
    . 'var L=document.querySelector(".cml");if(L)L.scrollTop=L.scrollHeight;</script>';
}
function pay_only_link(string $id, string $site): string {   // "pay" only, without the order key: for the FormSubmit backup copy, which goes through a third party (audit LAIN-11)
  return $site . 'order-api.php?' . http_build_query(['a' => 'pay', 'id' => $id, 'p' => pay_sig("payonly|$id")]);
}
function pay_link(array $o, string $site, $total = null): string {
  $l = pdf_link($o, $site, $total);
  return $l === '' ? '' : str_replace('a=pdf', 'a=pay', $l);
}
/* amount the client should pay now: plan share (50/50, 3x) on the first payment, otherwise what is left */
function is_3x(array $o): bool { return ($o['kind'] ?? '') !== 'custom' && (bool)preg_match('/3x|3×/iu', (string)($o['plan'] ?? '')); }
function inst_part(float $t): float { return $t > 0 ? ceil(round($t / 3 * 100, 6)) / 100 : 0.0; }
/* 3 payments (owner, 4 Dec 2026): after the 1st part, the 2nd and 3rd are billed only when Keiko presses "Bill next installment" in the admin
   (column `billed` = how much has been asked so far). Returns [part number, amount to bill, new billed total] for the next part. */
function inst_next(array $o): array {
  $t = round((float)$o['total'], 2); $paid = round((float)$o['paid'], 2); $p = inst_part($t);
  if ((int)($o['agreed_at'] ?? 0) > 0) {   // the price was changed (set_total): count the parts by what Keiko billed and split what is left over the parts still to come, so the plan still ends in 3 payments (owner, 28 Dec 2026)
    $b = round((float)($o['billed'] ?? 0), 2);
    if ($b > 0.004) {
      if ($b < $t - 0.004 && $paid + 0.01 < $b) return [2, round($b - $paid, 2), $b];   // installment 2 billed, not paid yet
      return [3, max(0.0, round($t - $paid, 2)), $t];   // installment 2 paid (or 3 billed): the rest
    }
    if ($paid + 0.01 < 2 * $p && abs($paid - $p) >= 0.015) {   // the 1st part was paid at the old price: parts 2 and 3 share the rest
      $target = min($t, round($paid + ceil(round(($t - $paid) / 2 * 100, 6)) / 100, 2));
      return [2, max(0.0, round($target - $paid, 2)), $target];
    }
  }
  $done = $p > 0 ? (int)floor(($paid + 0.01) / $p) : 0; $n = min(3, $done + 1);
  $target = $n >= 3 ? $t : min($t, round($p * $n, 2));
  return [$n, max(0.0, round($target - $paid, 2)), $target];
}
function pay_amount(array $o, $total = null): float {
  $t = round($total !== null ? (float)$total : (float)$o['total'], 2); $paid = (float)($o['paid'] ?? 0);
  if ($paid > 0 && is_3x($o)) return max(0.0, round(min($t, (float)($o['billed'] ?? 0)) - $paid, 2));   // only what Keiko billed
  if ($paid > 0) return max(0.0, round($t - $paid, 2));
  $plan = (string)($o['plan'] ?? '');   // same rule as the PDF invoice (order-pdf.php)
  $k = ($o['kind'] ?? '') === 'custom' ? 1 : (strpos($plan, '50/50') !== false ? 0.5 : (preg_match('/3x|3×/iu', $plan) ? 1 / 3 : 1));
  return $t > 0 ? ceil(round($t * $k * 100, 6)) / 100 : 0.0;
}
/* Security audit DAT-09 (24 Dec 2026): the "Invoice total $" Keiko sends becomes the order's own total, so the order page, the pay link,
   the PDF and the PayPal check all ask for that price (before, only the emailed link had it and the order page still asked the client's own price).
   The invoice shows the difference as one adjustment line. */
const ADJ_LINE = 'Adjustment (final price agreed together)';
function set_total(array $o, float $new): array {
  $lines = json_decode((string)($o['lines'] ?? ''), true);
  if (!is_array($lines) || !$lines) {   // older orders: the same lines the PDF shows for them
    $f = json_decode((string)($o['fields'] ?? ''), true) ?: [];
    $lines = ($o['kind'] ?? '') === 'custom'
      ? [['Custom commission (' . ($f['Usage'] ?? 'Personal') . ' use)', (float)($o['price'] ?? 0)], ['PayPal fee (13%)', (float)($o['tax'] ?? 0)]]
      : [[trim(($o['service'] ?? '') . ' - ' . ($o['package'] ?? ''), ' -'), round((float)$o['total'], 2)]];
  }
  $lines = array_values(array_filter($lines, function ($l) { return !(is_array($l) && ($l[0] ?? '') === ADJ_LINE); }));
  $base = round(array_sum(array_map(function ($l) { return is_array($l) ? (float)($l[1] ?? 0) : 0.0; }, $lines)), 2);
  if (abs($new - $base) >= 0.005) $lines[] = [ADJ_LINE, round($new - $base, 2)];
  $now = time();
  if (is_3x($o) && (float)($o['billed'] ?? 0) > 0.004 && (float)$o['billed'] >= (float)$o['total'] - 0.004) $o['billed'] = round($new, 2);   // 3 payments, the last part already billed: the new price joins it (no 4th payment)
  $o['lines'] = json_encode($lines, JSON_UNESCAPED_UNICODE); $o['total'] = round($new, 2); $o['agreed_at'] = $now;
  if ((float)($o['tax'] ?? 0) > 0) $o['tax'] = round($o['total'] - $o['total'] / (1 + TAX_RATE), 2);   // the agreed total includes the 13% fee, so the stamp card counts the price before it
  $o['due'] = pay_amount(array_merge($o, ['paid' => 0]));
  db()->prepare('UPDATE orders SET total = ?, tax = ?, due = ?, lines = ?, billed = ?, agreed_at = ?, updated = ? WHERE id = ?')->execute([$o['total'], (float)($o['tax'] ?? 0), $o['due'], $o['lines'], (float)($o['billed'] ?? 0), $now, $now, $o['id']]);
  admin_log('price', $o['id'] . ' total ' . number_format($o['total'], 2, '.', ''));
  return $o;
}
/* Once, when the first_ok_at column is added: for older orders, the moment their USD payments first reached what the order asked at that
   time. Orders whose price was changed are skipped (audit LAIN-13): only the last change is stored, so a payment made between two changes
   cannot be judged; at worst admin shows "paid less than asked" on such an order and Keiko checks PayPal. A Custom Inquiry is always
   checked against its current price, so it is skipped too. */
function first_ok_fill(PDO $pdo): void {
  $pq = $pdo->prepare("SELECT amount, created FROM payments WHERE order_id = ? AND currency = 'USD' ORDER BY created, rowid");
  $up = $pdo->prepare('UPDATE orders SET first_ok_at = ? WHERE id = ?');
  foreach ($pdo->query("SELECT id, kind, plan, total, lines, agreed_at FROM orders WHERE paid > 0 AND kind <> 'custom' AND agreed_at = 0")->fetchAll() as $o) {
    $t = (float)$o['total']; $ag = (int)$o['agreed_at']; $sum = 0.0;
    $need0 = pay_amount(['kind' => $o['kind'], 'plan' => $o['plan'], 'total' => round($t - adj_of((string)$o['lines']), 2), 'paid' => 0]);
    $need1 = pay_amount(['kind' => $o['kind'], 'plan' => $o['plan'], 'total' => $t, 'paid' => 0]);
    $pq->execute([$o['id']]);
    foreach ($pq->fetchAll() as $p) {
      $sum += (float)$p['amount']; $need = ($ag > 0 && (int)$p['created'] >= $ag) ? $need1 : $need0;
      if ($need > 0 && $sum + 0.01 >= $need) { $up->execute([(int)$p['created'], $o['id']]); break; }
    }
  }
}
function adj_of(string $lines): float {   // the "Adjustment (final price agreed together)" amount in an order's lines (0 when the price was never changed)
  $a = 0.0;
  foreach ((json_decode($lines, true) ?: []) as $l) if (is_array($l) && ($l[0] ?? '') === ADJ_LINE) $a += (float)($l[1] ?? 0);
  return round($a, 2);
}
/* Invoice lines from the order form, checked line by line against prices.json (the browser never sets a price).
   Returns [lines with server amounts, service names] or null when a line is unknown or its amount differs (old page or edited request). */
function check_lines(array $in): ?array {
  $P = json_decode((string)@file_get_contents(__DIR__ . '/prices.json'), true);
  if (!is_array($P)) return null;
  $out = []; $svcs = []; $pkgs = []; $cur = null; $itemSub = 0.0; $rushDone = false;
  foreach ($in as $l) {
    $lab = preg_replace('/^\+\s*/', '', trim((string)$l[0])); $amt = round((float)$l[1], 2);
    if (preg_match('/^(PayPal fee|Tax) \(13%\)/', $lab) || strpos($lab, NEWYEAR_LINE) === 0 || preg_match('/^(Christmas|Prize) code/', $lab)) continue;   // recomputed by the server
    $exp = null;
    foreach ($P as $sn => $sv) {   // "Service · Package" or "Service · Package × qty"
      if ($sn === '_status' || $sn === 'Custom Inquiry' || !is_array($sv) || strpos($lab, $sn . ' · ') !== 0) continue;
      $rest = substr($lab, strlen($sn) + 4); $q = 1;
      if (!empty($sv['qty']) && preg_match('/^(.*) × (\d{1,2})$/u', $rest, $m)) { $rest = $m[1]; $q = (int)$m[2]; }
      if ($q < 1 || $q > 50) continue;
      foreach ((array)($sv['packages'] ?? []) as $pk) if (is_array($pk) && (string)$pk[0] === $rest) { $exp = round((float)$pk[1] * $q, 2); break; }
      if ($exp !== null) { $cur = $sn; $svcs[] = $sn; $pkgs[] = $rest . ($q > 1 ? ' × ' . $q : ''); $itemSub = 0.0; $rushDone = false; break; }
    }
    if ($exp === null && $cur !== null && $lab === 'Rush delivery (+25%)' && !$rushDone) { $exp = round($itemSub * 0.25, 2); $rushDone = true; }
    elseif ($exp === null && $cur !== null && !$rushDone) {   // add-on of the service above: "Name" or "Name × q" (never after the rush line, so rush is 25% of the whole item)
      $nm = $lab; $q = 1;
      if (preg_match('/^(.*) × (\d{1,2})$/u', $lab, $m)) { $nm = $m[1]; $q = (int)$m[2]; }
      foreach ((array)($P[$cur]['addons'] ?? []) as $ad) if (is_array($ad) && ((string)$ad[0] === $lab || ((string)$ad[0] === $nm && $q >= 1 && $q <= 20))) { $exp = round((float)$ad[1] * ((string)$ad[0] === $lab ? 1 : $q), 2); break; }
    } else { if ($exp !== null) $itemSub = 0.0; }
    if ($exp === null || abs($exp - $amt) > 0.011) return null;
    if ($lab !== 'Rush delivery (+25%)') $itemSub = round($itemSub + $exp, 2);
    $out[] = [clean((string)$l[0], 120), $exp];
  }
  return $out ? [$out, $svcs, $pkgs] : null;
}
function order_pdf(array $o, $newTotal = null, bool $brief = false): string { require_once __DIR__ . '/order-pdf.php'; return ka_order_pdf($o, $newTotal, $brief); }
/* posts an order to Keiko's Discord: summary + the PDF (brief, invoice, Pay with PayPal link) + reference images. Returns the HTTP code. */
function discord_order(array $cfg, array $o, $newTotal = null, bool $resend = false): int {
  $hook = discord_hook($cfg);
  if ($hook === '') return 0;
  $fields = json_decode((string)$o['fields'], true) ?: []; $files = json_decode((string)$o['files'], true) ?: [];
  $safe = function ($s) { return str_replace(['@everyone', '@here'], ["@\u{200B}everyone", "@\u{200B}here"], (string)$s); };
  $f = function ($n, $v, $in = true) use ($safe) { return ['name' => $n, 'value' => $safe($v !== '' && $v !== null ? mb_substr((string)$v, 0, 1000) : '-'), 'inline' => $in]; };
  $total = $newTotal !== null ? round((float)$newTotal, 2) : (float)$o['total'];
  $payload = ['username' => 'KeikoArts Orders', 'allowed_mentions' => ['parse' => []], 'embeds' => [[
    'title' => ($resend ? '📄 Invoice PDF ' : ($o['kind'] === 'custom' ? '🧾 New custom order ' : '🎀 New order ')) . $o['id'],
    'description' => $safe(mb_substr((string)($fields['Details'] ?? '-'), 0, 1500)),
    'color' => 0xF2628F,
    'fields' => [
      $f('Service', trim(($o['service'] ?? '') . ' — ' . ($o['kind'] === 'custom' ? ($fields['Usage'] ?? 'Personal') . ' use' : ($o['package'] ?? '')), ' —')),
      $f('Total', money2($total) . ((float)($o['tax'] ?? 0) > 0 ? ' (incl. 13% PayPal fee)' : '')),
      $f('Plan', (string)$o['plan']),
      $f('Client', $o['name']), $f('Social', $o['discord']), $f('Email', $o['email']),
      $f('Deadline', $fields['Deadline'] ?? ''), $f('Files', (string)count($files)),
    ],
    'footer' => ['text' => '📄 PDF attached: confirm the details with the client, then send them the PDF · keikoartist.com/admin'],
  ]]];
  $up = []; $tmp = '';
  try {
    $pdf = order_pdf($o, $newTotal);
    $tmp = data_dir() . '/pdf-' . bin2hex(random_bytes(6)) . '.pdf';
    if (@file_put_contents($tmp, $pdf) !== false) $up[] = ['path' => $tmp, 'type' => 'application/pdf', 'name' => $o['id'] . '.pdf'];
  } catch (Throwable $e) { $payload['embeds'][0]['footer']['text'] = 'The PDF could not be created (' . mb_substr($e->getMessage(), 0, 80) . '). Download it from keikoartist.com/admin'; }
  $refs = [];
  if (!$resend && empty($o['files_removed'])) {
    $budget = 9 * 1024 * 1024 - ($tmp && is_file($tmp) ? (int)filesize($tmp) : 0); $dir = data_dir() . '/order-files/' . $o['id'];
    foreach ($files as $fl) {
      if (count($refs) >= 8) break;
      $p = $dir . '/' . basename((string)($fl['name'] ?? ''));
      if (!preg_match('#^image/(png|jpeg|gif|webp)$#', (string)($fl['type'] ?? '')) || !is_file($p)) continue;
      $sz = (int)filesize($p); if ($sz > $budget) continue;
      $budget -= $sz; $refs[] = ['path' => $p, 'type' => (string)$fl['type'], 'name' => basename($p)];
    }
  }
  $ok = function ($c) { return $c >= 200 && $c < 300; };
  $code = discord_post_files($hook, $payload, array_merge($up, $refs));
  if (!$ok($code) && $refs) $code = discord_post_files($hook, $payload, $up);   // too big for Discord? send the PDF alone
  if (!$ok($code)) $code = discord_post($hook, $payload);                       // last try: the summary only
  if ($tmp) @unlink($tmp);
  return $code;
}
/* runs $job after the answer has been sent to the browser (so the client doesn't wait for Discord) */
function after_response(callable $job): void {
  register_shutdown_function(function () use ($job) {
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) @set_time_limit(150);
    while (ob_get_level() > 0) @ob_end_flush();
    @flush();
    if (function_exists('litespeed_finish_request')) @litespeed_finish_request();
    elseif (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    try { $job(); } catch (Throwable $e) {}
  });
}

/* ---------- admin auth (same login/token as the chat inbox) ---------- */
function admin_pw(array $cfg): string { $h = (string)(settings()['admin_pw_hash'] ?? ''); return $h !== '' ? $h : trim((string)($cfg['chat_admin_password'] ?? '')); }   // same secret as chat-api.php (password set via "Forgot password?" wins)
function admin_key(array $cfg): string { return hash_hmac('sha256', 'keikoarts-admin-v1', admin_pw($cfg)); }
/* admin sessions (security audit 11 Dec 2026): tokens last 24 h and renew while Keiko uses the admin; "Log out" ends every session (sess_v) */
define('ADMIN_TTL', 3600);   // admin session ends after 1 hour without use (audit 23 Dec 2026, was 24 h); renewed while the admin is used; known devices need no new code
function admin_sig(array $cfg, string $exp): string { $v = (int)(settings()['sess_v'] ?? 1); return hash_hmac('sha256', $exp . '|v' . $v, admin_key($cfg)); }
function make_token(array $cfg): string { $exp = (string)(time() + ADMIN_TTL); return $exp . '.' . admin_sig($cfg, $exp); }
/* admin activity log (who did what, when, from which IP), outside the public folder; kept small */
function admin_log(string $act, string $detail = ''): void {
  $f = data_dir() . '/admin-log.txt';
  $line = json_encode(['t' => time(), 'ip' => ka_real_ip(), 'a' => mb_substr($act, 0, 40), 'd' => mb_substr($detail, 0, 120)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
  if (@filesize($f) > 400000) { $old = @file($f) ?: []; @file_put_contents($f, implode('', array_slice($old, -1500)), LOCK_EX); }
  @file_put_contents($f, $line, FILE_APPEND | LOCK_EX); @chmod($f, 0600);
}
function admin_check(array $cfg, string $t): void {
  if (!preg_match('/^(\d{10})\.([a-f0-9]{64})$/', $t, $m)) fail(401, 'login required');
  if ((int)$m[1] < time() || !hash_equals(admin_sig($cfg, $m[1]), $m[2])) fail(401, 'login required');
  if ((int)$m[1] - time() < ADMIN_TTL - 300 && !headers_sent()) header('X-Auth-Renew: ' . make_token($cfg));   // still active: a fresh 1 h token
}
function require_admin(array $cfg, array $in): void {
  if (strlen(admin_pw($cfg)) < 8) fail(401, 'login required');
  admin_check($cfg, (string)($_SERVER['HTTP_X_AUTH'] ?? ($in['_auth'] ?? '')));
}
function order_row(string $id): array {
  if (!preg_match(ORDER_ID_RE, $id)) fail(400, 'bad id');
  $st = db()->prepare('SELECT * FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch(); $st->closeCursor();
  if (!$o) fail(404, 'not found');
  return $o;
}

/* =================== backups (owner, 29 Dec 2026: back up keikoarts-data every week) =================== */
// Once a day (WIB) the cartremind tick copies orders.sqlite and chat.sqlite (VACUUM INTO: a consistent copy while the site runs),
// spins.csv and settings.json into keikoarts-data/backups/<date>/ (gzip; the last BACKUP_KEEP days are kept, outside the public folder).
// Every BACKUP_MAIL_DAYS days a short status email goes to Keiko's own Gmail. No files are attached: client data never sits in an
// inbox (owner, 29 Dec 2026, security audit DAT-05: "Tanpa lampiran"). The email is tried once a day: a failed one is tried again
// the next day and Discord hears about it.
const BACKUP_KEEP = 14;
const BACKUP_MAIL_DAYS = 7;
function backup_state(): array { $j = json_decode((string)@file_get_contents(data_dir() . '/backups/state.json'), true); return is_array($j) ? $j : []; }
function backup_save_state(array $s): void { @file_put_contents(data_dir() . '/backups/state.json', json_encode($s), LOCK_EX); }
function backup_gz(string $src, string $dst): bool {   // gzip in 1 MB steps, so a big file never sits in memory
  $in = @fopen($src, 'rb'); if (!$in) return false;
  $out = @gzopen("$dst.part", 'wb6'); if (!$out) { fclose($in); return false; }
  $ok = true;
  while ($ok && !feof($in)) { $b = fread($in, 1048576); if ($b === false || ($b !== '' && gzwrite($out, $b) === false)) $ok = false; }
  fclose($in); $ok = gzclose($out) && $ok;
  if ($ok && @rename("$dst.part", $dst)) { @chmod($dst, 0600); return true; }
  @unlink("$dst.part"); return false;
}
function backup_sqlite(string $src, string $dst): bool {   // consistent copy of a live SQLite database (WAL included), then gzip
  if (!is_file($src)) return true;   // nothing saved yet, nothing to copy
  $tmp = "$dst.tmp"; @unlink($tmp);
  try {
    $p = new PDO('sqlite:' . $src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $p->exec('PRAGMA busy_timeout=4000');
    $p->exec('VACUUM INTO ' . $p->quote($tmp));
    $p = null;
  } catch (Throwable $e) { @unlink($tmp); error_log('backup ' . basename($src) . ': ' . $e->getMessage()); return false; }
  $ok = backup_gz($tmp, $dst); @unlink($tmp); return $ok;
}
function backup_make(string $day): array {   // today's copy in backups/<day>/, then old days are removed
  $src = data_dir(); $root = "$src/backups"; $dir = "$root/$day";
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return ['ok' => false, 'err' => 'could not create the backup folder'];
  $ok = backup_sqlite("$src/orders.sqlite", "$dir/orders.sqlite.gz");
  $ok = backup_sqlite("$src/chat.sqlite", "$dir/chat.sqlite.gz") && $ok;
  if (is_file("$src/spins.csv")) $ok = backup_gz("$src/spins.csv", "$dir/spins.csv.gz") && $ok;
  if (is_file("$src/settings.json")) { $ok = @copy("$src/settings.json", "$dir/settings.json") && $ok; @chmod("$dir/settings.json", 0600); }   // stays on the server, never emailed
  $days = array_values(array_filter(scandir($root) ?: [], function ($n) { return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $n); }));
  sort($days);
  foreach (array_slice($days, 0, max(0, count($days) - BACKUP_KEEP)) as $old) rrmdir("$root/$old");
  $bytes = 0; foreach (glob("$dir/*.gz") ?: [] as $f) $bytes += (int)filesize($f);
  return ['ok' => $ok, 'err' => $ok ? '' : 'a file could not be copied (see the PHP error log)', 'bytes' => $bytes];
}
function backup_counts(): string {   // "12 orders, 40 chats" for the email subject
  $o = 0; $c = 0;
  try { $o = (int)db()->query('SELECT COUNT(*) FROM orders')->fetchColumn(); } catch (Throwable $e) {}
  try { if (is_file(data_dir() . '/chat.sqlite')) $c = (int)chat_db()->query('SELECT COUNT(*) FROM conversations')->fetchColumn(); } catch (Throwable $e) {}
  return "$o order" . ($o === 1 ? '' : 's') . ", $c chat" . ($c === 1 ? '' : 's');
}
function backup_mail(string $day): array {   // a short status email to Keiko's own Gmail; the files stay on the server (DAT-05)
  $c = smtp_cfg(); if (!$c) return ['ok' => false, 'err' => 'Gmail is not set up in admin Settings'];
  $dir = data_dir() . "/backups/$day"; $size = 0; $list = ''; $tl = '';
  foreach (['orders.sqlite.gz' => 'orders', 'chat.sqlite.gz' => 'website and order chats', 'spins.csv.gz' => 'spin wheel prize codes'] as $f => $what) {
    if (!is_file("$dir/$f")) continue;
    $size += (int)filesize("$dir/$f");
    $list .= '<li><b>' . htmlspecialchars($f) . '</b>: ' . htmlspecialchars($what) . '</li>'; $tl .= "- $f: $what\n";
  }
  if ($tl === '') return ['ok' => false, 'err' => 'no backup files'];
  $mb = $size >= 1048576 ? number_format($size / 1048576, 1) . ' MB' : max(1, (int)round($size / 1024)) . ' KB';
  $lead = "Your automatic backup of keikoartist.com is saved on the server ($mb) in the folder keikoarts-data/backups/$day, outside the website. Client data is never attached to emails, so it does not sit in your inbox.";
  $keep = 'The server keeps the last ' . BACKUP_KEEP . ' days. Passwords, App Passwords and webhook links stay on the server too.';
  $how = 'To restore: download the files from that folder with cPanel File Manager and give them to Claude Code (or unzip them and upload orders.sqlite / chat.sqlite into keikoarts-data). To keep a copy of your own in case the hosting ever loses its data, download that folder to your computer now and then.';
  $html = '<p>' . htmlspecialchars($lead) . '</p><ul>' . $list . '</ul><p>' . htmlspecialchars($keep) . '</p><p>' . htmlspecialchars($how) . '</p>';
  $text = "$lead\n\n$tl\n$keep\n\n$how\n";
  if (!mail_ok('remind', false)) return ['ok' => false, 'err' => 'the daily email limit is reached'];
  $ok = send_mail($c[0], "KeikoArts backup saved $day (" . backup_counts() . ')', $html, $text, '', []);
  return ['ok' => $ok, 'err' => $ok ? '' : (string)($GLOBALS['mail_err'] ?? 'Gmail did not accept the email')];
}
function backup_warn(string $text): void {
  global $cfg; $hook = discord_hook(is_array($cfg) ? $cfg : []);
  if ($hook !== '') discord_post($hook, ['username' => 'KeikoArts', 'allowed_mentions' => ['parse' => []], 'content' => $text]);
}
function backup_tick(bool $now = false): array {   // $now: admin "Back up now" (a fresh copy and its status email at once)
  $root = data_dir() . '/backups';
  if (!is_dir($root) && !@mkdir($root, 0700, true)) return ['made' => false, 'err' => 'could not create the backup folder'];
  $lk = @fopen("$root/.lock", 'c');
  if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) { if ($lk) fclose($lk); return ['busy' => true]; }   // another request is making the copy
  try {
    $st = backup_state(); $day = date('Y-m-d'); $t = time(); $r = [];
    if ($now) { $st['now_n'] = (($st['now_day'] ?? '') === $day ? (int)($st['now_n'] ?? 0) : 0) + 1; $st['now_day'] = $day; }   // admin presses a day (limit in backup_now)
    if ($now || ($st['day'] ?? '') !== $day) {
      $m = backup_make($day);
      $st = array_merge($st, ['day' => $day, 'at' => $t, 'ok' => $m['ok'], 'bytes' => $m['bytes'] ?? 0, 'err' => $m['err']]);
      $r['made'] = $m['ok']; if (!$m['ok']) $r['err'] = $m['err'];
      if (!$m['ok'] && !$now && ($st['warned'] ?? '') !== $day) { $st['warned'] = $day; backup_warn('⚠️ The daily backup of the website data failed today: ' . $m['err'] . '. Orders still work; the next try is tomorrow.'); }
    }
    $due = $now || empty($st['mailed']) || $t - (int)$st['mailed'] >= BACKUP_MAIL_DAYS * 86400 - 3600;
    if ($due && !empty($st['ok']) && ($now || ($st['mail_try'] ?? '') !== $day)) {
      $st['mail_try'] = $day; backup_save_state($st);   // saved before sending: one try a day, never one every tick
      $m = backup_mail($day);
      if ($m['ok']) { $st['mailed'] = $t; $st['mail_err'] = ''; }
      else { $st['mail_err'] = $m['err']; if (!$now) backup_warn('⚠️ The weekly backup status email to your Gmail failed: ' . $m['err'] . '. The server still keeps daily copies; the email is tried again tomorrow.'); }
      $r['mailed'] = $m['ok']; if (!$m['ok']) $r['mail_err'] = $m['err'];
    }
    backup_save_state($st);
    return $r;
  } finally { flock($lk, LOCK_UN); fclose($lk); }
}


try {
/* =================== public: health check (upload limits) =================== */
if (($_GET['a'] ?? '') === 'ping') {
  if (!empty($_GET['defer'])) { rate_limit('defer:' . client_ip(), 10, 3600); after_response(function () { usleep(3000000); }); }   // self-test: the answer must arrive before this 3 s job ends
  if (!empty($_GET['pdf'])) rate_limit('pingpdf:' . client_ip(), 10, 3600);
  jout(200, ['gd' => function_exists('imagecreatefromstring'), 'gd_webp' => function_exists('imagecreatefromwebp'),   // audit 23 Dec 2026: no PHP version or server limits in this public answer
             'pdf' => !empty($_GET['pdf']) ? (function () { try { $s = order_pdf(['id' => 'INV-0000-0000', 'kind' => 'custom', 'name' => 'Test Ünïcode 名前', 'discord' => 'test', 'email' => '', 'service' => 'Custom Inquiry', 'package' => '', 'plan' => 'Full payment', 'price' => 100, 'tax' => 13, 'total' => 113, 'due' => 113, 'created' => time(), 'files' => '[]', 'fields' => json_encode(['Details' => "Line one ♡ 🎀\nCafé – “quotes”", 'Usage' => 'Personal'])]); return substr($s, 0, 5) === '%PDF-' ? strlen($s) : 'bad output'; } catch (Throwable $e) { return 'error: ' . $e->getMessage(); } })() : null,
             'php_supported' => PHP_VERSION_ID >= 80100, 'sqlite' => in_array('sqlite', PDO::getAvailableDrivers(), true), 'data_writable' => is_writable(data_dir()),
             'backup_ok' => (function () { $b = backup_state(); return !empty($b['ok']) && time() - (int)($b['at'] ?? 0) < 2 * 86400; })(),   // yes/no only: a copy in the last 2 days
             'backup_mailed' => (function () { $b = backup_state(); return time() - (int)($b['mailed'] ?? 0) < (BACKUP_MAIL_DAYS + 1) * 86400; })(),
             'discord_set' => discord_hook($cfg) !== '',   // yes/no only, never the link
             'discord_reachable' => !empty($_GET['net']) ? (function () { rate_limit('net:' . client_ip(), 5, 3600); if (!function_exists('curl_init')) return 'no curl';
                 $ch = curl_init('https://discord.com/api/v10/gateway'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4]);
                 curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $e = curl_error($ch); curl_close($ch); return $c ? "HTTP $c" : "failed: $e"; })() : null,
             'mail_set' => (bool)smtp_cfg(),
             'smtp_gmail' => !empty($_GET['net']) ? (function () { $e = 0; $m = ''; $fp = @fsockopen('ssl://smtp.gmail.com', 465, $e, $m, 6); if (!$fp) return "blocked ($e $m)"; $l = (string)fgets($fp, 200); fclose($fp); return 'open ' . substr(trim($l), 0, 3); })() : null,
             'paypal_reachable' => !empty($_GET['net']) && function_exists('curl_init') ? (function () {
                 $ch = curl_init('https://ipnpb.paypal.com/cgi-bin/webscr'); curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'cmd=_notify-validate', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 6]);
                 $r = trim((string)curl_exec($ch)); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $e = curl_error($ch); curl_close($ch); return $c ? "HTTP $c " . substr($r, 0, 12) : "failed: $e"; })() : null]);
}

/* =================== public: invoice PDF from a private link =================== */
if (($_GET['a'] ?? '') === 'pdf') {
  rate_limit('pdf:' . client_ip(), 60, 3600);
  $nf = function () { http_response_code(404); page('Invoice not found', '<h1>Invoice not found</h1><p>Please check the link, or email me.</p>'); };
  $id = (string)($_GET['id'] ?? ''); $k = (string)($_GET['k'] ?? '');
  if (!preg_match(ORDER_ID_RE, $id) || !preg_match('/^[a-f0-9]{16}$/', $k)) $nf();
  $st = db()->prepare('SELECT * FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch(); $st->closeCursor();
  if (!$o || !hash_equals((string)$o['view_key'], $k)) $nf();
  $t = null;
  if (isset($_GET['t'])) {
    $tv = (string)$_GET['t'];
    $sg = (string)($_GET['s'] ?? '');
    if (!preg_match('/^\d{1,6}\.\d{2}$/', $tv)) $nf();
    if (hash_equals(pay_sig("$id|$tv"), $sg)) $t = (float)$tv;   // total set by Keiko in the admin
    elseif (hash_equals(substr(hash_hmac('sha256', "$id|$tv", $k), 0, 16), $sg)) { if ((float)$tv >= (float)$o['total'] - 0.004) $t = (float)$tv; }   // old link (view-key signed, before 11 Dec 2026): never lowers the price (audit 23 Dec: a lower one made a server-signed $1 pay link)
    else $nf();
  }
  try { $pdf = order_pdf($o, $t); } catch (Throwable $e) { http_response_code(500); page('Sorry', '<h1>Sorry</h1><p>The invoice could not be opened right now. Please try again in a minute.</p>'); }
  header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="KeikoArts-' . $id . '.pdf"');
  header('Content-Length: ' . strlen($pdf)); header('X-Robots-Tag: noindex');
  echo $pdf; exit;
}

/* =================== public: "Pay with PayPal" link from the invoice (PDF / email) =================== */
if (($_GET['a'] ?? '') === 'pay') {
  rate_limit('pay:' . client_ip(), 60, 3600);
  $nf = function () { http_response_code(404); page('Invoice not found', '<h1>Invoice not found</h1><p>Please check the link, or email me.</p>'); };
  $id = (string)($_GET['id'] ?? ''); $k = (string)($_GET['k'] ?? ''); $po = (string)($_GET['p'] ?? '');
  $payOnly = $k === '' && preg_match(ORDER_ID_RE, $id) && preg_match('/^[a-f0-9]{16}$/', $po) && hash_equals(pay_sig("payonly|$id"), $po);   // pay_only_link(): pays what the order asks now, opens nothing else
  if (!preg_match(ORDER_ID_RE, $id) || (!$payOnly && !preg_match('/^[a-f0-9]{16}$/', $k))) $nf();
  $st = db()->prepare('SELECT * FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch(); $st->closeCursor();
  if (!$o || (!$payOnly && !hash_equals((string)$o['view_key'], $k)) || ($payOnly && ($o['kind'] ?? '') === 'shop')) $nf();
  $t = null;
  if (isset($_GET['t']) && !$payOnly) {
    $tv = (string)$_GET['t'];
    $sg = (string)($_GET['s'] ?? '');
    if (!preg_match('/^\d{1,6}\.\d{2}$/', $tv)) $nf();
    if (hash_equals(pay_sig("$id|$tv"), $sg)) $t = (float)$tv;   // total set by Keiko in the admin
    elseif (hash_equals(substr(hash_hmac('sha256', "$id|$tv", $k), 0, 16), $sg)) { if ((float)$tv >= (float)$o['total'] - 0.004) $t = (float)$tv; }   // old link (view-key signed): never lowers the price
    else $nf();
  }
  if (($o['kind'] ?? '') === 'custom' && !(int)($o['approved'] ?? 0) && !((float)$o['paid'] > 0)) page('Not ready yet', '<h1>Your invoice is not ready yet ♡</h1><p>I am checking your idea and price for ' . htmlspecialchars($id) . '. You get an email with the invoice and the PayPal link within 6 hours.</p>', true);
  if (in_array($o['status'], ['cancelled'], true)) page('Order cancelled', '<h1>This order was cancelled</h1><p>No payment is needed. Questions? Just reply to my email.</p>', true);
  $amt = pay_amount($o, $t);
  if ($amt <= 0 && is_3x($o) && (float)$o['paid'] < (float)$o['total'] - 0.004) page('Nothing to pay right now', '<h1>Nothing to pay right now ♡</h1><p>Your installment for ' . htmlspecialchars($id) . ' is paid. I email you the link for the next part when it is due.</p>', true);
  if ($amt <= 0) page('Already paid', '<h1>Already paid ♡</h1><p>Thank you! This invoice (' . htmlspecialchars($id) . ') is fully paid.</p>', true);
  $url = paypal_link($amt, $id, order_label($o) . ((float)$o['paid'] > 0 ? (is_3x($o) ? ', installment ' . inst_next($o)[0] . ' of 3' : ', remaining balance') : ''), $SITE, (string)$o['view_key'], (float)$o['paid'], ($o['kind'] ?? '') === 'shop' ? track_link($o, $SITE) . '&paid=1' : '');
  if ($url === '') page('Sorry', '<h1>Sorry</h1><p>Online payment is not available right now. Please reply to my email and I will help you.</p>', true);
  header('Location: ' . $url, true, 302); exit;
}

/* =================== public: background upload of reference files, in pieces =================== */
if (($_GET['a'] ?? '') === 'upload') {
  rate_limit('up:' . client_ip(), 900, 3600);
  $tok = (string)($_POST['token'] ?? ''); $fid = (string)($_POST['fid'] ?? '');
  if (!preg_match('/^[a-f0-9]{32}$/', $tok) || !preg_match('/^[a-f0-9]{16}$/', $fid)) fail(400, 'Upload failed (bad request).');
  $name = clean((string)($_POST['name'] ?? 'file'), 80); $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  if (!in_array($ext, ALLOWED_EXT, true)) fail(400, 'This file type is not allowed. Please use images, PDF, PSD or CLIP files.');
  $size = (int)($_POST['size'] ?? 0); $offset = (int)($_POST['offset'] ?? -1);
  if ($size < 1 || $size > MAX_UPLOAD_FILE) fail(400, 'This file is too big (max ' . (MAX_UPLOAD_FILE >> 20) . ' MB). Please paste a link to it instead.');
  $c = $_FILES['chunk'] ?? null;
  if (!is_array($c) || !isset($c['error']) || is_array($c['error']) || $c['error'] !== UPLOAD_ERR_OK || (int)$c['size'] > UPLOAD_CHUNK_MAX) jout(422, ['error' => 'chunk failed, retry']);
  if ($offset < 0 || $offset + (int)$c['size'] > $size) fail(400, 'Upload failed (bad piece).');
  $dir = data_dir() . '/tmp-uploads/' . $tok;
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) fail(500, 'Upload failed (storage).');
  // at most 300 MB of reference uploads a day from one connection (security audit 11 Dec 2026: the hosting space could be filled)
  if (!upload_quota_take((int)$c['size'])) fail(429, 'Too many uploads today. Please paste links to your references instead, or message me on Discord.');
  $used = 0;
  foreach (glob("$dir/*") ?: [] as $p) { $bn = basename($p); if (substr($bn, -5) !== '.json' && substr($bn, -5) !== '.part' && strpos($bn, $fid) !== 0) $used += (int)@filesize($p); }
  if ($used + $size > MAX_ORDER_UPLOAD) fail(400, 'Your reference files are over ' . (MAX_ORDER_UPLOAD >> 20) . ' MB in total. Please paste links for the rest.');
  $part = "$dir/$fid.part"; clearstatcache();
  if (is_file("$dir/$fid.json")) jout(200, ['received' => $size, 'done' => true]);
  $cur = is_file($part) ? (int)filesize($part) : 0;
  if ($offset > $cur) jout(409, ['error' => 'out of order', 'received' => $cur]);
  $fh = @fopen($part, 'c+b'); $in = @fopen($c['tmp_name'], 'rb');
  if (!$fh || !$in) fail(500, 'Upload failed (storage).');
  ftruncate($fh, $offset); fseek($fh, $offset); stream_copy_to_stream($in, $fh); fclose($in); fclose($fh);
  clearstatcache(); $now = (int)filesize($part); $done = $now >= $size;
  if ($done && !file_sig_ok($part, $ext)) { @unlink($part); fail(400, 'This file does not look like a real .' . $ext . ' file. Please send the original image, PDF, PSD or CLIP file.'); }
  if ($done) { @rename($part, "$dir/$fid.$ext"); @file_put_contents("$dir/$fid.json", json_encode(['name' => $name, 'size' => $now, 'ext' => $ext])); }
  @touch($dir);
  if (mt_rand(1, 40) === 1) cleanup_tmp();
  jout(200, ['received' => $now, 'done' => $done]);
}

/* =================== public: client removed a reference file =================== */
if (($_GET['a'] ?? '') === 'unupload') {
  $tok = (string)($_POST['token'] ?? ''); $fid = (string)($_POST['fid'] ?? '');
  if (!preg_match('/^[a-f0-9]{32}$/', $tok) || !preg_match('/^[a-f0-9]{16}$/', $fid)) fail(400, 'bad request');
  foreach (glob(data_dir() . "/tmp-uploads/$tok/$fid.*") ?: [] as $p) @unlink($p);
  jout(200);
}

/* =================== public: PayPal tells us about a payment (IPN) =================== */
if (($_GET['a'] ?? '') === 'ipn') {
  $raw = file_get_contents('php://input', false, null, 0, 20000) ?: '';
  $log = function (int $ok, string $note) { try { $d = db(); $d->prepare('INSERT INTO ipn_log(created, ok, note) VALUES(?,?,?)')->execute([time(), $ok, mb_substr($note, 0, 500)]); $d->exec('DELETE FROM ipn_log WHERE id NOT IN (SELECT id FROM ipn_log ORDER BY id DESC LIMIT 300)'); } catch (Throwable $e) {} };
  if ($raw === '' || !function_exists('curl_init')) { $log(0, 'empty request or no curl'); http_response_code(200); exit; }
  $ch = curl_init('https://ipnpb.paypal.com/cgi-bin/webscr');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'cmd=_notify-validate&' . $raw, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => ['Connection: Close', 'User-Agent: KeikoArts-IPN']]);
  $res = trim((string)curl_exec($ch)); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  parse_str($raw, $p);
  $id = (string)($p['item_number'] ?? ''); $txn = (string)($p['txn_id'] ?? ''); $ps = (string)($p['payment_status'] ?? '');
  if ($res !== 'VERIFIED') { $log(0, "not verified by PayPal (HTTP $code " . substr($res, 0, 20) . ") $id $txn $ps"); http_response_code(200); exit; }
  $me = strtolower(PAYPAL_EMAIL);
  if (strtolower((string)($p['receiver_email'] ?? '')) !== $me && strtolower((string)($p['business'] ?? '')) !== $me) { $log(0, "payment to another receiver $id $txn"); http_response_code(200); exit; }
  $st = db()->prepare('SELECT * FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch(); $st->closeCursor();
  if (!$o || $txn === '') { $log(0, "no matching order ($id) $txn $ps"); http_response_code(200); exit; }
  if (!in_array($ps, ['Completed', 'Refunded', 'Reversed', 'Canceled_Reversal'], true)) { $log(1, "status $ps for $id ($txn)"); http_response_code(200); exit; }
  $db = db(); $amt = round((float)($p['mc_gross'] ?? 0), 2); $cur = (string)($p['mc_currency'] ?? '');
  $ins = $db->prepare('INSERT OR IGNORE INTO payments(txn_id, order_id, amount, currency, payer, status, created) VALUES(?,?,?,?,?,?,?)');
  $ins->execute([$txn, $id, $amt, $cur, mb_substr((string)($p['payer_email'] ?? ''), 0, 120), $ps, time()]);
  if ($ins->rowCount() === 0) { $log(1, "duplicate notice $txn"); http_response_code(200); exit; }
  $sum = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE order_id = ? AND currency = 'USD'"); $sum->execute([$id]); $paid = round((float)$sum->fetchColumn(), 2); $sum->closeCursor();
  // how much was asked: the signed amount from our pay link, else what the order says is due now
  $exp = null; $cu = explode('|', (string)($p['custom'] ?? ''));
  $def = pay_amount(array_merge($o, ['paid' => 0]));   // first payment the order itself asks for (plan share)
  if (count($cu) === 3 && preg_match('/^\d{1,6}\.\d{2}$/', $cu[0]) && preg_match('/^\d{1,6}\.\d{2}$/', $cu[1])) {
    if (hash_equals(pay_sig("exp|$id|{$cu[0]}|{$cu[1]}"), $cu[2])) $exp = (float)$cu[0] + (float)$cu[1];   // signed by the server only
    elseif (hash_equals(substr(hash_hmac('sha256', "exp|$id|{$cu[0]}|{$cu[1]}", (string)$o['view_key']), 0, 16), $cu[2])) $exp = max((float)$cu[0] + (float)$cu[1], $def);   // old link: never below the order
  }
  if ($exp === null) $exp = $def;
  if ((int)($o['agreed_at'] ?? 0) > 0 && $exp < $def - 0.004) $exp = $def;   // DAT-09: a link made before Keiko set the price (lower amount) never marks the order paid
  $full = $cur === 'USD' && $paid + 0.01 >= $exp;
  $hold = $ps === 'Completed' && $full && ($o['kind'] ?? '') === 'custom' && !(int)($o['approved'] ?? 0);   // paid with a hand-made PayPal link before Keiko agreed the price
  $status = ($ps === 'Completed' && $o['status'] === 'new' && $full && !$hold) ? 'paid' : $o['status'];
  $okNow = $ps === 'Completed' && $full && !$hold;   // the payments are enough for what the order asks right now: remembered once (admin "paid less than asked", audit LAIN-12)
  $db->prepare('UPDATE orders SET paid = ?, status = ?, updated = ?, first_ok_at = CASE WHEN first_ok_at > 0 THEN first_ok_at ELSE ? END WHERE id = ?')->execute([$paid, $status, time(), $okNow ? time() : 0, $id]);
  $log(1, "$ps $amt $cur for $id ($txn)" . ($ps === 'Completed' && !$full ? " LOW, expected $exp" : '') . ($hold ? ' HELD (custom, price not agreed)' : ''));
  $hook = discord_hook($cfg);
  if ($hook) discord_post($hook, ['username' => 'KeikoArts Orders', 'allowed_mentions' => ['parse' => []], 'embeds' => [[
    'title' => ($ps === 'Completed' ? ($hold ? '⚠️ Payment before the price was agreed, please check · ' : ($full ? '💰 Payment received · ' : '⚠️ Payment too low, please check · ')) : '↩️ Payment ' . strtolower($ps) . ' · ') . $id,
    'description' => money2($amt) . " $cur" . ($cur !== 'USD' ? ' (not USD, please check)' : '') . ' via PayPal', 'color' => $ps === 'Completed' ? 0x1D9A55 : 0xC22B52,
    'fields' => [['name' => 'Client', 'value' => (string)($o['name'] ?: '-'), 'inline' => true], ['name' => 'Paid so far', 'value' => money2($paid) . ' of ' . money2((float)$o['total']), 'inline' => true],
                 ['name' => 'Status', 'value' => $hold ? 'NOT marked paid: this Custom Inquiry was paid before you sent its invoice. Check the price; set the status by hand or refund.' : ($status === 'paid' ? 'Marked Paid ✓' : ($ps === 'Completed' && !$full ? 'NOT marked paid: expected ' . money2($exp) . ' USD' : $status)), 'inline' => false]],
    'footer' => ['text' => 'keikoartist.com/admin → Orders']]]]);
  stamp_update($cfg, [(string)$o['email'], (string)($o['ref_email'] ?? '')], $SITE);
  if (($o['kind'] ?? '') === 'shop' && $ps === 'Completed' && $full) { try { $o['paid'] = $paid; shop_deliver($o, $cfg, $SITE); } catch (Throwable $e) { $log(0, 'shop delivery failed: ' . $e->getMessage()); } }
  http_response_code(200); exit;
}

/* =================== public: the client checks whether their invoice is paid =================== */
if (($_GET['a'] ?? '') === 'status') {
  rate_limit('status:' . client_ip(), 120, 3600);
  $id = (string)($_POST['id'] ?? ''); $key = (string)($_POST['key'] ?? '');
  if (!preg_match(ORDER_ID_RE, $id) || !preg_match('/^[a-f0-9]{16}$/', $key)) fail(400, 'bad request');
  $st = db()->prepare('SELECT status, paid, due, total, view_key FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch();
  if (!$o || !hash_equals((string)$o['view_key'], $key)) fail(404, 'not found');
  jout(200, ['status' => $o['status'], 'paid' => (float)$o['paid'], 'due' => (float)$o['due'], 'total' => (float)$o['total']]);
}


/* =================== public: "Email me my cart" (like Etsy): the cart by email now + one reminder a day later =================== */
function cart_mail_html(array $c, string $site, bool $reminder): array {
  $items = json_decode((string)$c['items'], true) ?: []; $url = $site . '?cart=' . $c['token'];
  $rows = ''; $txt = '';
  foreach ($items as $it) {
    $rows .= '<tr><td style="padding:6px 16px 6px 0"><b>' . h((string)$it['svc']) . '</b><br><span style="color:#a8607a;font-size:13px">' . h(implode(' · ', array_map(function ($l) { return preg_replace('/^\+ /', '', (string)$l[0]); }, $it['lines']))) . '</span></td><td align="right" valign="top" style="padding:6px 0">' . money2((float)$it['sub']) . '</td></tr>';
    $txt .= '- ' . $it['svc'] . ': ' . money2((float)$it['sub']) . "\n";
  }
  $sub = round((float)$c['total'] / (1 + TAX_RATE), 2);
  $head = $reminder ? 'Still thinking about your commission? ♡' : 'Here is your KeikoArts cart ♡';
  $intro = $reminder ? 'Your cart is saved. Slots are limited, and every commission is done within 3 weeks.' : 'You asked for your cart by email. Open it any time to check out, on any device.';
  $html = '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px;line-height:1.55"><h2 style="color:#f2628f;margin:0 0 8px">' . $head . '</h2><p>' . $intro . '</p>'
        . '<table cellspacing="0" style="border-collapse:collapse;font-size:14px;min-width:280px">' . $rows
        . '<tr><td style="padding:8px 16px 4px 0;border-top:1px solid #fbd3e0">Subtotal + 13% PayPal fee</td><td align="right" style="border-top:1px solid #fbd3e0;padding-top:8px"><b>' . money2((float)$c['total']) . '</b></td></tr></table>'
        . '<p style="margin:18px 0"><a href="' . h($url) . '" style="display:inline-block;background:#c93a6a;color:#fff;font-weight:bold;text-decoration:none;padding:12px 22px;border-radius:999px">Open my cart</a></p>'
        . '<p>Questions first? Reply to this email or message me on Discord: <a href="' . DISCORD_USER . '">' . DISCORD_USER . '</a></p>'
        . '<p style="color:#a8607a;font-size:12px">' . ($reminder ? 'This was the only reminder. Your email is deleted after 14 days.' : 'I send one reminder tomorrow, nothing else. Your email is deleted after 14 days.') . '</p><p>— Keiko, KeikoArts</p></div>';
  $text = "$head\n\n$intro\n\n{$txt}Total incl. 13% PayPal fee: " . money2((float)$c['total']) . "\n\nOpen my cart: $url\n\nQuestions? Reply to this email or message me on Discord: " . DISCORD_USER . "\n\n" . ($reminder ? 'This was the only reminder.' : 'I send one reminder tomorrow, nothing else.') . " Your email is deleted after 14 days.\n\n— Keiko, KeikoArts";
  return [$reminder ? 'Your KeikoArts cart is waiting ♡' : 'Your KeikoArts cart', $html, $text];
}
/* =================== VTuber assets shop (owner, 4 Dec 2026: $0.90 each, the zip unlocks after payment) ===================
   Catalog: shop.json (public: names, prices, images). Paid files: keikoarts-data/shop/<id>.zip, uploaded by Keiko in admin (never in git).
   Checkout makes an order (kind 'shop', id ASSET-MMDD-NNNN) -> PayPal -> IPN marks it paid -> shop_deliver() emails private download links
   and the order page lists them. No stamps, no queue entry, no review form for shop orders. */
function shop_items(): array {
  static $m = null; if ($m !== null) return $m;
  $j = json_decode((string)@file_get_contents(__DIR__ . '/shop.json'), true) ?: []; $m = [];
  foreach ((array)($j['items'] ?? []) as $it) if (preg_match('/^[a-z0-9-]{2,40}$/', (string)($it['id'] ?? '')) && (float)($it['price'] ?? 0) > 0) $m[$it['id']] = ['name' => (string)$it['name'], 'price' => round((float)$it['price'], 2)];
  return $m;
}
function shop_file(string $sid): string { return data_dir() . '/shop/' . $sid . '.zip'; }
function shop_ids(array $o): array { $f = json_decode((string)$o['fields'], true) ?: []; return array_values(array_filter(explode(',', (string)($f['Asset IDs'] ?? '')), function ($x) { return isset(shop_items()[$x]); })); }
function shop_paid(array $o): bool { return ($o['kind'] ?? '') === 'shop' && (float)$o['total'] > 0 && (float)$o['paid'] + 0.01 >= (float)$o['total'] && $o['status'] !== 'cancelled'; }
function shop_link(array $o, string $sid, string $site): string { return $site . 'order-api.php?a=sdl&id=' . rawurlencode((string)$o['id']) . '&k=' . $o['view_key'] . '&s=' . rawurlencode($sid); }
function shop_deliver(array $o, array $cfg, string $site): bool {   // email the download links (once per call) and mark the order done
  $items = shop_items(); $ids = shop_ids($o); if (!$ids) return false;
  $track = track_link($o, $site); $cn = no_links((string)$o['name']) ?: 'there'; $liH = ''; $liT = '';
  foreach ($ids as $sid) { $u = shop_link($o, $sid, $site); $liH .= '<li style="margin:6px 0"><a href="' . h($u) . '" style="color:#c93a6a;font-weight:bold">' . h($items[$sid]['name']) . ' (.zip)</a></li>'; $liT .= "- {$items[$sid]['name']}: $u\n"; }
  $how = 'How to use: unzip the file and put the folder in your VTube Studio Items folder (in VTube Studio open the item menu and click the folder button), then load the item and pin it to your model.';
  $mailed = filter_var((string)$o['email'], FILTER_VALIDATE_EMAIL) ? send_mail((string)$o['email'], "Your VTuber assets are ready ♡ · KeikoArts {$o['id']}",
    '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px;line-height:1.5"><p>Hi ' . h($cn) . ',</p><p><b>Thank you for your purchase! ♡</b> Your downloads:</p><ul>' . $liH . '</ul>'
    . '<p style="background:#f6f0fb;border-radius:8px;padding:10px 14px">' . h($how) . '</p><p>Your downloads are also on <a href="' . h($track) . '">your order page</a>.</p>'
    . '<p>Personal use on stream and in videos is included. Please do not resell or share the files.</p><p>— Keiko, KeikoArts</p></div>',
    "Hi $cn,\n\nThank you for your purchase! Your downloads:\n$liT\n$how\n\nYour order page: $track\n\nPersonal use on stream and in videos is included. Please do not resell or share the files.\n\n— Keiko, KeikoArts", OWNER_EMAIL) : false;
  $now = time();
  db()->prepare("UPDATE orders SET status = 'done', stage = 'Final files', stage_at = ?, delivery = ?, updated = ? WHERE id = ?")->execute([$now, json_encode(['at' => $now, 'shop' => 1, 'mailed' => $mailed ? 1 : 0]), $now, $o['id']]);
  if ($hook = discord_hook($cfg)) discord_post($hook, ['content' => "🛍 Assets sold and delivered: {$o['id']} · " . implode(', ', array_map(function ($x) use ($items) { return $items[$x]['name']; }, $ids)) . ' · ' . money2((float)$o['total']) . ($mailed ? ' · download email sent' : ' · download email NOT sent (the order page still has the links)')]);
  return $mailed;
}
/* =================== free assets: "join my Discord server" checked for real (owner, 5 Dec 2026) ===================
   The visitor logs in with Discord (OAuth2, scopes identify + guilds); the server checks that the KeikoArts server is in their
   server list and then sets a signed cookie (30 days). The zips live in lib/assets/ (blocked from the web by lib/.htaccess) and are
   served only by a=adl. Client ID + Client Secret are typed by Keiko in admin -> Settings (settings.json, never in git).
   Not set up yet -> the old honour-system step (Join button, then Download) stays and a=adl serves the file. */
define('DC_INVITE', 'FbgWxMPjf');
function dc_cfg(): array { $s = settings(); $i = (string)($s['dc_client_id'] ?? ''); $k = (string)($s['dc_secret'] ?? ''); return ($i !== '' && $k !== '') ? [$i, $k] : []; }
function dc_http(string $url, ?array $post = null, string $bearer = ''): array {
  if (!function_exists('curl_init')) return [0, null];
  $ch = curl_init($url); $h = ['Accept: application/json', 'User-Agent: KeikoArtsSite (https://keikoartist.com, 1.0)'];
  if ($bearer !== '') $h[] = 'Authorization: Bearer ' . $bearer;
  $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => $h];
  if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
  curl_setopt_array($ch, $o); $r = curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return [$c, is_string($r) ? json_decode($r, true) : null];
}
function dc_guild(): string {   // the KeikoArts server id, read once from the public invite and remembered
  $s = settings(); if (preg_match('/^\d{15,22}$/', (string)($s['dc_guild'] ?? ''))) return (string)$s['dc_guild'];
  [$c, $j] = dc_http('https://discord.com/api/v10/invites/' . DC_INVITE);
  $g = (string)($j['guild']['id'] ?? ($j['guild_id'] ?? ''));
  if (!preg_match('/^\d{15,22}$/', $g)) return '';
  $s['dc_guild'] = $g; save_settings($s); return $g;
}
function dc_ok(array $cfg): bool {   // signed "is a member" cookie
  $v = (string)($_COOKIE['ka_dcok'] ?? '');
  if (!preg_match('/^(\d{10})\.([a-f0-9]{64})$/', $v, $m) || (int)$m[1] < time()) return false;
  return hash_equals(hash_hmac('sha256', 'dcok|' . $m[1], admin_key($cfg)), $m[2]);
}
function dc_redirect_uri(string $site): string { return $site . 'order-api.php?a=dcauth'; }
function dc_back(string $site, string $q) { header('Cache-Control: no-store'); header('Location: ' . $site . '?' . $q . '#shop', true, 302); exit; }
/* Discord bot (admin -> Settings): sends the invoice to a client's Discord DMs. The token lives only in settings.json. */
function dc_bot(): string { $t = (string)(settings()['dc_bot'] ?? ''); return preg_match('/^[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{4,}\.[A-Za-z0-9_-]{20,}$/', $t) ? $t : ''; }
function dc_bot_api(string $method, string $path, ?array $json = null, string $tok = ''): array {
  $tok = $tok !== '' ? $tok : dc_bot(); if ($tok === '' || !function_exists('curl_init')) return [0, null];
  $ch = curl_init('https://discord.com/api/v10' . $path);
  $h = ['Accept: application/json', 'Authorization: Bot ' . $tok, 'User-Agent: DiscordBot (https://keikoartist.com, 1.0)'];
  $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_CUSTOMREQUEST => $method];
  if ($json !== null) { $h[] = 'Content-Type: application/json'; $o[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
  $o[CURLOPT_HTTPHEADER] = $h; curl_setopt_array($ch, $o); $r = curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return [$c, is_string($r) ? json_decode($r, true) : null];
}
/* Discord username from the order's Social field ("Discord: @name" or an old plain name); '' when the client gave another platform */
function dc_user_of(array $o): string {
  $v = trim((string)($o['discord'] ?? ''));
  if (preg_match('/^(Instagram|X \(Twitter\)|X|Twitter|TikTok|Other)\s*:/i', $v)) return '';
  $v = preg_replace('/^Discord\s*:\s*/i', '', $v); $v = ltrim(trim($v), '@'); $v = preg_replace('/#0$/', '', $v);
  return preg_match('/^[A-Za-z0-9_.]{2,32}(#\d{4})?$/', $v) ? strtolower($v) : '';
}
function asset_ok(string $sid): bool { return (bool)preg_match('/^[a-z0-9-]{2,40}$/', $sid) && is_file(__DIR__ . '/lib/assets/' . $sid . '.zip'); }
if (($_GET['a'] ?? '') === 'dccfg') { header('Cache-Control: no-store'); jout(200, ['on' => (bool)dc_cfg(), 'member' => dc_ok($cfg)]); }
if (($_GET['a'] ?? '') === 'dcstart') {
  rate_limit('dcstart:' . client_ip(), 30, 3600);
  $dc = dc_cfg(); $sid = (string)($_GET['s'] ?? ''); if (!asset_ok($sid)) $sid = '';
  if (!$dc) dc_back($SITE, 'assets=off');
  $st = bin2hex(random_bytes(12));
  setcookie('ka_dcst', $st . '.' . $sid, ['expires' => time() + 600, 'path' => '/', 'secure' => strpos($SITE, 'https:') === 0, 'httponly' => true, 'samesite' => 'Lax']);
  header('Cache-Control: no-store');
  header('Location: https://discord.com/oauth2/authorize?' . http_build_query(['client_id' => $dc[0], 'response_type' => 'code', 'scope' => 'identify guilds', 'redirect_uri' => dc_redirect_uri($SITE), 'state' => $st, 'prompt' => 'none']), true, 302); exit;
}
if (($_GET['a'] ?? '') === 'dcauth') {
  rate_limit('dcauth:' . client_ip(), 30, 3600);
  $dc = dc_cfg(); if (!$dc) dc_back($SITE, 'assets=off');
  [$st, $sid] = array_pad(explode('.', (string)($_COOKIE['ka_dcst'] ?? ''), 2), 2, '');
  setcookie('ka_dcst', '', ['expires' => time() - 3600, 'path' => '/']);
  $dl = asset_ok($sid) ? '&dl=' . $sid : '';
  if (!empty($_GET['error'])) dc_back($SITE, 'assets=cancel' . $dl);
  if ($st === '' || !hash_equals($st, (string)($_GET['state'] ?? '')) || !preg_match('/^[A-Za-z0-9]{10,64}$/', (string)($_GET['code'] ?? ''))) dc_back($SITE, 'assets=err' . $dl);
  [$c, $t] = dc_http('https://discord.com/api/v10/oauth2/token', ['client_id' => $dc[0], 'client_secret' => $dc[1], 'grant_type' => 'authorization_code', 'code' => (string)$_GET['code'], 'redirect_uri' => dc_redirect_uri($SITE)]);
  $tok = (string)($t['access_token'] ?? ''); if ($c !== 200 || $tok === '') dc_back($SITE, 'assets=err' . $dl);
  [$c2, $gs] = dc_http('https://discord.com/api/v10/users/@me/guilds', null, $tok);
  $g = dc_guild(); if ($c2 !== 200 || !is_array($gs) || $g === '') dc_back($SITE, 'assets=err' . $dl);
  $in = false; foreach ($gs as $x) if ((string)($x['id'] ?? '') === $g) { $in = true; break; }
  if (!$in) dc_back($SITE, 'assets=join' . $dl);
  $exp = time() + 30 * 86400; $sec = strpos($SITE, 'https:') === 0;
  setcookie('ka_dcok', $exp . '.' . hash_hmac('sha256', 'dcok|' . $exp, admin_key($cfg)), ['expires' => $exp, 'path' => '/', 'secure' => $sec, 'httponly' => true, 'samesite' => 'Lax']);
  dc_back($SITE, 'assets=ok' . $dl);
}
if (($_GET['a'] ?? '') === 'adl') {   // download one free asset (only for checked Discord members once Discord login is set up)
  rate_limit('adl:' . client_ip(), 60, 3600);
  $sid = (string)($_GET['s'] ?? ''); if (!asset_ok($sid)) { http_response_code(404); page('Download not found', '<h1>Download not found</h1><p><a class="back" href="/#shop">Back to the free assets</a></p>', true); }
  if (dc_cfg() && !dc_ok($cfg)) dc_back($SITE, 'assets=login&dl=' . $sid);
  $p = __DIR__ . '/lib/assets/' . $sid . '.zip';
  $nm = $sid; foreach ((array)(json_decode((string)@file_get_contents(__DIR__ . '/shop.json'), true)['items'] ?? []) as $it) if (($it['id'] ?? '') === $sid) $nm = preg_replace('/[^A-Za-z0-9 -]/', '', (string)$it['name']);
  while (ob_get_level()) ob_end_clean();
  header('Content-Type: application/zip'); header('Content-Length: ' . filesize($p)); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
  header('Content-Disposition: attachment; filename="' . $nm . ' - KeikoArts.zip"');
  readfile($p); exit;
}
if (($_GET['a'] ?? '') === 'shop') {   // public: which assets can be bought now (zip uploaded in admin)
  header('Cache-Control: public, max-age=300');
  $out = []; foreach (shop_items() as $k => $it) $out[$k] = is_file(shop_file($k));
  jout(200, ['avail' => $out]);
}
if (($_GET['a'] ?? '') === 'shopbuy') {
  rate_limit('shopbuy:' . client_ip(), 12, 3600);
  $in = json_decode((string)file_get_contents('php://input', false, null, 0, 6000), true);
  if (!is_array($in)) fail(400, 'bad request');
  $items = shop_items(); $ids = [];
  foreach (array_slice((array)($in['items'] ?? []), 0, 30) as $x) if (is_string($x) && isset($items[$x]) && !in_array($x, $ids, true)) $ids[] = $x;
  if (!$ids) fail(400, 'Please pick at least one asset.');
  $email = trim((string)($in['email'] ?? '')); $name = clean((string)($in['name'] ?? ''), 60);
  if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) fail(400, 'Please check your email address: your download link is sent there.');
  $miss = array_values(array_filter($ids, function ($x) { return !is_file(shop_file($x)); }));
  $total = 0.0; $lines = []; foreach ($ids as $x) { $total += $items[$x]['price']; $lines[] = [$items[$x]['name'] . ' (VTuber asset)', $items[$x]['price']]; }
  $total = round($total, 2);
  if (!empty($in['_dryrun'])) jout(200, ['dry_run' => true, 'total' => $total, 'lines' => $lines, 'missing' => $miss]);
  if ($miss) fail(503, 'Sorry, ' . implode(', ', array_map(function ($x) use ($items) { return $items[$x]['name']; }, $miss)) . ' is not available yet. Please remove it or try again later.');
  $db = db(); do { $id = 'ASSET-' . date('md') . '-' . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT); } while (id_used($db, $id));
  $vkey = bin2hex(random_bytes(8)); $now = time();
  $names = implode(', ', array_map(function ($x) use ($items) { return $items[$x]['name']; }, $ids));
  $fields = ['Name' => $name, 'Email' => $email, 'Service' => 'VTuber assets', 'Assets' => $names, 'Asset IDs' => implode(',', $ids)];
  $db->prepare('INSERT INTO orders(id,kind,status,name,email,discord,service,package,plan,price,tax,total,due,fields,files,created,updated,paid,view_key,lines,ref_email)
                VALUES(?,\'shop\',\'new\',?,?,\'\',?,?,\'Full payment\',?,0,?,?,?,\'[]\',?,?,0,?,?,\'\')')
     ->execute([$id, $name, $email, 'VTuber assets', mb_strimwidth($names, 0, 200, '…'), $total, $total, $total, json_encode($fields, JSON_UNESCAPED_UNICODE), $now, $now, $vkey, json_encode($lines, JSON_UNESCAPED_UNICODE)]);
  $o = ['id' => $id, 'view_key' => $vkey];
  if ($hook = discord_hook($cfg)) discord_post($hook, ['content' => "🛒 Asset checkout started (waiting for PayPal): $id · $names · " . money2($total)]);
  jout(200, ['id' => $id, 'total' => $total, 'pay_url' => pay_link($o, $SITE), 'track_url' => track_link($o, $SITE)]);
}
if (($_GET['a'] ?? '') === 'sdl') {   // download one purchased asset (private link, only once the order is paid)
  rate_limit('sdl:' . client_ip(), 80, 3600);
  $nf = function () { http_response_code(404); page('Download not found', '<h1>Download not found</h1><p>Please check the link in your email, or message me on Discord with your order ID.</p>', true); };
  $id = (string)($_GET['id'] ?? ''); $k = (string)($_GET['k'] ?? ''); $sid = (string)($_GET['s'] ?? '');
  if (!preg_match(ORDER_ID_RE, $id) || !preg_match('/^[a-f0-9]{16}$/', $k) || !preg_match('/^[a-z0-9-]{2,40}$/', $sid)) $nf();
  $st = db()->prepare('SELECT * FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch(); $st->closeCursor();
  if (!$o || !hash_equals((string)$o['view_key'], $k) || !in_array($sid, shop_ids($o), true)) $nf();
  if (!shop_paid($o)) page('Not paid yet', '<h1>Almost there ♡</h1><p>Your download unlocks as soon as PayPal confirms your payment (usually within a minute). <a class="back" href="' . h(track_link($o, $SITE)) . '">Back to your order</a></p>', true);
  $p = shop_file($sid); if (!is_file($p)) $nf();
  $fn = preg_replace('/[^A-Za-z0-9 -]/', '', shop_items()[$sid]['name']) . ' - KeikoArts.zip';
  while (ob_get_level()) ob_end_clean();
  header('Content-Type: application/zip'); header('Content-Length: ' . filesize($p)); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
  header('Content-Disposition: attachment; filename="' . $fn . '"');
  readfile($p); exit;
}

/* =================== slot alerts: "Notify me when slots open" (owner, 4 Dec 2026) ===================
   Sign-up stores email + service ("Any" = any service). When a service goes from fully booked / closed to open
   (SLOTS in index.html -> prices.json _status), everyone waiting for it gets ONE email. Checked by the cartremind tick. */
function slot_avail(): array {   // service => slots available now (and '_open')
  $P = json_decode((string)@file_get_contents(__DIR__ . '/prices.json'), true) ?: []; $st = $P['_status'] ?? [];
  $open = !empty($st['open']); $out = ['_open' => $open];
  foreach ((array)($st['slots'] ?? []) as $k => $n) $out[(string)$k] = $open && (int)$n > 0;
  return $out;
}
function wait_mail(array $r, string $site, bool $confirm): array {
  $svc = $r['svc'] === 'Any' ? 'commissions' : $r['svc'];
  $un = $site . 'order-api.php?a=unwait&t=' . $r['token'];
  $go = $site . ($r['svc'] === 'Any' ? '?ref=waitlist#services' : '?ref=waitlist&order=' . rawurlencode($r['svc']));
  if ($confirm) {
    $subj = "You're on the list ♡ · KeikoArts";
    $msg = "Thank you! I will email you once, as soon as a slot opens for <b>" . h($svc) . "</b>.";
    $txt = "Thank you! I will email you once, as soon as a slot opens for $svc.";
  } else {
    $subj = "A slot is open: $svc · KeikoArts";
    $msg = "Good news: a slot just opened for <b>" . h($svc) . "</b>. Slots go fast, so if you want it, order now:";
    $txt = "Good news: a slot just opened for $svc. Slots go fast, so if you want it, order now:";
  }
  $html = '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px;line-height:1.5"><p>Hi there,</p><p>' . $msg . '</p>'
    . (!$confirm ? '<p><a href="' . h($go) . '" style="display:inline-block;background:#c93a6a;color:#fff;font-weight:bold;text-decoration:none;padding:11px 22px;border-radius:999px">Order now</a></p>' : '<p>Questions meanwhile? <a href="' . DISCORD_USER . '">Join my Discord</a>.</p>')
    . '<p>— Keiko, KeikoArts</p><p style="font-size:12px;color:#a8607a">You asked for this alert on keikoartist.com. <a href="' . h($un) . '" style="color:#a8607a">Stop these emails</a></p></div>';
  $text = "Hi there,\n\n$txt\n" . (!$confirm ? "$go\n" : '') . "\n— Keiko, KeikoArts\n\nStop these emails: $un";
  return [$subj, $html, $text];
}
function wait_check(string $site): int {   // notify waiting people for every service that just became available
  $f = data_dir() . '/slot-state.json'; $now = slot_avail();
  $prev = json_decode((string)@file_get_contents($f), true); @file_put_contents($f, json_encode($now));
  if (!is_array($prev)) return 0;   // first run: remember the state only
  $opened = [];
  foreach ($now as $k => $v) if ($k !== '_open' && $v && empty($prev[$k])) $opened[] = $k;
  if ($now['_open'] && empty($prev['_open'])) $opened[] = 'Any';
  if ($opened && !in_array('Any', $opened, true)) $opened[] = 'Any';
  if (!$opened) return 0;
  $n = 0; $db = db();
  $in = implode(',', array_fill(0, count($opened), '?'));
  $st = $db->prepare("SELECT * FROM waitlist WHERE notified = 0 AND svc IN ($in) LIMIT 200"); $st->execute($opened);
  foreach ($st->fetchAll() as $r) {
    if (!mail_ok('auto', false)) {   // daily email limit (LAIN-05): the others get their alert on a later day
      $keep = $now; foreach ($opened as $k) if (isset($now[$k])) $keep[$k] = $prev[$k] ?? false;
      $keep['_open'] = $prev['_open'] ?? false; @file_put_contents($f, json_encode($keep)); break;
    }
    $db->prepare('UPDATE waitlist SET notified = ? WHERE email = ? AND svc = ?')->execute([time(), $r['email'], $r['svc']]);
    [$a, $b, $c] = wait_mail($r, $site, false); if (send_mail((string)$r['email'], $a, $b, $c, OWNER_EMAIL)) $n++;
  }
  return $n;
}
if (($_GET['a'] ?? '') === 'notify') {
  rate_limit('notify:' . client_ip(), 8, 3600);
  $in = json_decode((string)file_get_contents('php://input', false, null, 0, 4000), true);
  if (!is_array($in)) fail(400, 'bad request');
  $email = trim((string)($in['email'] ?? '')); $svc = clean((string)($in['svc'] ?? 'Any'), 40);
  if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) fail(400, 'Please check your email address.');
  $av = slot_avail(); if ($svc !== 'Any' && !array_key_exists($svc, $av)) $svc = 'Any';
  if (!empty($in['_dryrun'])) jout(200, ['saved' => false, 'dry_run' => true, 'svc' => $svc]);
  $db = db(); $old = $db->prepare('SELECT * FROM waitlist WHERE email = ? AND svc = ?'); $old->execute([$email, $svc]); $row = $old->fetch(); $old->closeCursor();
  if ($row && !(int)$row['notified']) jout(200, ['saved' => true, 'svc' => $svc, 'again' => true]);
  $row = ['email' => $email, 'svc' => $svc, 'token' => bin2hex(random_bytes(12))];
  $db->prepare('INSERT OR REPLACE INTO waitlist(email, svc, token, created, notified) VALUES(?,?,?,?,0)')->execute([$email, $svc, $row['token'], time()]);
  $cnt = (int)$db->query('SELECT COUNT(*) FROM waitlist WHERE notified = 0')->fetchColumn();
  if ($hook = discord_hook($cfg)) discord_post($hook, ['content' => "🔔 Slot alert sign-up for **$svc** (waiting now: $cnt). They get one email when a slot opens: raise the number in SLOTS or open commissions."]);
  [$a, $b, $c] = wait_mail($row, $SITE, true); $mailed = mail_ok('visitor') && send_mail($email, $a, $b, $c, OWNER_EMAIL);
  jout(200, ['saved' => true, 'svc' => $svc, 'mailed' => $mailed]);
}
if (($_GET['a'] ?? '') === 'unwait') {
  rate_limit('unwait:' . client_ip(), 30, 3600);
  $t = (string)($_GET['t'] ?? '');
  if (preg_match('/^[a-f0-9]{24}$/', $t)) db()->prepare('DELETE FROM waitlist WHERE token = ?')->execute([$t]);
  page('Slot alerts stopped', '<h1>Done ♡</h1><p>You will not get slot alerts any more.</p>', true);
}

if (($_GET['a'] ?? '') === 'cartsave') {
  rate_limit('cartsave:' . client_ip(), 6, 3600);
  $in = json_decode((string)file_get_contents('php://input', false, null, 0, 40000), true);
  if (!is_array($in)) fail(400, 'bad request');
  $email = trim((string)($in['email'] ?? ''));
  if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) fail(400, 'Please check your email address.');
  $P = json_decode((string)@file_get_contents(__DIR__ . '/prices.json'), true) ?: [];
  $items = []; $total = 0.0;
  foreach (array_slice(is_array($in['items'] ?? null) ? $in['items'] : [], 0, 6) as $it) {
    if (!is_array($it) || !isset($P[(string)($it['svc'] ?? '')]) || !is_array($it['lines'] ?? null)) continue;
    $raw = [];
    foreach (array_slice($it['lines'], 0, 12) as $l) if (is_array($l) && count($l) >= 2 && is_string($l[0]) && is_numeric($l[1])) $raw[] = [$l[0], (float)$l[1]];
    $chk = check_lines($raw);   // only real services, packages and add-ons with their real prices go into the email (security audit 11 Dec 2026)
    if (!$chk || $chk[1] !== [(string)$it['svc']]) continue;
    $lines = $chk[0]; $sub = round(array_sum(array_column($lines, 1)), 2);
    $items[] = ['svc' => (string)$it['svc'], 'lines' => $lines, 'sub' => round($sub, 2), 'details' => clean((string)($it['details'] ?? ''), 1500), 'sel' => array_slice(array_values(array_filter((array)($it['sel'] ?? []), 'is_string')), 0, 30), 'aq' => is_array($it['aq'] ?? null) ? array_slice($it['aq'], 0, 10) : [], 'qty' => (int)($it['qty'] ?? 1), 'pkg' => (string)($chk[2][0] ?? ''), 'addons' => implode(', ', array_map(function ($l) { return preg_replace('/^\+\s*/', '', $l[0]); }, array_slice($lines, 1)))];
    $total += $sub;
  }
  if (!$items) fail(400, 'Your cart could not be saved: prices changed. Please refresh the page, update your cart and try again.');
  $total = round($total * (1 + TAX_RATE), 2);
  $db = db();
  $st = $db->prepare('SELECT COUNT(*) FROM carts WHERE email = ? AND created > ?'); $st->execute([$email, time() - 86400]); $today = (int)$st->fetchColumn(); $st->closeCursor();
  if ($today >= 3) fail(429, 'Your cart was already sent to this email today. Please check your inbox (and Spam).');
  if (!mail_ok('visitor')) fail(429, 'Sorry, the cart email cannot be sent right now. Your cart stays on this device; please try again tomorrow.');
  $c = ['token' => bin2hex(random_bytes(12)), 'email' => $email, 'items' => json_encode($items, JSON_UNESCAPED_UNICODE), 'total' => $total];
  $db->prepare('INSERT INTO carts(token, email, items, total, created) VALUES(?,?,?,?,?)')->execute([$c['token'], $email, $c['items'], $total, time()]);
  [$subj, $html, $text] = cart_mail_html($c, $SITE, false);
  $sent = send_mail($email, $subj, $html, $text, OWNER_EMAIL);
  $hook = discord_hook($cfg);
  if ($hook) after_response(function () use ($hook, $items, $total, $email) {
    discord_post($hook, ['username' => 'KeikoArts Orders', 'allowed_mentions' => ['parse' => []], 'embeds' => [[
      'title' => '🛒 Cart saved (not ordered yet) · ' . money2($total), 'color' => 0xB57BD9,
      'description' => implode("\n", array_map(function ($i) { return '• ' . $i['svc'] . ' — ' . money2($i['sub']); }, $items)),
      'fields' => [['name' => 'Email', 'value' => $email, 'inline' => true]], 'footer' => ['text' => 'They get the cart by email now and one reminder tomorrow']]]]);
  });
  jout(200, ['sent' => $sent]);
}
if (($_GET['a'] ?? '') === 'cartget') {   // the "Open my cart" link puts the saved cart back on any device
  rate_limit('cartget:' . client_ip(), 60, 3600);
  $t = (string)($_GET['t'] ?? ''); if (!preg_match('/^[a-f0-9]{24}$/', $t)) fail(404, 'not found');
  $st = db()->prepare('SELECT items FROM carts WHERE token = ?'); $st->execute([$t]); $r = $st->fetch();
  if (!$r) fail(404, 'This cart link has expired.');
  jout(200, ['items' => json_decode((string)$r['items'], true) ?: []]);
}
if (($_GET['a'] ?? '') === 'cartremind') {   // run every 15 minutes by chat-reminders.yml: one reminder 24 h after saving, unless they ordered
  $db = db(); $now = time(); $n = 0;
  $db->prepare('DELETE FROM carts WHERE created < ?')->execute([$now - 14 * 86400]);
  $st = $db->prepare('SELECT * FROM carts WHERE reminded = 0 AND done = 0 AND created < ? AND created > ? LIMIT 10'); $st->execute([$now - 86400, $now - 3 * 86400]);
  foreach ($st->fetchAll() as $c) {
    if (!mail_ok('auto', false)) break;   // daily email limit (LAIN-05): the rest are reminded on a later run
    $db->prepare('UPDATE carts SET reminded = 1 WHERE token = ?')->execute([$c['token']]);
    [$subj, $html, $text] = cart_mail_html($c, $SITE, true);
    if (send_mail((string)$c['email'], $subj, $html, $text, OWNER_EMAIL)) $n++;
  }
  $w = 0; try { $w = wait_check($SITE); } catch (Throwable $e) { error_log('waitlist: ' . $e->getMessage()); }
  after_response(function () { try { backup_tick(); } catch (Throwable $e) { error_log('backup: ' . $e->getMessage()); } });   // daily copy + weekly email, after the answer
  jout(200, ['reminded' => $n, 'slot_alerts' => $w]);
}

/* =================== automatic posts in Keiko's OWN Discord server (announcements channel) =================== */
// Every 2 days in the evening (first check between 19:00 and 22:59 WIB; called by chat-reminders.yml and by visits via stats-api.php; the time and gap checks make extra calls do nothing).
// Facts only from prices.json (prices, slots, Christmas dates); links use ?ref=discord so the daily stats show the visits.
function promo_post(bool $force): array {
  $s = settings(); $hook = (string)($s['promo_webhook'] ?? '');
  if (!preg_match(HOOK_RE, $hook)) return ['posted' => false, 'why' => 'no promo webhook'];
  $now = time(); $h = (int)(new DateTime('now', new DateTimeZone('Asia/Jakarta')))->format('G');
  if (!$force && ($h < 19 || $h > 22 || $now - (int)($s['promo_last'] ?? 0) < 44 * 3600)) return ['posted' => false, 'why' => 'not time yet'];
  $P = json_decode((string)@file_get_contents(__DIR__ . '/prices.json'), true) ?: [];
  $st = $P['_status'] ?? []; if (isset($st['open']) && !$st['open']) return ['posted' => false, 'why' => 'commissions closed'];
  $g = function ($k, $n) use ($P) { foreach ($P[$k]['packages'] ?? [] as $p) if ($p[0] === $n) return (float)$p[1]; return 0.0; };
  $m = function ($v) { return '$' . (floor($v) == $v ? number_format($v) : number_format($v, 2)); };
  $site = 'https://keikoartist.com/'; $ref = '?ref=discord';
  $posts = [];
  $sl = $st['slots']['VTuber'] ?? null;
  $posts[] = ['🎨 Commissions are open!', 'Original Live2D VTuber models, drawn from scratch and rigged, ready for VTube Studio.' . "\n\n" . '• Art + rig: bust ' . $m($g('VTuber', 'Bust · Art + Rig')) . ', half body ' . $m($g('VTuber', 'Half body · Art + Rig')) . ', full body ' . $m($g('VTuber', 'Full body · Art + Rig')) . "\n• Done within 3 weeks, updates at every stage" . ($sl !== null ? "\n• VTuber slots left: " . (int)$sl : ''), $site . $ref, 'custom-vtuber-model-keikoarts-1200'];
  $x = $st['xmas'] ?? [];
  if (!empty($x['on']) && date('Y-m-d') <= (string)$x['orderBy']) {
    $ob = date('F j', strtotime((string)$x['orderBy']));
    $posts[] = ['🎄 Christmas commissions', "Order by $ob and your model is ready before Christmas.\nEvery visitor can also spin the Christmas wheel once for a free extra (10% off codes come off your total right away).", $site . 'christmas/' . $ref, 'custom-vtuber-model-witch'];
  }
  $posts[] = ['✨ New to VTubing? Start small', 'Emotes from ' . $m($g('Emotes', 'Static emote')) . ' each, PNGTuber from ' . $m((float)($P['PNGTuber']['from'] ?? 0)) . ', profile pictures from ' . $m((float)($P['Custom PFP']['from'] ?? 0)) . ".\nSee the total before you pay, pay in full, 50% now or in 3 payments.", $site . $ref . '#services', 'custom-twitch-emotes-witch'];
  $full = $g('VTuber', 'Full body · Art + Rig') + 6 * $g('Emotes', 'Static emote') + $g('Background', 'Static') + $g('Stream Overlay', 'Screens set') + $g('Custom PFP', 'Headshot') + $g('VTuber Logo', 'Custom logo');
  $fd = $g('VTuber Packages', 'Full Debut · Full body'); $save = $full > $fd && $fd > 0 ? ' (save ' . $m(round($full - $fd)) . ' vs buying separately)' : '';
  $posts[] = ['💖 Debut packages', 'Everything for your debut in one style: model + rig, emotes, background, overlay and more.' . "\n• Starter · Bust up " . $m($g('VTuber Packages', 'Starter · Bust up')) . "\n• Debut · Half body " . $m($g('VTuber Packages', 'Debut · Half body')) . "\n• Full Debut · Full body " . $m($fd) . $save, $site . $ref . '#services', 'vtuber-debut-package-keikomi'];
  $i = ((int)($s['promo_i'] ?? 0)) % count($posts); [$title, $desc, $url, $img] = $posts[$i];
  $code = discord_post($hook, ['username' => 'KeikoArts', 'allowed_mentions' => ['parse' => []], 'embeds' => [[
    'title' => $title, 'description' => $desc . "\n\n👉 " . $url, 'url' => $url, 'color' => 0xF2628F,
    'image' => ['url' => $site . 'images/' . $img . '.webp'], 'footer' => ['text' => 'keikoartist.com · prices in USD + 13% PayPal fee']]]]);
  if ($code >= 200 && $code < 300) { $s['promo_last'] = $now; $s['promo_i'] = $i + 1; save_settings($s); return ['posted' => true, 'title' => $title]; }
  return ['posted' => false, 'why' => "discord error $code"];
}
if (($_GET['a'] ?? '') === 'promo') { rate_limit('promo:' . client_ip(), 12, 3600); jout(200, promo_post(false)); }

/* =================== public: check a spin wheel code from the order form =================== */
if (($_GET['a'] ?? '') === 'coupon') {
  rate_limit('coupon:' . client_ip(), 30, 3600);
  $c = coupon_lookup((string)($_GET['code'] ?? ''));
  if (!$c['valid']) jout(200, ['valid' => false, 'message' => 'This code was not found. Please check it (it looks like NY27-A2B3C).']);
  if ($c['used']) jout(200, ['valid' => false, 'message' => 'This code was already used.']);
  jout(200, ['valid' => true, 'code' => $c['code'], 'prize' => $c['prize'], 'percent' => $c['percent'],
             'message' => $c['percent'] ? $c['percent'] . '% off is applied to your total.' : $c['prize'] . ': I add it to your order by hand.']);
}

/* =================== public: how many commissions are being worked on (a count only, no names or details) =================== */
if (($_GET['a'] ?? '') === 'queue') {
  header('Cache-Control: public, max-age=600');
  rate_limit('queue:' . client_ip(), 120, 3600);
  $n = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status IN ('paid', 'in_progress') AND COALESCE(kind,'') <> 'shop'")->fetchColumn();
  // public work queue (like a VGen queue board): service + stage only, never names, emails or prices
  $items = [];
  foreach (db()->query("SELECT kind, service, package, stage, created FROM orders WHERE status IN ('paid', 'in_progress') AND COALESCE(kind,'') <> 'shop' ORDER BY created LIMIT 40")->fetchAll() as $r) {
    $svc = $r['kind'] === 'custom' ? 'Custom commission' : mb_substr(trim((string)$r['service']), 0, 40);
    $pkg = $r['kind'] === 'custom' ? '' : trim(preg_replace('/\s*\(.*$/u', '', (string)$r['package']) ?? '');
    $sg = in_array((string)$r['stage'], STAGES, true) ? (string)$r['stage'] : 'Starting soon';
    $items[] = ['svc' => $svc, 'pkg' => mb_strimwidth($pkg, 0, 40, '…'), 'stage' => $sg, 'since' => date('M j', (int)$r['created'])];
  }
  $done = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status = 'done' AND COALESCE(kind,'') <> 'shop' AND updated > " . (time() - 30 * 86400))->fetchColumn();
  jout(200, ['working' => $n, 'items' => $items, 'stages' => array_merge(['Starting soon'], STAGES), 'done30' => $done]);
}

/* =================== verified reviews (owner, 4 Dec 2026) ===================
   Only the client of a delivered order (status done) can write one, from their private tracking link.
   Keiko approves it in the admin before it shows on the homepage as "Verified order". */
function review_open(array $o): bool { return $o['status'] === 'done' && ($o['kind'] ?? '') !== 'shop'; }
function review_row(string $id) { $st = db()->prepare('SELECT * FROM reviews WHERE order_id = ?'); $st->execute([$id]); return $st->fetch() ?: null; }
function review_form(array $o, string $msg = ''): string {
  if (!review_open($o)) return '';
  $r = review_row((string)$o['id']);
  if ($r && (int)$r['approved'] === 1) return '<div class="rvw"><b>Thank you for your review! ♡</b><p class="muted" style="margin:6px 0 0">It shows on keikoartist.com with a "Verified order" badge.</p></div>';
  $first = trim(preg_split('/\s+/', no_links((string)$o['name']))[0] ?? '');
  $name = $r ? (string)$r['name'] : $first; $stars = $r ? (int)$r['stars'] : 5; $txt = $r ? (string)$r['text'] : '';
  $st = ''; for ($i = 5; $i >= 1; $i--) $st .= '<input type="radio" name="stars" id="s' . $i . '" value="' . $i . '"' . ($i === $stars ? ' checked' : '') . '><label for="s' . $i . '" title="' . $i . ' stars">★</label>';
  return '<style>.rvw{background:#fff0f5;border:1px solid #fbd3e0;border-radius:14px;padding:16px;margin:18px 0}.rvw h2{font-size:18px;margin:0 0 4px;color:#7a2846}.stars{display:inline-flex;flex-direction:row-reverse;gap:2px;font-size:30px;margin:6px 0}.stars input{position:absolute;opacity:0;width:1px;height:1px}.stars label{color:#f3c6d6;cursor:pointer;line-height:1}.stars input:checked~label,.stars label:hover,.stars label:hover~label{color:#f2628f}.stars input:focus-visible+label{outline:2px solid #6b3a8f;border-radius:4px}'
    . '.rvw textarea,.rvw input[type=text]{width:100%;box-sizing:border-box;border:1px solid #fbd3e0;border-radius:10px;padding:10px;font:inherit;font-size:16px;color:#7a2846;margin:4px 0 10px}.rvw button{background:#c93a6a;color:#fff;border:0;border-radius:999px;padding:12px 22px;font-weight:bold;font-size:15px;cursor:pointer}.rvw .ok{color:#2f7a45;font-weight:bold}.rvw .er{color:#b3261e;font-weight:bold}</style>'
    . '<form class="rvw" method="post" action="order-api.php?a=review"><h2>' . ($r ? 'Your review (waiting for approval)' : 'How was your commission?') . '</h2>'
    . ($msg !== '' ? '<p class="' . ($msg[0] === '!' ? 'er' : 'ok') . '">' . h(ltrim($msg, '!')) . '</p>' : '<p class="muted" style="margin:0">Your review shows on keikoartist.com with a <b>"Verified order"</b> badge, because it comes from a real delivered order.</p>')
    . '<input type="hidden" name="id" value="' . h((string)$o['id']) . '"><input type="hidden" name="k" value="' . h((string)$o['view_key']) . '">'
    . '<div class="stars" role="radiogroup" aria-label="Your rating">' . $st . '</div>'
    . '<label for="rvT" style="display:block;font-size:14px">Your review</label><textarea id="rvT" name="text" rows="4" minlength="20" maxlength="1000" required placeholder="What did you like? How was working with Keiko?">' . h($txt) . '</textarea>'
    . '<label for="rvN" style="display:block;font-size:14px">Name shown (or leave empty for "Anonymous")</label><input type="text" id="rvN" name="name" maxlength="40" value="' . h($name) . '" autocomplete="nickname">'
    . '<button type="submit">' . ($r ? 'Update review' : 'Send review') . '</button></form>';
}
if (($_GET['a'] ?? '') === 'review' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  rate_limit('review:' . client_ip(), 20, 3600);
  $id = (string)($_POST['id'] ?? ''); $k = (string)($_POST['k'] ?? '');
  $nf = function () { http_response_code(404); page('Order not found', '<h1>Order not found</h1><p>Please use the link in your email.</p>', true); };
  if (!preg_match(ORDER_ID_RE, $id) || !preg_match('/^[a-f0-9]{16}$/', $k)) $nf();
  $st = db()->prepare('SELECT * FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch(); $st->closeCursor();
  if (!$o || !hash_equals((string)$o['view_key'], $k)) $nf();
  $back = 'order-api.php?a=track&id=' . rawurlencode($id) . '&k=' . $k;
  if (!review_open($o)) { header('Location: ' . $back); exit; }
  $old = review_row($id);
  if ($old && (int)$old['approved'] === 1) { header('Location: ' . $back . '&rv=done#rv'); exit; }
  $stars = max(1, min(5, (int)($_POST['stars'] ?? 5)));
  $text = trim(no_links(clean(strip_tags((string)($_POST['text'] ?? '')), 1000)));
  $name = trim(no_links(clean(strip_tags((string)($_POST['name'] ?? '')), 40))); if (mb_strlen($name) < 2) $name = 'Anonymous';
  if (mb_strlen($text) < 20) { header('Location: ' . $back . '&rv=short#rv'); exit; }
  db()->prepare('INSERT OR REPLACE INTO reviews(order_id, name, stars, text, service, created, approved) VALUES(?,?,?,?,?,?,0)')->execute([$id, $name, $stars, $text, (string)$o['service'], time()]);
  if ($hook = discord_hook($cfg)) discord_post($hook, ['content' => ($old ? '✏️ Review updated' : '⭐ New review') . " for {$o['id']} (" . str_repeat('★', $stars) . "): " . mb_substr($text, 0, 300) . "\nApprove it in admin → Orders → {$o['id']} → Review."]);
  header('Location: ' . $back . '&rv=sent#rv'); exit;
}
if (($_GET['a'] ?? '') === 'omsg' && $_SERVER['REQUEST_METHOD'] === 'POST') {   // the client writes in the order chat (form on the order page, checked with the order key like the review form)
  $id = (string)($_POST['id'] ?? ''); $k = (string)($_POST['k'] ?? '');
  $nf = function () { http_response_code(404); page('Order not found', '<h1>Order not found</h1><p>Please use the link in your email.</p>', true); };
  if (!preg_match(ORDER_ID_RE, $id) || !preg_match('/^[a-f0-9]{16}$/', $k)) $nf();
  $st = db()->prepare('SELECT * FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch(); $st->closeCursor();
  if (!$o || !hash_equals((string)$o['view_key'], $k)) $nf();
  $back = 'order-api.php?a=track&id=' . rawurlencode($id) . '&k=' . $k;
  if ($o['status'] === 'cancelled' || ($o['kind'] ?? '') === 'shop') { header('Location: ' . $back); exit; }
  $text = clean(is_string($_POST['text'] ?? null) ? $_POST['text'] : '', 2000);
  if ($text === '') { header('Location: ' . $back . '&cm=empty#chat'); exit; }
  $now = time(); $dbo = db(); $dbo->prepare('DELETE FROM hits WHERE t < ?')->execute([$now - 86400]);
  $cnt = function (string $key, int $win) use ($dbo, $now) { $s2 = $dbo->prepare('SELECT COUNT(*) FROM hits WHERE k = ? AND t > ?'); $s2->execute([hash('sha256', $key), $now - $win]); return (int)$s2->fetchColumn(); };
  if ($cnt('omsg:' . client_ip(), 3600) >= 30 || $cnt('omsgo:' . $id, 86400) >= 60) { header('Location: ' . $back . '&cm=wait#chat'); exit; }
  foreach (['omsg:' . client_ip(), 'omsgo:' . $id] as $hk) $dbo->prepare('INSERT INTO hits(k,t) VALUES(?,?)')->execute([hash('sha256', $hk), $now]);
  $cv = order_chat($o, true);
  order_chat_post((string)$cv['id'], 'visitor', $text);
  if ($now - (int)$cv['last_ping'] >= 120 && ($hook = discord_hook($cfg))) {   // at most one Discord ping per order chat every 2 minutes; reminders follow while it stays unread
    chat_db()->prepare('UPDATE conversations SET last_ping = ? WHERE id = ?')->execute([$now, $cv['id']]);
    $safe = function ($x) { return str_replace(['@everyone', '@here'], ["@\u{200B}everyone", "@\u{200B}here"], (string)$x); };
    discord_post($hook, ['username' => 'KeikoArts Chat', 'allowed_mentions' => ['parse' => []], 'embeds' => [[
      'title' => '💬 Message about order ' . $id . ' from ' . $safe(mb_substr((string)$o['name'], 0, 60) ?: 'Client'),
      'description' => $safe(mb_substr($text, 0, 500)), 'color' => 0xF2628F,
      'footer' => ['text' => 'Reply at keikoartist.com/admin → Chats (or the order → Chat with client)']]]]);
  }
  header('Location: ' . $back . '&cm=sent#chat'); exit;
}
if (($_GET['a'] ?? '') === 'reviews') {   // approved verified reviews for the homepage (no emails, no order IDs)
  header('Cache-Control: public, max-age=300');
  $rows = db()->query('SELECT name, stars, text, service, created FROM reviews WHERE approved = 1 ORDER BY created DESC LIMIT 60')->fetchAll();
  jout(200, ['reviews' => array_map(function ($r) { return ['name' => (string)$r['name'], 'stars' => (int)$r['stars'], 'text' => (string)$r['text'], 'service' => (string)$r['service'], 'month' => date('M Y', (int)$r['created'])]; }, $rows)]);
}

/* =================== public: the client follows their order (like VGen's progress view) =================== */
if (($_GET['a'] ?? '') === 'track') {
  rate_limit('track:' . client_ip(), 120, 3600);
  $nf = function () { http_response_code(404); page('Order not found', '<h1>Order not found</h1><p>Please check the link in your email.</p>', true); };
  $id = (string)($_GET['id'] ?? ''); $k = (string)($_GET['k'] ?? '');
  if (!preg_match(ORDER_ID_RE, $id) || !preg_match('/^[a-f0-9]{16}$/', $k)) $nf();
  $st = db()->prepare('SELECT * FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch(); $st->closeCursor();
  if (!$o || !hash_equals((string)$o['view_key'], $k)) $nf();
  if ($o['status'] === 'cancelled') page('Order cancelled', '<h1>This order was cancelled</h1><p class="muted">Order ' . h($id) . '</p><p>Questions? Message me on Discord or reply to my email.</p>', true);
  if (($o['kind'] ?? '') === 'shop') {   // asset purchase: pay button, then the downloads
    $items = shop_items(); $ids = shop_ids($o); $ok = shop_paid($o); $li = '';
    foreach ($ids as $sid) $li .= '<li><span>' . h($items[$sid]['name']) . '</span>' . ($ok ? '<a class="pp" style="padding:8px 16px;margin:0;background:#c93a6a;color:#fff" href="' . h(shop_link($o, $sid, $SITE)) . '">Download .zip</a>' : '<em>' . money2($items[$sid]['price']) . '</em>') . '</li>';
    page('Order ' . $id, '<style>.sl{list-style:none;padding:0;margin:16px 0}.sl li{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid #fde9f0}.sl em{font-style:normal;color:#a8607a}.how{background:#f6f0fb;border-radius:10px;padding:10px 14px;font-size:14px}</style>'
      . '<h1>' . ($ok ? 'Your downloads ♡' : 'Almost there ♡') . '</h1><p class="muted">Order <b>' . h($id) . '</b> · VTuber assets · ' . money2((float)$o['total']) . '</p><ul class="sl">' . $li . '</ul>'
      . ($ok ? '<p class="how">How to use: unzip the file and put the folder in your VTube Studio Items folder (in VTube Studio open the item menu and click the folder button), then load the item and pin it to your model.</p><p class="muted">Personal use on stream and in videos is included. Please do not resell or share the files.</p>'
             : (!empty($_GET['paid']) ? '<p>Thank you! PayPal is confirming your payment. This page unlocks your downloads in a moment, and the links come by email too.</p><script>setTimeout(function(){location.reload()},8000)</script>'
                : '<a class="pp" href="' . h(pay_link($o, $SITE)) . '">Pay ' . money2(pay_amount($o)) . ' with PayPal</a><p class="muted">Your downloads unlock right after payment (and come by email).</p>')), true);
  }
  $paid = (float)$o['paid']; $total = (float)$o['total']; $done = $o['status'] === 'done';
  $stage = (string)($o['stage'] ?? ''); $si = array_search($stage, STAGES, true);
  $started = $done || $o['status'] === 'in_progress' || $si !== false;
  $waitPrice = $o['kind'] === 'custom' && empty($o['approved']) && $paid <= 0;
  $steps = [['Order received', date('M j, Y', (int)$o['created']), true],
            ['Payment', $waitPrice ? 'Keiko is checking your idea and price; your invoice comes by email' : ($paid >= $total - 0.01 && $total > 0 ? 'Paid in full' : ($paid > 0 ? money2($paid) . ' of ' . money2($total) . ' paid' : 'Waiting for payment')), $paid > 0 || $done]];
  foreach (STAGES as $i => $nm) $steps[] = [$nm, '', $done || ($si !== false && $i <= $si)];
  $dv = deliv_info($o); $dvFiles = $dv ? deliv_files((string)$o['id']) : [];
  $steps[] = ['Delivered', $done ? ($dv ? 'Your files are ready below (also sent by email). Enjoy your art! ♡' : 'Your files were sent by email. Enjoy your art! ♡') : 'Final files come by email', $done];
  $cur = -1; foreach ($steps as $i => $x) if ($x[2]) $cur = $i;
  $li = '';
  foreach ($steps as $i => $x) {
    $c = $x[2] ? ($i === $cur && !$done ? 'now' : 'ok') : 'todo';
    $li .= '<li class="' . $c . '"><b>' . h($x[0]) . '</b>' . ($x[1] !== '' ? '<span>' . h($x[1]) . '</span>' : '') . '</li>';
  }
  $note = trim((string)($o['stage_note'] ?? ''));
  $ready = date('M j, Y', (int)$o['created'] + 21 * 86400);
  $pay = !$done && !$waitPrice && pay_amount($o) > 0 ? '<a class="pp" href="' . h(pay_link($o, $SITE)) . '">Pay ' . money2(pay_amount($o)) . ' with PayPal</a>' : '';
  page('Order ' . $id,
    '<style>.tl{list-style:none;margin:18px 0;padding:0}.tl li{position:relative;padding:0 0 18px 30px}.tl li::before{content:"";position:absolute;left:0;top:2px;width:16px;height:16px;border-radius:50%;border:2px solid #fbd3e0;background:#fff;box-sizing:border-box}'
    . '.tl li::after{content:"";position:absolute;left:7px;top:20px;bottom:0;width:2px;background:#fbd3e0}.tl li:last-child::after{display:none}.tl li.ok::before{background:#f2628f;border-color:#f2628f}.tl li.now::before{border-color:#f2628f;box-shadow:0 0 0 4px #ffe1ec}'
    . '.tl li.todo b{color:#98546e;font-weight:400}.tl span{display:block;font-size:13px;color:#98546e}.note{background:#fff0f5;border-left:3px solid #f2628f;border-radius:8px;padding:10px 14px;white-space:pre-wrap}'
    . '.dlbox{border:1px solid #fbd3e0;border-radius:14px;padding:14px 16px;margin:16px 0;background:#fffafc}.dlbox h2{margin:0 0 8px;font-size:18px;color:#c93a6a}.dlbox ul{margin:0;padding:0;list-style:none}.dlbox li{padding:7px 0;border-bottom:1px solid #fde9f0;display:flex;justify-content:space-between;gap:10px;align-items:center}.dlbox li:last-child{border:0}.dlbox li span{font-size:12px;color:#98546e;white-space:nowrap}.dlf{color:#c93a6a;font-weight:bold;word-break:break-all}</style>'
    . '<h1>Your order ♡</h1><p class="muted">Order <b>' . h($id) . '</b> · ' . h(trim($o['service'] . ' · ' . $o['package'], ' ·')) . '</p>'
    . ($note !== '' ? '<p class="note"><b>Update from Keiko' . ((int)$o['stage_at'] ? ' · ' . date('M j', (int)$o['stage_at']) : '') . ':</b><br>' . h($note) . '</p>' : '')
    . '<ol class="tl">' . $li . '</ol>'
    . (!$done ? '<p>Ready by about <b>' . h($ready) . '</b> (3 weeks at most' . ($started ? '' : ', counted from your order') . '). I email you at every stage.</p>' : '')
    . (function () use ($o, $dv, $dvFiles, $SITE) {
        if (!$dv || (!$dvFiles && empty($dv['links']))) return '';
        $li = '';
        foreach ($dvFiles as $f) $li .= '<li><a class="dlf" href="' . h(deliv_link($o, $f['name'], $SITE)) . '" download>' . h($f['name']) . '</a> <span>' . max(0.1, round($f['size'] / 1048576, 1)) . ' MB</span></li>';
        foreach ($dv['links'] ?? [] as $l) $li .= '<li><a class="dlf" href="' . h($l) . '" target="_blank" rel="noopener">' . h(mb_strimwidth($l, 0, 60, '…')) . '</a> <span>link</span></li>';
        return '<div class="dlbox"><h2>Your files ♡</h2><ul>' . $li . '</ul>'
          . ($dvFiles ? '<p class="muted">Please save them to your device: these downloads work until ' . h(date('M j, Y', (int)$dv['at'] + DELIV_DAYS * 86400)) . '.</p>' : '') . '</div>';
      })()
    . $pay . order_chat_html($o, (string)($_GET['cm'] ?? '')) . '<div id="rv"></div>' . review_form($o, ['sent' => 'Thank you! Keiko will approve your review soon.', 'short' => '!Please write at least 20 characters.', 'done' => 'Your review is already published. Thank you!'][(string)($_GET['rv'] ?? '')] ?? '') . (function () use ($o, $SITE) { try { stamp_code((string)$o['email']); return stamp_html((string)$o['email'], $SITE); } catch (Throwable $e) { return ''; } })(), true);
}

/* =================== public: new order =================== */
if (($_GET['a'] ?? '') === 'submit') {
  if (!$_POST) fail(413, 'Your reference files are too big to upload. Please attach smaller images, or paste links instead.');
  if (!empty($_POST['_honey'])) jout(200, ['id' => 'REQ-0000-0000', 'pay_url' => '']);
  $dry = !empty($_POST['_dryrun']);                               // test mode: validates everything, saves/sends nothing
  $secs = isset($_POST['_t']) ? (int)$_POST['_t'] : -1;            // seconds the client spent on the order page
  if (!$dry && !$HTML_MODE && $secs < 3) jout(200, ['id' => 'REQ-0000-0000', 'pay_url' => '']);   // bots: pretend success, save nothing
  rate_limit(($dry ? 'dry:' : 'order:') . client_ip(), $dry ? 40 : 20, 3600);
  if (!$dry) rate_limit('orderday:' . client_ip(), 40, 86400);

  $skip = ['svc', 'pkg', 'add', 'mxType', 'mxSize', 'Request ID', 'Estimated total (USD)', 'Amount due now (USD)'];
  $fields = [];
  foreach ($_POST as $k => $v) {
    if (!is_string($v) || !is_string($k) || $k === '' || $k[0] === '_') continue;
    $label = clean(str_replace('_', ' ', $k), 60);              // PHP turns spaces in field names into "_"
    if ($label === 'email') $label = 'Email';
    if (in_array($label, $skip, true) || count($fields) >= 30) continue;
    $fields[$label] = clean($v, $label === 'Details' ? 4000 : 400);
  }
  $name = $fields['Name'] ?? ''; $service = $fields['Service'] ?? ''; $email = $fields['Email'] ?? '';
  if ($name === '' || $service === '' || ($fields['Details'] ?? '') === '') fail(400, 'Please fill in your name and describe your request.');
  if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail(400, 'Please check your email address.');
  if ($email === '' && ($fields['Discord'] ?? '') === '') fail(400, 'Please enter your email, so I can send you your invoice.');
  if (mb_strlen(trim((string)($fields['Discord'] ?? ''))) < 2) fail(400, 'Please add your Instagram, X, Discord or TikTok username, so I can reach you.');   // social media is required (owner, 4 Dec 2026)

  if (!$dry && $email !== '') rate_limit('ordermail:' . strtolower($email), 8, 86400);   // at most 8 order emails a day to one address
  $kind = $service === 'Custom Inquiry' ? 'custom' : 'request';
  $plan = (string)($fields['Payment plan'] ?? 'Full payment');
  $plan = strpos($plan, '50/50') !== false ? '50/50' : (preg_match('/3x|3×/iu', $plan) ? '3x installments' : 'Full payment');   // only the three plans of the order form (anti-cheat 24 Dec 2026)
  $fields['Payment plan'] = $plan;
  if ($kind === 'custom') {
    $price = round((float)str_replace(',', '.', (string)($_POST['_price'] ?? 0)), 2);
    if ($price < 5 || $price > 10000) fail(400, 'Please enter your price ($5 – $10,000).');
    $com = ($fields['Usage'] ?? '') === 'Commercial' ? COMMERCIAL_FEE : 0.0;
    $tax = round(($price + $com) * TAX_RATE, 2); $total = round($price + $com + $tax, 2); $due = $total; $plan = 'Full payment';
  } else {
    $price = 0.0; $tax = 0.0; $com = 0.0;
    $tRaw = $_POST['_total'] ?? preg_replace('/[^0-9.]/', '', (string)($_POST['Estimated_total_(USD)'] ?? '0'));
    $total = round(min(100000, max(0, (float)$tRaw)), 2);
    $k = strpos($plan, '50/50') !== false ? 0.5 : (preg_match('/3x|3×/iu', $plan) ? 1 / 3 : 1);
    $due = $total > 0 ? ceil(round($total * $k * 100, 6)) / 100 : 0.0;
  }
  // invoice lines (as shown in the order form); checked against the total
  $lines = []; $nyShown = false;
  if ($kind === 'custom') $lines = array_merge([['Custom commission (' . ($fields['Usage'] ?? 'Personal') . ' use)', $price]], $com > 0 ? [['Commercial / merch rights', $com]] : [], [['PayPal fee (13%)', $tax]]);
  else {
    $lj = json_decode((string)($_POST['_lines'] ?? ''), true); $raw = [];
    if (is_array($lj)) foreach (array_slice($lj, 0, 60) as $l)
      if (is_array($l) && count($l) >= 2 && is_string($l[0]) && is_numeric($l[1])) { $raw[] = [$l[0], (float)$l[1]]; if (strpos($l[0], NEWYEAR_LINE) !== false) $nyShown = true; }
    $chk = check_lines($raw);   // every price comes from prices.json (security audit 11 Dec 2026: the browser total was trusted before)
    if (!$chk) fail(409, 'Some prices changed since this page (or your cart) was loaded. Please refresh the page and send the order again. If it still fails, remove the item from your cart and add it again.');
    [$lines, $okSvcs, $okPkgs] = $chk;
    $sub0 = round(array_sum(array_column($lines, 1)), 2); $tax = round($sub0 * TAX_RATE, 2);
    $lines[] = ['PayPal fee (13%)', $tax]; $total = round($sub0 + $tax, 2);
    $due = $total > 0 ? ceil(round($total * $k * 100, 6)) / 100 : 0.0;
    $service = implode(' + ', array_values(array_unique($okSvcs))); $fields['Service'] = $service;
    $fields['Package'] = implode('; ', $okPkgs);   // service and package names come from prices.json, never free text (they appear in emails)
    // 13% PayPal fee on every order: the order form sends it as its own line; add it here when it is missing (e.g. an old cached page)
    $ti = -1; foreach ($lines as $i => $l) if (preg_match('/^(PayPal fee|Tax) \(13%\)/', $l[0])) { $ti = $i; $lines[$i][0] = 'PayPal fee (13%)'; }   // pages cached before 24 Nov 2026 still send "Tax (13%)"
    if ($total > 0 && $ti < 0 && !empty($_POST['_taxed'])) { $tax = round($total - $total / (1 + TAX_RATE), 2); }   // total already includes tax, the lines just did not add up
    elseif ($total > 0 && $ti < 0) { $tax = round($total * TAX_RATE, 2); $lines[] = ['PayPal fee (13%)', $tax]; $total = round($total + $tax, 2); }
    elseif ($ti >= 0) {   // never trust the tax amount from the browser: recompute it from the other lines
      $sub = 0.0; foreach ($lines as $i => $l) if ($i !== $ti) $sub += $l[1];
      $tax = round($sub * TAX_RATE, 2); $lines[$ti][1] = $tax; $total = round($sub + $tax, 2);
    }
    // prize code: the server always recomputes the discount (never trusts the browser's line)
    $coupon = isset($fields['Coupon code']) && $fields['Coupon code'] !== '' ? coupon_lookup($fields['Coupon code']) : null;
    $lines = array_values(array_filter($lines, function ($l) { return !preg_match('/^(Christmas|Prize) code/', $l[0]); }));
    $fi = -1; foreach ($lines as $i => $l) if (preg_match('/^PayPal fee \(13%\)/', $l[0])) $fi = $i;
    if ($fi >= 0 && $total > 0) {
      $sub = 0.0; foreach ($lines as $i => $l) if ($i !== $fi) $sub += $l[1];
      $disc = ($coupon && $coupon['valid'] && !$coupon['used'] && $coupon['percent'] > 0) ? round($sub * $coupon['percent'] / 100, 2) : 0.0;
      if ($disc > 0) array_splice($lines, $fi, 0, [['Prize code ' . $coupon['code'] . ' (' . $coupon['percent'] . '% off)', -$disc]]);
      $fi = -1; foreach ($lines as $i => $l) if (preg_match('/^PayPal fee \(13%\)/', $l[0])) $fi = $i;
      $tax = round(($sub - $disc) * TAX_RATE, 2); $lines[$fi][1] = $tax; $total = round($sub - $disc + $tax, 2);
      $due = $total > 0 ? ceil(round($total * $k * 100, 6)) / 100 : 0.0;
    }
    if ($coupon && $coupon['valid'] && !$coupon['used']) $fields['Coupon code'] = $coupon['code'] . ' · ' . $coupon['prize'] . ($coupon['percent'] ? ' (applied)' : ' (add by hand)');
    elseif ($coupon) $fields['Coupon code'] = $coupon['code'] . ($coupon['valid'] ? ' · already used, not applied' : ' · not found, not applied');
    $price = round($total - $tax, 2);
    $pre = 0.0; foreach ($lines as $l) if (!preg_match('/^(PayPal fee|Christmas code|Prize code)/', (string)$l[0])) $pre += (float)$l[1];
    if ($plan === '3x installments' && $pre < 149.99) fail(400, '3 payments are available for orders above $150. Please choose full payment or 50/50.');   // same rule as the order form
    $due = $total > 0 ? ceil(round($total * $k * 100, 6)) / 100 : 0.0;
  }
  // friend code: the friend who shared it gets a stamp once this order is paid (no price change)
  $refEmail = '';
  if (($fields['Friend code'] ?? '') !== '') {
    $fc = strtoupper(trim($fields['Friend code'])); $owner = '';
    try { $owner = stamp_owner($fc); } catch (Throwable $e) {}
    if ($owner !== '' && $owner !== strtolower(trim($email))) { $refEmail = $owner; $fields['Friend code'] = "$fc · valid (stamp for the friend when paid)"; }
    else $fields['Friend code'] = $fc . ($owner !== '' ? ' · own code, not counted' : ' · not found');
  }

  $db = db();
  $slug = name_slug($name); $prefix = $slug !== '' ? $slug . '-' : ($kind === 'custom' ? 'INV-' : 'REQ-');   // order ID starts with the client's first name
  do { $id = $prefix . date('md') . '-' . random_int(1000, 9999); } while (id_used($db, $id));

  // reference files
  $files = []; $report = []; $skippedNames = []; $dir = data_dir() . '/order-files/' . $id;
  $allowed = ALLOWED_EXT;
  foreach ($_FILES as $f) {
    if (!is_array($f) || !isset($f['error']) || is_array($f['error']) || $f['error'] === UPLOAD_ERR_NO_FILE) continue;
    $nm = clean((string)($f['name'] ?? 'file'), 80); $err = (int)$f['error']; $ext = strtolower(pathinfo($nm, PATHINFO_EXTENSION));
    $why = '';
    if (count($files) >= MAX_FILES) $why = 'too many files';
    elseif ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int)$f['size'] > MAX_FILE_BYTES) $why = 'too big';
    elseif ($err !== UPLOAD_ERR_OK) $why = 'upload error ' . $err;
    elseif (!in_array($ext, $allowed, true)) $why = 'file type not allowed';
    elseif (!file_sig_ok((string)$f['tmp_name'], $ext)) $why = 'not a real ' . $ext . ' file';
    elseif (!$dry && !upload_quota_take((int)$f['size'])) $why = 'daily upload limit';   // INP-04: same 300 MB a day as the background upload
    if ($why === '') {
      $base = substr(preg_replace('/[^A-Za-z0-9\-]+/', '_', pathinfo($nm, PATHINFO_FILENAME)) ?: 'file', 0, 40);
      $safe = (count($files) + 1) . '-' . (trim($base, '_') ?: 'file') . '.' . $ext;
      if ($dry) $files[] = ['name' => $safe, 'size' => (int)$f['size'], 'type' => mime_of($ext)];
      else {
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (@move_uploaded_file($f['tmp_name'], "$dir/$safe")) $files[] = ['name' => $safe, 'size' => (int)$f['size'], 'type' => mime_of($ext)];
        else $why = 'could not save';
      }
    }
    if ($why !== '') $skippedNames[] = $nm;
    $report[] = ['name' => $nm, 'size' => (int)($f['size'] ?? 0), 'ok' => $why === '', 'why' => $why];
  }
  $upTok = (string)($_POST['_up_token'] ?? '');
  if (preg_match('/^[a-f0-9]{32}$/', $upTok)) {
    $tdir = data_dir() . '/tmp-uploads/' . $upTok;
    foreach (array_slice(array_filter(explode(',', (string)($_POST['_up_files'] ?? ''))), 0, MAX_FILES) as $fid) {
      if (!preg_match('/^[a-f0-9]{16}$/', $fid)) continue;
      $meta = json_decode((string)@file_get_contents("$tdir/$fid.json"), true);
      $src = is_array($meta) ? "$tdir/$fid." . ($meta['ext'] ?? '') : '';
      $nm = is_array($meta) ? (string)$meta['name'] : 'a reference file';
      $why = '';
      if (!$src || !is_file($src)) $why = 'upload not finished';
      elseif (count($files) >= MAX_FILES) $why = 'too many files';
      if ($why === '') {
        $safe = safe_file($nm, count($files) + 1, (string)$meta['ext']);
        if ($dry) $files[] = ['name' => $safe, 'size' => (int)$meta['size'], 'type' => mime_of((string)$meta['ext'])];
        else {
          if (!is_dir($dir)) @mkdir($dir, 0700, true);
          if (@rename($src, "$dir/$safe")) $files[] = ['name' => $safe, 'size' => (int)$meta['size'], 'type' => mime_of((string)$meta['ext'])];
          else $why = 'could not save';
        }
      }
      if ($why !== '') $skippedNames[] = $nm;
      $report[] = ['name' => $nm, 'size' => (int)($meta['size'] ?? 0), 'ok' => $why === '', 'why' => $why, 'via' => 'background'];
    }
    rrmdir($tdir);
  }
  if (mt_rand(1, 20) === 1) cleanup_tmp();
  $skipped = count($skippedNames);
  // New Year bonus (owner, 4 Dec 2026; off since 31 Dec 2026): free stream background with every VTuber order between the NEWYEAR_* dates (WIB). The server writes the $0 line itself, only when the page showed the bonus
  $lines = array_values(array_filter($lines, function ($l) { return strpos((string)$l[0], NEWYEAR_LINE) !== 0; }));
  if ($nyShown && $kind !== 'custom' && in_array('VTuber', array_map('trim', explode('+', $service)), true) && time() >= strtotime(NEWYEAR_FROM . ' 00:00:00 +0700') && time() <= strtotime(NEWYEAR_UNTIL . ' 23:59:59 +0700')) {
    $fi = count($lines); foreach ($lines as $j => $l) if (preg_match('/^PayPal fee/', (string)$l[0])) { $fi = $j; break; }
    array_splice($lines, $fi, 0, [[NEWYEAR_LINE, 0.0]]);
  }
  if ($dry) {
    $pdfInfo = null;
    try { $pdfInfo = strlen(order_pdf(['id' => $id, 'kind' => $kind, 'name' => $name, 'email' => $email, 'discord' => $fields['Discord'] ?? '', 'service' => $service,
            'package' => $fields['Package'] ?? '', 'plan' => $plan, 'price' => $price, 'tax' => $tax, 'total' => $total, 'due' => $due, 'created' => time(),
            'fields' => json_encode($fields, JSON_UNESCAPED_UNICODE), 'files' => json_encode($files), 'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE)])); }
    catch (Throwable $e) { $pdfInfo = 'error: ' . $e->getMessage(); }
    jout(200, ['id' => $id, 'kind' => $kind, 'price' => $price, 'tax' => $tax, 'total' => $total, 'due' => $due, 'plan' => $plan, 'lines' => $lines,
               'pay_url' => ($total > 0 && $kind !== 'custom') ? $SITE . 'order-api.php?a=pay&id=' . $id . '&k=dryrun0000000000' : '', 'date' => date('M j, Y'), 'emailed' => false, 'notified' => false, 'pdf' => $pdfInfo,
               'files' => count($files), 'skipped_files' => $skipped, 'skipped_names' => $skippedNames, 'dry_run' => true, 'file_report' => $report]);
  }

  $o = ['id' => $id, 'kind' => $kind, 'name' => $name, 'email' => $email, 'discord' => $fields['Discord'] ?? '',
        'service' => $service, 'package' => $fields['Package'] ?? '', 'plan' => $plan, 'price' => $price, 'tax' => $tax,
        'total' => $total, 'due' => $due, 'fields' => json_encode($fields, JSON_UNESCAPED_UNICODE), 'files' => json_encode($files)];
  $now = time(); $vkey = bin2hex(random_bytes(8));
  if ($email !== '') { try { $db->prepare('UPDATE carts SET done = 1 WHERE email = ?')->execute([$email]); } catch (Throwable $e) {} }   // they ordered: no cart reminder
  $db->beginTransaction();   // the prize code is claimed together with the order: one use per code, also when two orders arrive in the same second
  try {
    if (!empty($coupon) && $coupon['valid'] && !$coupon['used']) {
      $cq = $db->prepare('INSERT OR IGNORE INTO coupons_used(code, order_id, used) VALUES(?,?,?)'); $cq->execute([$coupon['code'], $id, time()]);
      if ($cq->rowCount() === 0) { $db->rollBack(); fail(409, 'This prize code was just used on another order. Please remove it from the form and send the order again.'); }
    }
    $db->prepare('INSERT INTO orders(id,kind,status,name,email,discord,service,package,plan,price,tax,total,due,fields,files,created,updated,paid,view_key,lines,ref_email)
                  VALUES(?,?,\'new\',?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?)')
       ->execute([$id, $kind, $name, $email, $o['discord'], $service, $o['package'], $plan, $price, $tax, $total, $due, $o['fields'], $o['files'], $now, $now, $vkey, json_encode($lines, JSON_UNESCAPED_UNICODE), $refEmail]);
    $db->commit();
  } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
  $myCode = ''; try { $myCode = stamp_code($email); } catch (Throwable $e) {}

  // the client can pay right away with PayPal (amount filled in); Keiko refunds in full if she cannot take the order
  $payUrl = ($total > 0 && $kind !== 'custom') ? pay_link(['id' => $id, 'view_key' => $vkey], $SITE) : '';   // instant order like Etsy; a Custom Inquiry waits until Keiko agrees the price and sends the invoice (owner, 24 Nov 2026)
  $dateStr = date('M j, Y');

  // ---- email to Keiko ----
  $rows = '';
  $sum = $kind === 'custom'
    ? ['Client price' => money2($price)] + ($com > 0 ? ['Commercial / merch rights' => money2($com)] : []) + ['PayPal fee (13%)' => money2($tax), 'Total (paid upfront)' => money2($total)]
    : ['Total (incl. 13% PayPal fee)' => money2($total), 'Due now' => money2($due) . " ($plan)"];
  foreach ($sum + $fields as $k => $v) $rows .= '<tr><th align="left" valign="top" style="padding:6px 12px 6px 0;color:#a8607a;font-weight:500;white-space:nowrap">' . h((string)$k) . '</th><td style="padding:6px 0;white-space:pre-wrap">' . h((string)$v) . '</td></tr>';
  $fileNote = $files ? count($files) . ' reference file(s)' : 'No files';
  $attach = []; $bytes = 0;
  foreach ($files as $f) { $bytes += $f['size']; if ($bytes <= MAIL_ATTACH_MAX) $attach[] = ['path' => "$dir/{$f['name']}", 'name' => $f['name'], 'type' => $f['type']]; }
  if (count($attach) < count($files)) $fileNote .= ' (open the admin inbox to see all files)';
  $titleTxt = $kind === 'custom' ? "New custom order — " . money2($total) . " incl. PayPal fee [$id]" : "New request: $service (" . $o['package'] . ") — " . money2($total) . " [$id]";
  $html = '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px"><h2 style="color:#f2628f;margin:0 0 6px">' . h($titleTxt) . '</h2>'
        . '<p style="margin:0 0 14px;color:#a8607a">' . h($dateStr) . ' · ' . h($fileNote) . ' · <a href="' . h($SITE) . 'admin/">Open admin → Orders</a></p>'
        . '<table cellspacing="0" style="border-collapse:collapse;font-size:14px">' . $rows . '</table>'
        . '<p style="margin-top:14px;color:#a8607a">Invoice PDF (send it to the client): <a href="' . h(pdf_link(['id' => $id, 'view_key' => $vkey], $SITE)) . '">open PDF</a> · also in admin → Orders.</p></div>';
  $text = $titleTxt . "\n\n";
  foreach ($sum + $fields as $k => $v) $text .= "$k: $v\n";
  $text .= "\n$fileNote\nAdmin: {$SITE}admin/\n";
  if (smtp_cfg() && $bytes > 3 * 1048576) { $attach = []; $text .= "(Reference files: open the admin inbox.)\n"; }   // big files stay in the admin, so the order form answers quickly
  $mailed = false; $ownerSkip = !mail_ok('owner');   // Keiko's own copy counts in the daily email limit too (audit LAIN-05); over it, Discord and the admin inbox still have the order,
  // and the page sends no backup copy either: that backup goes through FormSubmit (a third party), so strangers must not be able to switch it on (audit LAIN-11)
  if (!$ownerSkip) {
    $mailed = send_mail(OWNER_EMAIL, $titleTxt, $html, $text, $email, $attach);
    if ($attach && !$mailed) $mailed = send_mail(OWNER_EMAIL, $titleTxt, $html, $text . "\n(Files were too big for email — see the admin inbox.)", $email);
  }

  // ---- confirmation / invoice email to the client ----
  $clientMailed = false;
  if ($email !== '') {
    $cn = h(mb_substr(no_links($name), 0, 40) ?: 'there');
    if ($kind === 'custom') {
      $subj = "Your KeikoArts custom request $id";
      $body = "<p>Hi $cn, thank you for your custom request at KeikoArts! ♡ I check your idea and the price you suggested, and reply within 6 hours (WIB). Once we agree on the price, I email your invoice with a one-click PayPal link.</p>"
            . '<table cellspacing="0" style="border-collapse:collapse;font-size:14px;min-width:280px">'
            . '<tr><td colspan="2" style="padding:0 0 8px;color:#a8607a">Order <b style="color:#f2628f">' . h($id) . '</b> · ' . h($dateStr) . '</td></tr>'
            . '<tr><td style="padding:4px 16px 4px 0">Custom commission (' . h($fields['Usage'] ?? 'Personal') . ' use)</td><td align="right">' . money2($price) . '</td></tr>'
            . ($com > 0 ? '<tr><td style="padding:4px 16px 4px 0">Commercial / merch rights</td><td align="right">' . money2($com) . '</td></tr>' : '')
            . '<tr><td style="padding:4px 16px 4px 0">PayPal fee (13%)</td><td align="right">' . money2($tax) . '</td></tr>'
            . '<tr><td style="padding:8px 16px 4px 0;border-top:1px solid #fbd3e0"><b>Suggested total (USD)</b></td><td align="right" style="border-top:1px solid #fbd3e0;padding-top:8px"><b>' . money2($total) . '</b></td></tr></table>';
      $txt = "Hi " . (mb_substr(no_links($name), 0, 40) ?: 'there') . ", thank you for your custom request at KeikoArts!\nI check your idea and the price you suggested, and reply within 6 hours (WIB). Once we agree on the price, I email your invoice with a one-click PayPal link.\n\nREQUEST $id · $dateStr\nCustom commission: " . money2($price) . ($com > 0 ? "\nCommercial / merch rights: " . money2($com) : '') . "\nPayPal fee (13%): " . money2($tax) . "\nSUGGESTED TOTAL: " . money2($total) . " USD\n\n";
    } else {
      $subj = "Your KeikoArts request $id";
      $body = "<p>Hi $cn, thank you for your commission request at KeikoArts! ♡</p><p>Order ID: <b style=\"color:#f2628f\">" . h($id) . '</b><br>Service: ' . h($service . ' (' . $o['package'] . ')') . '<br>Estimated total: ' . money2($total) . '<br>Payment plan: ' . h($plan) . '</p>';
      $txt = "Hi " . (mb_substr(no_links($name), 0, 40) ?: 'there') . ", thank you for your commission request at KeikoArts!\n\nOrder ID: $id\nService: $service ({$o['package']})\nEstimated total: " . money2($total) . "\nPayment plan: $plan\n\n";
    }
    $pdfUrl = pdf_link(['id' => $id, 'view_key' => $vkey], $SITE); $trackUrl = track_link(['id' => $id, 'view_key' => $vkey], $SITE);
    if ($payUrl !== '') {
      $body .= '<p style="margin:16px 0"><a href="' . h($payUrl) . '" style="display:inline-block;background:#ffc439;color:#003087;font-weight:bold;text-decoration:none;padding:12px 22px;border-radius:999px">Pay ' . money2($due) . ' with PayPal</a></p>'
             . '<p>One click, the amount is already filled in (card or PayPal balance). ' . ($due < $total ? 'This is your first payment (' . h($plan) . '). ' : '') . "Full refund if I can't take your order.</p>"
             . '<p>Your invoice (PDF): <a href="' . h($pdfUrl) . '">open invoice</a></p>';
      $txt .= "Pay " . money2($due) . " with PayPal (one click, the amount is already filled in):\n$payUrl\n" . ($due < $total ? "This is your first payment ($plan).\n" : '') . "Full refund if I can't take your order.\n\nYour invoice (PDF): $pdfUrl\n\n";
    }
    $body .= '<p>Follow your order (progress at every stage): <a href="' . h($trackUrl) . '">track your order</a></p>';
    $txt .= "Follow your order: $trackUrl\n\n";
    $body .= '<p style="background:#f6f0fb;border-radius:8px;padding:10px 14px"><b>Make sure my emails reach you:</b> I send your sketch previews and final files by email. Please reply "got it" to this email or add this address to your contacts. If this email landed in Spam or Promotions, tap "Not spam".</p>';
    $txt .= "Make sure my emails reach you: I send your sketch previews and final files by email. Please reply \"got it\" to this email or add this address to your contacts. If this email landed in Spam or Promotions, mark it \"Not spam\".\n\n";
    if ($myCode !== '') {
      $body .= '<p style="background:#fff0f5;border-radius:8px;padding:10px 14px"><b>Your stamp card ♡</b> Every paid order of $' . STAMP_MIN_USD . '+ is 1 stamp, yours or a friend\'s. 5 stamps, or $' . number_format(STAMP_CARD_USD) . ' in orders together, = 1 free art. Your friend code: <b>' . h($myCode) . '</b> · share link: ' . h($SITE . '?friend=' . $myCode) . '</p>';
      $txt .= "Your stamp card: every paid order of $" . STAMP_MIN_USD . "+ is 1 stamp, yours or a friend's. 5 stamps, or $" . number_format(STAMP_CARD_USD) . " in orders together, = 1 free art.\nYour friend code: $myCode\nShare link: {$SITE}?friend=$myCode\n\n";
    }
    $body .= '<p>' . ($payUrl !== '' ? 'Your slot is secured as soon as the payment comes in, and I start working.' : 'Once we agree on the price, you get your invoice with a one-click PayPal link (card or PayPal balance).') . '</p><p>Want to chat on Discord? <a href="' . DISCORD_USER . '">Join my server</a> and send your order ID <b>' . h($id) . '</b>.</p><p>— Keiko, KeikoArts</p>';
    $txt .= ($payUrl !== '' ? "Your slot is secured as soon as the payment comes in, and I start working." : "Once we agree on the price, you get your invoice with a one-click PayPal link (card or PayPal balance).") . "\nWant to chat on Discord? Join my server and send your order ID $id:\n" . DISCORD_USER . "\n\n— Keiko, KeikoArts";
    $clientMailed = mail_ok('order') && send_mail($email, $subj, '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px">' . $body . '</div>', $txt, OWNER_EMAIL);
  }
  $db->prepare('UPDATE orders SET mailed = ? WHERE id = ?')->execute([$mailed ? 1 : 0, $id]);
  after_response(function () use ($cfg, $id) {
    $st = db()->prepare('SELECT * FROM orders WHERE id = ?'); $st->execute([$id]); $row = $st->fetch(); $st->closeCursor();
    if ($row) discord_order($cfg, $row);
  });

  if ($HTML_MODE) {
    $rowsH = $kind === 'custom'
      ? '<tr><td>Custom commission (' . h($fields['Usage'] ?? 'Personal') . ' use)</td><td>' . money2($price) . '</td></tr>' . ($com > 0 ? '<tr><td>Commercial / merch rights</td><td>' . money2($com) . '</td></tr>' : '') . '<tr><td>PayPal fee (13%)</td><td>' . money2($tax) . '</td></tr><tr class="tot"><td>Total due (USD)</td><td>' . money2($total) . '</td></tr>'
      : '<tr><td>' . h($service . ' (' . $o['package'] . ')') . '</td><td>' . money2($total) . '</td></tr><tr class="tot"><td>Total incl. 13% PayPal fee (' . h($plan) . ')</td><td>' . money2($total) . '</td></tr>';
    page('Order sent',
      '<h1>Order sent! ♡</h1><p class="muted">Order ID <b>' . h($id) . '</b> · ' . h($dateStr) . '</p><p>Name <b>' . h($name) . '</b></p>'
      . '<table>' . $rowsH . '</table>'
      . '<p><b>Next step:</b> ' . ($kind === 'custom' ? 'I check your idea and price within 6 hours (WIB). Once we agree, I email your invoice with a one-click PayPal link.' : 'Pay with the PayPal link in your email to secure your slot (card or PayPal balance).') . '</p><p class="muted">Want to chat on Discord? <a class="back" href="' . DISCORD_USER . '">Join my Discord server</a> and send your order ID.</p>', true);
  }
  jout(200, ['id' => $id, 'kind' => $kind, 'price' => $price, 'tax' => $tax, 'total' => $total, 'due' => $due, 'plan' => $plan,
             'pay_url' => $payUrl, 'pay_copy' => $payUrl !== '' ? pay_only_link($id, $SITE) : '', 'pdf_url' => pdf_link(['id' => $id, 'view_key' => $vkey], $SITE), 'track_url' => track_link(['id' => $id, 'view_key' => $vkey], $SITE), 'friend_code' => $myCode, 'date' => $dateStr, 'emailed' => $clientMailed, 'notified' => $mailed || $ownerSkip, 'files' => count($files), 'skipped_files' => $skipped, 'skipped_names' => $skippedNames, 'key' => $vkey]);
}

/* =================== public: download a delivered file (private link from the tracking page / delivery email) =================== */
if (($_GET['a'] ?? '') === 'dl') {
  rate_limit('dl:' . client_ip(), 120, 3600);
  $nf = function () { http_response_code(404); page('File not found', '<h1>File not found</h1><p>This download link has expired or is wrong. Please message me on Discord and I will send your files again.</p>', true); };
  $id = (string)($_GET['id'] ?? ''); $k = (string)($_GET['k'] ?? ''); $f = (string)($_GET['f'] ?? '');
  if (!preg_match(ORDER_ID_RE, $id) || !preg_match('/^[a-f0-9]{16}$/', $k) || $f === '' || basename($f) !== $f) $nf();
  $st = db()->prepare('SELECT id, view_key, status FROM orders WHERE id = ?'); $st->execute([$id]); $o = $st->fetch(); $st->closeCursor();
  if (!$o || !hash_equals((string)$o['view_key'], $k) || $o['status'] === 'cancelled') $nf();
  $p = deliv_dir($id) . '/' . $f; if (!is_file($p)) $nf();
  while (ob_get_level()) ob_end_clean();
  header('Content-Type: ' . deliv_mime($f)); header('Content-Length: ' . filesize($p)); header('X-Content-Type-Options: nosniff');
  header('Content-Disposition: attachment; filename="' . str_replace('"', '', $f) . '"; filename*=UTF-8\'\'' . rawurlencode($f));
  header('Cache-Control: private, no-store');
  readfile($p); exit;
}

/* =================== admin: upload a shop file (the zip a buyer downloads), one per request =================== */
if (($_GET['a'] ?? '') === 'shopup') {
  require_admin($cfg, ['_auth' => (string)($_POST['_auth'] ?? '')]);
  $sid = (string)($_POST['id'] ?? ''); if (!isset(shop_items()[$sid])) fail(400, 'Unknown asset.');
  $u = $_FILES['f'] ?? null;
  if (!$u || ($u['error'] ?? 4) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$u['tmp_name'])) fail(413, 'Upload failed (max 9 MB per file).');
  if (strtolower(pathinfo((string)$u['name'], PATHINFO_EXTENSION)) !== 'zip') fail(400, 'Please upload the .zip file of this asset.');
  $fh = fopen((string)$u['tmp_name'], 'rb'); $sig = fread($fh, 2); fclose($fh); if ($sig !== 'PK') fail(400, 'This is not a zip file.');
  $dir = data_dir() . '/shop'; if (!is_dir($dir)) @mkdir($dir, 0700, true);
  if (!move_uploaded_file((string)$u['tmp_name'], shop_file($sid))) fail(500, 'Could not save the file.');
  jout(200, ['ok' => true]);
}

/* =================== admin: upload one delivery file (multipart, one file per request because the host allows 10 MB per request) =================== */
if (($_GET['a'] ?? '') === 'dup') {
  require_admin($cfg, ['_auth' => (string)($_POST['_auth'] ?? '')]);
  $o = order_row((string)($_POST['id'] ?? ''));
  $u = $_FILES['f'] ?? null;
  if (!$u || !is_array($u) || ($u['error'] ?? 4) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$u['tmp_name'])) fail(413, 'Upload failed. Each file can be at most 9 MB here; put bigger files (model, PSD) on Google Drive and paste the link.');
  $name = preg_replace('/[^\w.\-() ]+/u', '_', basename((string)$u['name'])) ?? ''; $name = trim(mb_substr($name, -90), ' .');
  $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  if ($name === '' || !in_array($ext, DELIV_EXT, true)) fail(400, 'This file type is not allowed (' . $ext . '). Allowed: ' . implode(', ', DELIV_EXT) . '.');
  $dir = deliv_dir($o['id']);
  if (dir_bytes($dir) + (int)$u['size'] > 300 * 1024 * 1024) fail(413, 'Too much for one order (300 MB). Put big files on Google Drive and paste the link.');
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) fail(500, 'Could not save the file.');
  if (!move_uploaded_file((string)$u['tmp_name'], "$dir/$name")) fail(500, 'Could not save the file.');
  jout(200, ['files' => deliv_files($o['id'])]);
}

/* =================== admin =================== */
$raw = file_get_contents('php://input', false, null, 0, 20000) ?: '';
$in = json_decode($raw, true);
if (!is_array($in)) fail(400, 'bad json');
require_admin($cfg, $in);
$action = (string)($in['action'] ?? '');
if (!in_array($action, ['count', 'list', 'get', 'pdf', 'brief', 'file', 'thumb', 'stats', 'settings_get', 'storage', 'ipnlog', 'shop_list', 'admin_log', 'pdflink', 'paylink'], true))
  admin_log($action, (string)($in['id'] ?? '') . (isset($in['status']) && is_string($in['status']) ? ' → ' . $in['status'] : '') . (isset($in['total']) && is_numeric($in['total']) ? ' total ' . $in['total'] : ''));

switch ($action) {
  case 'count': {
    jout(200, ['new' => (int)db()->query("SELECT COUNT(*) FROM orders WHERE status = 'new'")->fetchColumn()]);
  }
  case 'list': {
    $s = (string)($in['status'] ?? 'new');
    if (mt_rand(1, 5) === 1) { prune_files(); deliv_prune(); }
    $sql = 'SELECT id, kind, status, name, email, discord, service, package, plan, total, due, paid, files, created, stage, approved, files_removed, fields, lines, agreed_at, first_ok_at FROM orders';
    if ($s === 'open') { $st = db()->prepare("$sql WHERE status IN ('new','paid','in_progress') ORDER BY created DESC LIMIT 300"); $st->execute(); }
    elseif (in_array($s, STATUSES, true)) { $st = db()->prepare("$sql WHERE status = ? ORDER BY created DESC LIMIT 300"); $st->execute([$s]); }
    else { $st = db()->prepare("$sql ORDER BY created DESC LIMIT 300"); $st->execute(); }
    $cnew = []; try { foreach (chat_db()->query("SELECT order_id, unread_admin FROM conversations WHERE order_id <> '' AND unread_admin > 0")->fetchAll() as $x) $cnew[(string)$x['order_id']] = (int)$x['unread_admin']; } catch (Throwable $e) {}
    $rows = array_map(function ($r) use ($cnew) {
      $r['total'] = (float)$r['total']; $r['due'] = (float)$r['due']; $r['paid'] = (float)$r['paid']; $r['created'] = (int)$r['created']; $r['chat_new'] = $cnew[(string)$r['id']] ?? 0;
      $fl = json_decode((string)$r['files'], true) ?: []; $r['files'] = count($fl);
      // board cards (like VGen): a picture when the client sent an image, the client's deadline and rush
      $r['img'] = !(int)$r['files_removed'] && (bool)array_filter($fl, function ($f) { return (bool)preg_match('#^image/(png|jpe?g|webp|gif)$#', (string)($f['type'] ?? '')); });
      $fd = json_decode((string)$r['fields'], true) ?: []; $dl = (string)($fd['Deadline'] ?? ''); $r['deadline'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dl) ? $dl : '';
      $r['rush'] = strpos((string)$r['lines'], 'Rush delivery') !== false; $r['approved'] = (int)$r['approved']; $r['adj'] = adj_of((string)$r['lines']); $r['agreed_at'] = (int)$r['agreed_at']; $r['first_ok_at'] = (int)$r['first_ok_at'];
      unset($r['fields'], $r['lines'], $r['files_removed']);
      return $r; }, $st->fetchAll());
    $new = (int)db()->query("SELECT COUNT(*) FROM orders WHERE status = 'new'")->fetchColumn();
    jout(200, ['orders' => $rows, 'new' => $new]);
  }
  case 'get': {
    $o = order_row((string)($in['id'] ?? ''));
    foreach (['price', 'tax', 'total', 'due', 'paid'] as $k) $o[$k] = (float)$o[$k];
    $o['created'] = (int)$o['created']; $o['updated'] = (int)$o['updated']; $o['mailed'] = (int)$o['mailed']; $o['files_removed'] = (int)$o['files_removed'];
    $o['fields'] = json_decode((string)$o['fields'], true) ?: []; $o['files'] = json_decode((string)$o['files'], true) ?: [];
    $o['pay_url'] = paypal_link((float)$o['due'], $o['id'], order_label($o), $SITE);
    if (!preg_match('/^[a-f0-9]{16}$/', (string)$o['view_key'])) { $o['view_key'] = bin2hex(random_bytes(8)); db()->prepare('UPDATE orders SET view_key = ? WHERE id = ?')->execute([$o['view_key'], $o['id']]); }
    $o['pdf_url'] = pdf_link($o, $SITE);
    $o['pay_link'] = pay_link($o, $SITE); $o['pay_now'] = pay_amount($o); $o['track_url'] = track_link($o, $SITE); $o['stages'] = STAGES; $o['stage_at'] = (int)($o['stage_at'] ?? 0);
    $rem = round((float)$o['total'] - (float)$o['paid'], 2);
    $o['remaining'] = max(0, $rem); $o['adj'] = adj_of((string)($o['lines'] ?? '')); $o['agreed_at'] = (int)($o['agreed_at'] ?? 0);
    $o['first_ok_at'] = (int)($o['first_ok_at'] ?? 0);   // when the PayPal check first found the payments enough (admin "paid less than asked", audit LAIN-12)
    $o['remaining_url'] = $rem > 0 && $o['paid'] > 0 ? paypal_link($rem, $o['id'], order_label($o) . ', remaining balance', $SITE) : '';
    unset($o['view_key']);
    $o['review'] = review_row((string)$o['id']);
    $o['delivery'] = (object)deliv_info($o); $o['deliv_files'] = deliv_files((string)$o['id']); $o['deliv_days'] = DELIV_DAYS;
    if (is_3x($o) && (float)$o['paid'] > 0 && (float)$o['paid'] < (float)$o['total'] - 0.004) { $nx = inst_next($o); $o['inst'] = ['next' => $nx[0], 'amount' => $nx[1], 'billed' => round((float)$o['billed'], 2), 'open' => pay_amount($o)]; }
    try { if (filter_var((string)$o['email'], FILTER_VALIDATE_EMAIL)) { stamp_code((string)$o['email']); $o['stamps'] = stamp_card((string)$o['email']); $o['stamps']['per'] = STAMPS_PER_CARD; $o['stamps']['usd'] = STAMP_CARD_USD; } } catch (Throwable $e) {}
    try { $cv = order_chat($o, false); if ($cv) { $n = chat_db()->prepare("SELECT COUNT(*) FROM messages WHERE conv_id = ? AND sender IN ('admin','visitor')"); $n->execute([$cv['id']]); $o['chat'] = ['id' => (string)$cv['id'], 'unread' => (int)$cv['unread_admin'], 'n' => (int)$n->fetchColumn()]; } } catch (Throwable $e) {}
    $ps = db()->prepare('SELECT txn_id, amount, currency, payer, status, created FROM payments WHERE order_id = ? ORDER BY created'); $ps->execute([$o['id']]);
    $o['payments'] = array_map(function ($r) { $r['amount'] = (float)$r['amount']; $r['created'] = (int)$r['created']; return $r; }, $ps->fetchAll());
    jout(200, ['order' => $o]);
  }
  case 'paylink': {
    $o = order_row((string)($in['id'] ?? ''));
    $amt = round((float)($in['amount'] ?? 0), 2); if ($amt < 1 || $amt > 100000) fail(400, 'Please enter an amount between $1 and $100,000.');
    $note = clean((string)($in['note'] ?? ''), 40);
    jout(200, ['url' => paypal_link($amt, $o['id'], order_label($o) . ($note !== '' ? ", $note" : ''), $SITE)]);
  }
  case 'brief': {   // order brief only (details + reference images), for Keiko and the team
    $o = order_row((string)($in['id'] ?? ''));
    try { $pdf = order_pdf($o, null, true); } catch (Throwable $e) { fail(500, 'The brief could not be created: ' . $e->getMessage()); }
    header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $o['id'] . '-brief.pdf"'); header('Content-Length: ' . strlen($pdf));
    echo $pdf; exit;
  }
  case 'pdf': {
    $o = order_row((string)($in['id'] ?? ''));
    $t = isset($in['total']) && is_numeric($in['total']) ? round((float)$in['total'], 2) : null;
    if ($t !== null && ($t < 0 || $t > 100000)) fail(400, 'Please enter a total between $0 and $100,000.');
    try { $pdf = order_pdf($o, $t); } catch (Throwable $e) { fail(500, 'The PDF could not be created: ' . $e->getMessage()); }
    header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $o['id'] . '.pdf"'); header('Content-Length: ' . strlen($pdf));
    echo $pdf; exit;
  }
  case 'pdflink': {
    $o = order_row((string)($in['id'] ?? ''));
    $t = isset($in['total']) && is_numeric($in['total']) ? round((float)$in['total'], 2) : null;
    if ($t !== null && ($t < 0 || $t > 100000)) fail(400, 'Please enter a total between $0 and $100,000.');
    if (!preg_match('/^[a-f0-9]{16}$/', (string)$o['view_key'])) { $o['view_key'] = bin2hex(random_bytes(8)); db()->prepare('UPDATE orders SET view_key = ? WHERE id = ?')->execute([$o['view_key'], $o['id']]); }
    $tt = $t !== null && abs($t - (float)$o['total']) >= 0.005 ? $t : null;
    if ($tt !== null) $o = set_total($o, $tt);   // DAT-09: this invoice goes to the client, so its total is saved on the order
    elseif (($o['kind'] ?? '') === 'custom' && !(int)($o['agreed_at'] ?? 0)) { db()->prepare('UPDATE orders SET agreed_at = ? WHERE id = ?')->execute([time(), $o['id']]); $o['agreed_at'] = time(); }   // price confirmed as it is
    if (($o['kind'] ?? '') === 'custom' && !(int)$o['approved']) db()->prepare('UPDATE orders SET approved = 1 WHERE id = ?')->execute([$o['id']]);   // Keiko is sending this invoice: the pay link works from now on
    jout(200, ['url' => pdf_link($o, $SITE), 'pay' => pay_link($o, $SITE), 'pay_now' => pay_amount($o), 'total' => (float)$o['total']]);
  }
  case 'discord': {
    $o = order_row((string)($in['id'] ?? ''));
    $t = isset($in['total']) && is_numeric($in['total']) ? round((float)$in['total'], 2) : null;
    if ($t !== null && ($t < 0 || $t > 100000)) fail(400, 'Please enter a total between $0 and $100,000.');
    if (discord_hook($cfg) === '') fail(400, 'Discord is not connected yet. Open ⚙️ Settings and add your Discord webhook first.');
    $code = discord_order($cfg, $o, $t, true);
    if ($code < 200 || $code >= 300) fail(502, "Discord didn't accept the message (HTTP $code). Please try again.");
    jout(200);
  }
  case 'storage': {
    $d = data_dir();
    jout(200, ['bytes' => dir_bytes("$d/order-files") + dir_bytes("$d/tmp-uploads"), 'orders' => (int)db()->query('SELECT COUNT(*) FROM orders')->fetchColumn()]);
  }
  case 'ipnlog': {
    jout(200, ['log' => db()->query('SELECT created, ok, note FROM ipn_log ORDER BY id DESC LIMIT 30')->fetchAll()]);
  }
  case 'export': {
    $rows = db()->query('SELECT * FROM orders ORDER BY created DESC')->fetchAll();
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="keikoarts-orders-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    // LAIN-15 (audit 29 Dec 2026): text a visitor typed is never run as a spreadsheet formula (' in front of = + - @ tab CR,
    // plain numbers stay numbers), and quotes follow RFC 4180 (no backslash escape), so a cell can never spill into the next columns
    $cell = function ($v) { return (is_string($v) && $v !== '' && !is_numeric($v) && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v; };
    fputcsv($out, ['Order ID', 'Date', 'Status', 'Type', 'Name', 'Email', 'Social media', 'Service', 'Package', 'Add-ons', 'Usage', 'Payment plan', 'Total (USD)', 'Due first (USD)', 'Paid (USD)', 'Deadline', 'Details', 'Reference links', 'Files'], ',', '"', '');
    foreach ($rows as $r) {
      $f = json_decode((string)$r['fields'], true) ?: [];
      fputcsv($out, array_map($cell, [$r['id'], date('Y-m-d H:i', (int)$r['created']), $r['status'], $r['kind'], $r['name'], $r['email'], $r['discord'], $r['service'], $r['package'],
        $f['Add-ons'] ?? '', $f['Usage'] ?? '', $r['plan'], number_format((float)$r['total'], 2, '.', ''), number_format((float)$r['due'], 2, '.', ''), number_format((float)$r['paid'], 2, '.', ''),
        $f['Deadline'] ?? '', $f['Details'] ?? '', $f['Reference links'] ?? '', count(json_decode((string)$r['files'], true) ?: [])]), ',', '"', '');
    }
    fclose($out); exit;
  }
  case 'status': {
    $o = order_row((string)($in['id'] ?? ''));
    $s = (string)($in['status'] ?? ''); if (!in_array($s, STATUSES, true)) fail(400, 'bad status');
    db()->prepare('UPDATE orders SET status = ?, updated = ? WHERE id = ?')->execute([$s, time(), $o['id']]);
    stamp_update($cfg, [(string)$o['email'], (string)($o['ref_email'] ?? '')], $SITE);
    if (($o['kind'] ?? '') === 'shop' && in_array($s, ['paid', 'done'], true) && !in_array($o['status'], ['paid', 'done'], true)) {   // paid outside PayPal IPN: count it as paid and send the downloads
      db()->prepare('UPDATE orders SET paid = MAX(paid, total) WHERE id = ?')->execute([$o['id']]); $o['paid'] = max((float)$o['paid'], (float)$o['total']);
      jout(200, ['shop_mailed' => shop_deliver($o, $cfg, $SITE)]);
    }
    jout(200);
  }
  case 'stamp_given': {   // Keiko gave (or took back) a free art from the stamp card
    $o = order_row((string)($in['id'] ?? ''));
    $e = strtolower(trim((string)$o['email'])); if (!filter_var($e, FILTER_VALIDATE_EMAIL)) fail(400, 'This order has no email, so it has no stamp card.');
    stamp_code($e); $c = stamp_card($e);
    $g = max(0, min($c['earned'], $c['given'] + ((int)($in['step'] ?? 1) < 0 ? -1 : 1)));
    stamp_db()->prepare('UPDATE stamp_codes SET given = ? WHERE email = ?')->execute([$g, $e]);
    $c = stamp_card($e); $c['per'] = STAMPS_PER_CARD; $c['usd'] = STAMP_CARD_USD;
    jout(200, ['stamps' => $c]);
  }
  case 'stage': {   // progress the client sees; optional email to the client
    $o = order_row((string)($in['id'] ?? ''));
    $sg = (string)($in['stage'] ?? ''); if ($sg !== '' && !in_array($sg, STAGES, true)) fail(400, 'bad stage');
    $note = clean((string)($in['note'] ?? ''), 600); $now = time();
    $status = $o['status'];
    if ($sg !== '' && in_array($status, ['new', 'paid'], true)) $status = 'in_progress';
    if ($sg === 'Final files' && !empty($in['done'])) $status = 'done';
    db()->prepare('UPDATE orders SET stage = ?, stage_note = ?, stage_at = ?, status = ?, updated = ? WHERE id = ?')->execute([$sg, $note, $now, $status, $now, $o['id']]);
    $chat = false;   // the update also goes into the order chat (only when the stage or the note changed)
    if (($sg !== '' || $note !== '') && ($sg !== (string)$o['stage'] || $note !== (string)$o['stage_note'])) {
      try { $cv = order_chat($o, true); order_chat_post((string)$cv['id'], 'admin', '📌 ' . ($sg !== '' ? "Progress: $sg" : 'Update') . ($note !== '' ? "\n$note" : ''), 'Keiko'); $chat = true; } catch (Throwable $e) {}
    }
    if ($status === 'done' && $o['status'] !== 'done') stamp_update($cfg, [(string)$o['email'], (string)($o['ref_email'] ?? '')], $SITE);
    $mailed = false;
    if (!empty($in['notify']) && filter_var((string)$o['email'], FILTER_VALIDATE_EMAIL)) {
      $url = track_link($o, $SITE); $cn = no_links((string)$o['name']) ?: 'there';
      $what = $sg !== '' ? "Your order is now at: $sg" : 'Update on your order';
      $mailed = send_mail((string)$o['email'], "$what · KeikoArts {$o['id']}",
        '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px"><p>Hi ' . h($cn) . ',</p><p><b>' . h($what) . '</b></p>' . ($note !== '' ? '<p style="background:#fff0f5;border-left:3px solid #f2628f;padding:10px 14px;border-radius:6px;white-space:pre-wrap">' . h($note) . '</p>' : '')
        . '<p><a href="' . h($url) . '">See your order progress</a></p>' . ($status === 'done' ? '<p>Happy with your art? I would love a short review: <a href="' . h($url) . '#rv">leave a review</a> (it shows as "Verified order" on my site). ♡</p>' : '') . '<p>— Keiko, KeikoArts</p></div>',
        "Hi $cn,\n\n$what\n" . ($note !== '' ? "\n$note\n" : '') . "\nSee your order progress: $url\n" . ($status === 'done' ? "\nHappy with your art? Leave a short review here: $url#rv\n" : '') . "\n— Keiko, KeikoArts", OWNER_EMAIL);
    }
    jout(200, ['status' => $status, 'mailed' => $mailed, 'chat' => $chat]);
  }
  case 'chat_open': {   // admin: "Chat with client" on the order page -> the order's chat in admin -> Chats (made on first use)
    $o = order_row((string)($in['id'] ?? ''));
    $cv = order_chat($o, true);   // also gives old orders their client key
    jout(200, ['conv' => (string)$cv['id']]);
  }
  case 'bill_next': {   // 3 payments: Keiko bills the next installment (2 of 3, 3 of 3); the client's pay link then asks for it
    $o = order_row((string)($in['id'] ?? ''));
    if (!is_3x($o)) fail(400, 'This order is not a 3-payment order.');
    if ((float)$o['paid'] <= 0) fail(400, 'The first installment is not paid yet.');
    if ((float)$o['paid'] >= (float)$o['total'] - 0.004) fail(400, 'This order is already paid in full.');
    [$n, $amt, $target] = inst_next($o);
    if ((float)$o['billed'] < $target - 0.004) db()->prepare('UPDATE orders SET billed = ?, updated = ? WHERE id = ?')->execute([$target, time(), $o['id']]);
    $o['billed'] = max((float)$o['billed'], $target);
    jout(200, ['part' => $n, 'amount' => pay_amount($o), 'pay_link' => pay_link($o, $SITE), 'pdf_url' => pdf_link($o, $SITE), 'track_url' => track_link($o, $SITE)]);
  }
  case 'shop_list': {   // admin Settings -> Shop files: which zips are uploaded, and sales
    $out = [];
    foreach (shop_items() as $sid => $it) { $f = shop_file($sid); $out[] = ['id' => $sid, 'name' => $it['name'], 'price' => $it['price'], 'file' => is_file($f) ? (int)filesize($f) : 0, 'at' => is_file($f) ? (int)filemtime($f) : 0]; }
    $sold = db()->query("SELECT COUNT(*) c, COALESCE(SUM(paid),0) s FROM orders WHERE kind = 'shop' AND status = 'done'")->fetch();
    jout(200, ['items' => $out, 'orders' => (int)$sold['c'], 'revenue' => round((float)$sold['s'], 2)]);
  }
  case 'shop_resend': {   // send the download email again
    $o = order_row((string)($in['id'] ?? '')); if (($o['kind'] ?? '') !== 'shop') fail(400, 'Not an asset order.');
    if (!shop_paid($o)) fail(400, 'This order is not paid yet. Set the status to Paid if the money arrived.');
    jout(200, ['mailed' => shop_deliver($o, $cfg, $SITE)]);
  }
  case 'deliv_del': {   // remove one uploaded delivery file
    $o = order_row((string)($in['id'] ?? '')); $n = (string)($in['name'] ?? '');
    if ($n !== '' && basename($n) === $n && is_file(deliv_dir($o['id']) . '/' . $n)) @unlink(deliv_dir($o['id']) . '/' . $n);
    jout(200, ['files' => deliv_files($o['id'])]);
  }
  case 'deliver': {   // "Deliver & email client": order Done, files + links on the tracking page, email to the client (files attached when small enough)
    $o = order_row((string)($in['id'] ?? ''));
    if (!preg_match('/^[a-f0-9]{16}$/', (string)$o['view_key'])) { $o['view_key'] = bin2hex(random_bytes(8)); db()->prepare('UPDATE orders SET view_key = ? WHERE id = ?')->execute([$o['view_key'], $o['id']]); }
    $links = [];
    foreach (preg_split('/\s+/', (string)($in['links'] ?? '')) ?: [] as $l) if (preg_match('~^https?://[^\s<>"]{4,500}$~i', $l) && filter_var($l, FILTER_VALIDATE_URL) && count($links) < 10) $links[] = $l;
    $note = clean((string)($in['note'] ?? ''), 2000);
    $files = deliv_files($o['id']);
    if (!$files && !$links) fail(400, 'Add at least one file or a download link.');
    $now = time(); $first = !deliv_info($o);
    $info = ['at' => $now, 'links' => $links, 'note' => $note, 'files' => count($files)];
    $status = (string)$o['status'] === 'cancelled' ? 'cancelled' : 'done';
    db()->prepare('UPDATE orders SET delivery = ?, status = ?, stage = ?, stage_note = ?, stage_at = ?, updated = ? WHERE id = ?')
      ->execute([json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $status, 'Final files', $note !== '' ? mb_substr($note, 0, 600) : 'Your final files are ready! Download them below.', $now, $now, $o['id']]);
    if ($status === 'done' && $o['status'] !== 'done') stamp_update($cfg, [(string)$o['email'], (string)($o['ref_email'] ?? '')], $SITE);
    $mailed = false; $attached = false;
    if (empty($in['nomail']) && filter_var((string)$o['email'], FILTER_VALIDATE_EMAIL)) {
      $track = track_link($o, $SITE); $cn = no_links((string)$o['name']) ?: 'there';
      $sum = array_sum(array_column($files, 'size'));
      $attached = $files && count($files) <= 10 && $sum <= 18 * 1024 * 1024 && empty($in['noattach']);   // Gmail takes 25 MB per email (base64 makes files a third bigger)
      $att = $attached ? array_map(function ($f) use ($o) { return ['path' => deliv_dir($o['id']) . '/' . $f['name'], 'type' => deliv_mime($f['name']), 'name' => $f['name']]; }, $files) : [];
      $liH = ''; $liT = '';
      foreach ($files as $f) { $u = deliv_link($o, $f['name'], $SITE); $liH .= '<li><a href="' . h($u) . '">' . h($f['name']) . '</a> <span style="color:#a8607a">(' . max(1, round($f['size'] / 1048576, 1)) . ' MB)</span></li>'; $liT .= "- {$f['name']}: $u\n"; }
      foreach ($links as $l) { $liH .= '<li><a href="' . h($l) . '">' . h(mb_strimwidth($l, 0, 70, '…')) . '</a></li>'; $liT .= "- $l\n"; }
      $until = date('M j, Y', $now + DELIV_DAYS * 86400);
      $mailed = send_mail((string)$o['email'], "Your art is ready! ♡ · KeikoArts {$o['id']}",
        '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px;line-height:1.5"><p>Hi ' . h($cn) . ',</p><p><b>Your commission is finished. Thank you so much for ordering! ♡</b></p>'
        . ($note !== '' ? '<p style="background:#fff0f5;border-left:3px solid #f2628f;padding:10px 14px;border-radius:6px;white-space:pre-wrap">' . h($note) . '</p>' : '')
        . '<p><b>Your files</b>' . ($attached ? ' (also attached to this email)' : '') . ':</p><ul>' . $liH . '</ul>'
        . ($files ? '<p style="color:#a8607a;font-size:13px">Please save your files: the download links on this email work until ' . h($until) . '.</p>' : '')
        . '<p><a href="' . h($track) . '">Your order page</a> (files are there too)</p>'
        . '<p>Happy with your art? I would love a short review: <a href="' . h($track) . '#rv">leave a review</a> (it shows as "Verified order" on my site). ♡</p><p>— Keiko, KeikoArts</p></div>',
        "Hi $cn,\n\nYour commission is finished. Thank you so much for ordering!\n" . ($note !== '' ? "\n$note\n" : '') . "\nYour files" . ($attached ? ' (also attached)' : '') . ":\n$liT"
        . ($files ? "\nPlease save your files: the download links work until $until.\n" : '') . "\nYour order page: $track\n\nHappy with your art? Leave a short review here: $track#rv\n\n— Keiko, KeikoArts", OWNER_EMAIL, $att);
      if (!$mailed && $attached) { $attached = false; $mailed = send_mail((string)$o['email'], "Your art is ready! ♡ · KeikoArts {$o['id']}", '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px;line-height:1.5"><p>Hi ' . h($cn) . ',</p><p><b>Your commission is finished. Thank you so much for ordering! ♡</b></p><p><b>Your files:</b></p><ul>' . $liH . '</ul><p><a href="' . h($track) . '">Your order page</a></p><p>— Keiko, KeikoArts</p></div>', "Hi $cn,\n\nYour commission is finished!\n\nYour files:\n$liT\nYour order page: $track\n\n— Keiko, KeikoArts", OWNER_EMAIL); }   // too big for Gmail: links only
    }
    if ($hook = discord_hook($cfg)) discord_post($hook, ['content' => '📦 ' . ($first ? 'Order delivered' : 'Delivery updated') . ": {$o['id']} · " . count($files) . ' file(s)' . ($links ? ', ' . count($links) . ' link(s)' : '') . ' · ' . ($mailed ? 'emailed to the client' . ($attached ? ' (files attached)' : ' (download links)') : 'client NOT emailed')]);
    jout(200, ['status' => $status, 'mailed' => $mailed, 'attached' => $attached, 'track_url' => track_link($o, $SITE)]);
  }
  case 'review_set': {   // approve (1), hide (0) or delete (-1) the verified review of an order
    $o = order_row((string)($in['id'] ?? '')); $v = (int)($in['approved'] ?? 0);
    if ($v === -1) db()->prepare('DELETE FROM reviews WHERE order_id = ?')->execute([$o['id']]);
    else db()->prepare('UPDATE reviews SET approved = ? WHERE order_id = ?')->execute([$v ? 1 : 0, $o['id']]);
    jout(200, ['review' => review_row((string)$o['id'])]);
  }
  case 'thumb': {   // small square picture of the client's first reference image, for the board cards (like VGen); cached next to the files
    $o = order_row((string)($in['id'] ?? ''));
    $dir = data_dir() . '/order-files/' . $o['id']; $t = "$dir/thumb-160.jpg";
    if (!is_file($t)) {
      $src = '';
      foreach (json_decode((string)$o['files'], true) ?: [] as $f) {
        if (!preg_match('#^image/(png|jpe?g|webp|gif)$#', (string)($f['type'] ?? ''))) continue;
        $p = "$dir/" . basename((string)$f['name']); if (is_file($p) && filesize($p) <= 15 * 1048576) { $src = $p; break; }
      }
      $info = $src !== '' ? @getimagesize($src) : false;
      if (!$info || $info[0] * $info[1] > 50000000 || !function_exists('imagecreatefromstring')) fail(404, 'no picture');
      @ini_set('memory_limit', '512M');
      $im = @imagecreatefromstring((string)file_get_contents($src)); if (!$im) fail(404, 'no picture');
      $w = imagesx($im); $h = imagesy($im); $sq = min($w, $h);
      $dst = imagecreatetruecolor(160, 160); imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
      imagecopyresampled($dst, $im, 0, 0, (int)(($w - $sq) / 2), (int)(($h - $sq) / 4), 160, 160, $sq, $sq);   // portrait: crop near the top, where the face usually is
      imagedestroy($im); @imagejpeg($dst, $t, 78); imagedestroy($dst);
      if (!is_file($t)) fail(404, 'no picture');
    }
    header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($t)); header('Cache-Control: private, max-age=86400'); readfile($t); exit;
  }
  case 'file': {
    $o = order_row((string)($in['id'] ?? ''));
    $name = (string)($in['name'] ?? '');
    foreach (json_decode((string)$o['files'], true) ?: [] as $f) {
      if ($f['name'] === $name) {
        $p = data_dir() . '/order-files/' . $o['id'] . '/' . basename($f['name']);
        if (!is_file($p)) break;
        header('Content-Type: ' . $f['type']); header('Content-Length: ' . filesize($p));
        header('Content-Disposition: inline; filename="' . $f['name'] . '"');
        readfile($p); exit;
      }
    }
    fail(404, 'file not found');
  }
  case 'stats': {   // website visits (from stats-api.php) and spin wheel prizes, last 14 days
    $sd = data_dir() . '/stats'; $tz = new DateTimeZone('Asia/Jakarta'); $days = []; $src = [];
    for ($i = 0; $i < 14; $i++) {
      $day = (new DateTime("-$i day", $tz))->format('Y-m-d');
      $d = json_decode((string)@file_get_contents("$sd/$day.json"), true);
      if (!is_array($d)) { $days[] = ['day' => $day, 'visitors' => 0, 'views' => 0, 'order_open' => 0, 'order_sent' => 0, 'spin' => 0]; continue; }
      $days[] = ['day' => $day, 'visitors' => count($d['visitors'] ?? []), 'views' => (int)($d['views'] ?? 0), 'order_open' => (int)($d['order_open'] ?? 0), 'order_sent' => (int)($d['order_sent'] ?? 0), 'spin' => (int)($d['spin'] ?? 0)];
      if ($i < 7) foreach (($d['sources'] ?? []) as $k => $v) $src[$k] = ($src[$k] ?? 0) + (int)$v;
    }
    arsort($src);
    $spins = [];
    $lines = @file(data_dir() . '/spins.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach (array_reverse(array_slice($lines, -30)) as $ln) { $c = explode(',', $ln); if (count($c) >= 4) $spins[] = ['t' => $c[0], 'code' => $c[1], 'prize' => $c[2], 'visitor' => $c[3]]; }
    jout(200, ['days' => $days, 'sources' => array_slice($src, 0, 8, true), 'spins' => $spins]);
  }
  case 'admin_log': {   // admin Settings: recent logins and admin actions
    $rows = array_slice(@file(data_dir() . '/admin-log.txt', FILE_IGNORE_NEW_LINES) ?: [], -60);
    jout(200, ['log' => array_values(array_filter(array_map(function ($l) { return json_decode($l, true); }, array_reverse($rows))))]);
  }
  case 'settings_get': {
    $h = discord_hook($cfg);
    $mc = smtp_cfg();
    jout(200, ['discord_set' => $h !== '', 'discord_hint' => $h ? substr($h, 0, 40) . '…' . substr($h, -4) : '', 'from_config' => preg_match(HOOK_RE, (string)($cfg['discord_webhook'] ?? '')) === 1,
               'mail_set' => (bool)$mc, 'mail_user' => $mc ? $mc[0] : '',
               'backup' => (function () { $b = backup_state(); return ['day' => (string)($b['day'] ?? ''), 'ok' => !empty($b['ok']), 'mailed' => (int)($b['mailed'] ?? 0), 'mail_err' => (string)($b['mail_err'] ?? ''), 'bytes' => (int)($b['bytes'] ?? 0), 'keep' => BACKUP_KEEP, 'every' => BACKUP_MAIL_DAYS]; })(),
               'promo_set' => preg_match(HOOK_RE, (string)(settings()['promo_webhook'] ?? '')) === 1, 'promo_last' => (int)(settings()['promo_last'] ?? 0),
               'dc_set' => (bool)dc_cfg(), 'dc_client_id' => (string)(settings()['dc_client_id'] ?? ''), 'dc_redirect' => dc_redirect_uri($SITE),
               'bot_set' => dc_bot() !== '', 'bot_name' => (string)(settings()['dc_bot_name'] ?? ''), 'bot_invite' => ($bi = (string)(settings()['dc_bot_id'] ?? '')) !== '' ? 'https://discord.com/oauth2/authorize?client_id=' . $bi . '&scope=bot&permissions=0' : '']);   // the App Password itself is never sent back
  }
  case 'settings_set': {
    $h = trim((string)($in['discord_webhook'] ?? ''));
    if ($h !== '' && !preg_match(HOOK_RE, $h)) fail(400, 'That is not a Discord webhook link. It should start with https://discord.com/api/webhooks/');
    $s = settings(); if ($h === '') unset($s['discord_webhook']); else $s['discord_webhook'] = $h;
    if (!save_settings($s)) fail(500, 'Could not save the setting on the server.');
    jout(200, ['discord_set' => $h !== '']);
  }
  case 'dc_set': {   // Discord login for the free assets: Client ID + Client Secret from discord.com/developers (the secret is never sent back)
    $id = trim((string)($in['dc_client_id'] ?? '')); $k = trim((string)($in['dc_secret'] ?? '')); $s = settings();
    if ($id === '' && $k === '') { unset($s['dc_client_id'], $s['dc_secret']); if (!save_settings($s)) fail(500, 'Could not save the setting on the server.'); jout(200, ['dc_set' => false]); }
    if (!preg_match('/^\d{15,22}$/', $id)) fail(400, 'The Client ID is a long number (Discord Developer Portal → your app → OAuth2).');
    if (!preg_match('/^[A-Za-z0-9_-]{20,80}$/', $k)) fail(400, 'That does not look like a Client Secret. Press "Reset Secret" in OAuth2 and copy the new one.');
    $s['dc_client_id'] = $id; $s['dc_secret'] = $k; if (!save_settings($s)) fail(500, 'Could not save the setting on the server.');
    jout(200, ['dc_set' => true, 'guild' => dc_guild() !== '']);
  }
  case 'bot_set': {   // Discord bot token for "Send to client's Discord" (checked with Discord, never sent back)
    $t = trim((string)($in['token'] ?? '')); $s = settings();
    if ($t === '') { unset($s['dc_bot'], $s['dc_bot_id'], $s['dc_bot_name']); if (!save_settings($s)) fail(500, 'Could not save the setting on the server.'); jout(200, ['bot_set' => false]); }
    if (!preg_match('/^[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{4,}\.[A-Za-z0-9_-]{20,}$/', $t)) fail(400, 'That does not look like a bot token. In the Developer Portal open Bot → Reset Token and copy the new one.');
    [$c, $j] = dc_bot_api('GET', '/users/@me', null, $t);
    if ($c === 401) fail(400, 'Discord says this token is wrong. Press Reset Token in the Bot page and paste the new one.');
    if ($c !== 200 || empty($j['id'])) fail(502, "Discord could not be reached (HTTP $c). Please try again.");
    $s['dc_bot'] = $t; $s['dc_bot_id'] = (string)$j['id']; $s['dc_bot_name'] = (string)($j['username'] ?? 'bot');
    if (!save_settings($s)) fail(500, 'Could not save the setting on the server.');
    jout(200, ['bot_set' => true, 'bot_name' => $s['dc_bot_name'], 'bot_invite' => 'https://discord.com/oauth2/authorize?client_id=' . $s['dc_bot_id'] . '&scope=bot&permissions=0']);
  }
  case 'dm_client': {   // "Send to client's Discord": the bot finds the client in Keiko's server and sends the invoice message as a DM
    $o = order_row((string)($in['id'] ?? ''));
    if (dc_bot() === '') fail(400, 'The Discord bot is not set up yet. Open ⚙️ Settings → "Send invoices to Discord DMs".');
    $msg = trim(str_replace("\r", '', (string)($in['message'] ?? ''))); if ($msg === '') fail(400, 'The message is empty.');
    if (mb_strlen($msg) > 1900) $msg = mb_substr($msg, 0, 1900) . '…';
    $u = strtolower(ltrim(trim((string)($in['user'] ?? '')), '@')); if ($u === '') $u = dc_user_of($o);
    $u = preg_replace('/#0$/', '', $u);
    if (!preg_match('/^[a-z0-9_.]{2,32}(#\d{4})?$/', $u)) fail(400, 'Type the client\'s Discord username (the order\'s Social is not a Discord name).');
    $g = dc_guild(); if ($g === '') fail(502, 'Your Discord server could not be found from the invite link. Please try again.');
    $name = explode('#', $u)[0];
    [$c, $list] = dc_bot_api('GET', '/guilds/' . $g . '/members/search?' . http_build_query(['query' => $name, 'limit' => 25]));
    if ($c === 403 || $c === 404) fail(400, 'The bot is not in your server yet. Use "Add the bot to my server" in ⚙️ Settings first.');
    if ($c !== 200 || !is_array($list)) fail(502, "Discord did not answer the member search (HTTP $c). Please try again.");
    $hit = null;
    foreach ($list as $m) { $us = $m['user'] ?? []; if (strtolower((string)($us['username'] ?? '')) === $name) { $hit = $us; break; } }
    if (!$hit) foreach ($list as $m) { $us = $m['user'] ?? []; if (strtolower((string)($us['global_name'] ?? '')) === $name || strtolower((string)($m['nick'] ?? '')) === $name) { $hit = $us; break; } }
    if (!$hit) fail(404, "@$name is not in your Discord server. Ask them to join https://discord.gg/" . DC_INVITE . ' first (or check the spelling), then try again.');
    [$c, $ch] = dc_bot_api('POST', '/users/@me/channels', ['recipient_id' => (string)$hit['id']]);
    if ($c !== 200 || empty($ch['id'])) fail(502, "Discord did not open the DM (HTTP $c). Please try again.");
    [$c, $r] = dc_bot_api('POST', '/channels/' . $ch['id'] . '/messages', ['content' => $msg, 'allowed_mentions' => ['parse' => []]]);
    if ((int)($r['code'] ?? 0) === 50007) fail(400, "@$name has DMs closed for your server, so the bot cannot message them. Use \"Copy message\" and send it yourself.");
    if ($c !== 200) fail(502, "Discord did not accept the message (HTTP $c). Please try again.");
    jout(200, ['to' => (string)($hit['username'] ?? $name)]);
  }
  case 'mail_set': {   // Gmail address + App Password for sending emails to clients; checked with Gmail before it is saved
    $u = strtolower(trim((string)($in['gmail_user'] ?? ''))); $pw = preg_replace('/\s+/', '', (string)($in['gmail_pass'] ?? ''));
    $s = settings();
    if ($u === '' && $pw === '') { unset($s['gmail_user'], $s['gmail_pass']); if (!save_settings($s)) fail(500, 'Could not save the setting on the server.'); jout(200, ['mail_set' => false]); }
    if (!filter_var($u, FILTER_VALIDATE_EMAIL) || !preg_match('/@(gmail|googlemail)\.com$/', $u)) fail(400, 'Please enter your Gmail address.');
    if (strlen($pw) !== 16 || !ctype_alpha($pw)) fail(400, 'That does not look like an App Password. It is 16 letters, made at myaccount.google.com/apppasswords (not your normal Gmail password).');
    try { $fp = smtp_open($u, $pw); @fwrite($fp, "QUIT\r\n"); @fclose($fp); }
    catch (Throwable $ex) { fail(400, strpos($ex->getMessage(), '535') !== false ? 'Gmail did not accept this App Password. Please create a new one and paste it again.' : 'Could not sign in to Gmail: ' . $ex->getMessage()); }
    $s['gmail_user'] = $u; $s['gmail_pass'] = $pw;
    if (!save_settings($s)) fail(500, 'Could not save the setting on the server.');
    jout(200, ['mail_set' => true]);
  }
  case 'mail_test': {
    $mc = smtp_cfg(); if (!$mc) fail(400, 'Email is not set up yet.');
    $to = trim((string)($in['to'] ?? '')); if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) $to = $mc[0];   // optional: a mail-tester.com address to see the spam score
    $ok = $to === $mc[0] ? send_mail($to, 'KeikoArts website: email is working', '<p>✅ Emails from keikoartist.com are now sent from this Gmail address.</p>', "Emails from keikoartist.com are now sent from this Gmail address.")
      : send_mail($to, 'Your art is ready! · KeikoArts', '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px;line-height:1.5"><p>Hi there,</p><p><b>Your commission is finished. Thank you so much for ordering!</b></p><p>Your files are on your order page: <a href="https://keikoartist.com/">keikoartist.com</a></p><p>— Keiko, KeikoArts</p></div>', "Hi there,\n\nYour commission is finished. Thank you so much for ordering!\n\nYour files are on your order page: https://keikoartist.com/\n\n— Keiko, KeikoArts", OWNER_EMAIL);
    if ($ok) jout(200, ['sent' => true, 'to' => $to]);
    fail(502, 'The test email could not be sent: ' . ($GLOBALS['mail_err'] ?? 'unknown error'));
  }
  case 'mail_client': {   // "Send invoice to client": the message written in the admin goes out from the studio's Gmail
    if (!smtp_cfg()) fail(409, 'mail not set up');
    $o = order_row((string)($in['id'] ?? ''));
    if (!filter_var((string)$o['email'], FILTER_VALIDATE_EMAIL)) fail(400, 'This client did not leave a valid email.');
    $subj = trim(preg_replace('/[\r\n]+/', ' ', mb_substr((string)($in['subject'] ?? ''), 0, 150))) ?: 'Your KeikoArts invoice ' . $o['id'];
    $msg = mb_substr((string)($in['body'] ?? ''), 0, 6000); if (trim($msg) === '') fail(400, 'The message is empty.');
    $html = preg_replace('#(https?://[^\s<]+)#', '<a href="$1">$1</a>', nl2br(h($msg)));
    $ok = send_mail((string)$o['email'], $subj, '<div style="font-family:Arial,sans-serif;color:#7a2846;font-size:14px;line-height:1.55">' . $html . '</div>', $msg, OWNER_EMAIL);
    if ($ok) { db()->prepare('UPDATE orders SET approved = 1, updated = ? WHERE id = ?')->execute([time(), $o['id']]); jout(200, ['sent' => true, 'to' => $o['email']]); }
    fail(502, 'The email could not be sent: ' . ($GLOBALS['mail_err'] ?? 'unknown error'));
  }
  case 'promo_set': {   // webhook of a channel in Keiko's own server for the automatic posts
    $h = trim((string)($in['promo_webhook'] ?? ''));
    if ($h !== '' && !preg_match(HOOK_RE, $h)) fail(400, 'That is not a Discord webhook link. It should start with https://discord.com/api/webhooks/');
    $s = settings(); if ($h === '') unset($s['promo_webhook']); else $s['promo_webhook'] = $h;
    if (!save_settings($s)) fail(500, 'Could not save the setting on the server.');
    jout(200, ['promo_set' => $h !== '']);
  }
  case 'backup_now': {   // Settings → "Back up now": a fresh copy on the server and its status email at once (3 a day)
    $b = backup_state(); $today = date('Y-m-d');
    if (($b['now_day'] ?? '') === $today && (int)($b['now_n'] ?? 0) >= 3) fail(429, 'You already made 3 backups today. The automatic one still runs by itself.');
    if (!smtp_cfg()) fail(400, 'Set up your Gmail first (✉️ Emails to clients), then try again.');
    $r = backup_tick(true);
    if (!empty($r['busy'])) fail(409, 'A backup is being made right now. Try again in a minute.');
    if (empty($r['made'])) fail(500, 'The copy could not be made: ' . ($r['err'] ?? 'unknown error'));
    if (empty($r['mailed'])) fail(502, 'The copy is saved on the server, but the status email failed: ' . ($r['mail_err'] ?? 'unknown error'));
    admin_log('backup_now');
    jout(200, ['ok' => true, 'to' => smtp_cfg()[0]]);
  }
  case 'promo_now': { $r = promo_post(true); if (!$r['posted']) fail(400, 'Not posted: ' . $r['why']); jout(200, $r); }
  case 'settings_test': {
    $h = discord_hook($cfg); if ($h === '') fail(400, 'No Discord webhook saved yet.');
    $code = discord_post($h, ['username' => 'KeikoArts Orders', 'allowed_mentions' => ['parse' => []], 'embeds' => [['title' => '✅ Notifications are working!', 'description' => 'You will get a message here for every new order and website chat.', 'color' => 0xF2628F]]]);
    if ($code >= 200 && $code < 300) jout(200, ['sent' => true]);
    fail(502, $code ? "Discord answered with error $code. Please check the webhook link." : 'The server could not reach Discord. Your hosting may block outgoing connections.');
  }
  case 'delete': {
    $o = order_row((string)($in['id'] ?? ''));
    try { $cdb = chat_db(); $cdb->prepare('DELETE FROM messages WHERE conv_id IN (SELECT id FROM conversations WHERE order_id = ?)')->execute([$o['id']]); $cdb->prepare('DELETE FROM conversations WHERE order_id = ?')->execute([$o['id']]); }
    catch (Throwable $e) { error_log('order-api: delete chat ' . $e->getMessage()); fail(503, 'The order chat could not be deleted, so nothing was deleted. Please try again.'); }   // the chat goes first: if that fails, the order stays as it was (audit P3)
    $dir = data_dir() . '/order-files/' . $o['id'];
    if (is_dir($dir)) { foreach (glob("$dir/*") ?: [] as $f) @unlink($f); @rmdir($dir); }
    rrmdir(deliv_dir($o['id']));
    $db = db();
    $db->prepare('DELETE FROM orders WHERE id = ?')->execute([$o['id']]);
    // personal data that belongs to this order goes too (security audit 11 Dec 2026); payment amounts stay for the books, without the payer's email
    foreach (['UPDATE payments SET payer = \'\' WHERE order_id = ?', 'DELETE FROM reviews WHERE order_id = ?'] as $q) { try { $db->prepare($q)->execute([$o['id']]); } catch (Throwable $e) {} }
    $em = strtolower(trim((string)$o['email']));
    if ($em !== '' && !empty($in['all'])) {   // "delete everything about this client": only when no other order uses this email
      $st = $db->prepare('SELECT COUNT(*) FROM orders WHERE lower(email) = ?'); $st->execute([$em]);
      if ((int)$st->fetchColumn() === 0) foreach (['DELETE FROM stamp_codes WHERE lower(email) = ?', 'DELETE FROM waitlist WHERE lower(email) = ?', 'DELETE FROM carts WHERE lower(email) = ?'] as $q) { try { $db->prepare($q)->execute([$em]); } catch (Throwable $e) {} }
    }
    jout(200);
  }
  default: fail(400, 'unknown action');
}
} catch (Throwable $e) {
  error_log('order-api: ' . $e->getMessage());
  fail(500, 'Server error, please try again.');
}
