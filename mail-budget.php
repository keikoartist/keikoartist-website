<?php
// Daily email limit (security audit LAIN-05, 28 Dec 2026; finished after the re-check the same day, LAIN-09). The emails that
// visitors can make the site send from Keiko's Gmail (chat answer, saved cart, slot alert sign-up, order confirmation, Keiko's
// own copy of each order, password reset) and the automatic ones (cart reminder, slot alert, unread-chat reminder) have limits
// per connection and per day, so nobody can use up the Gmail sending quota that invoices and replies need, and a few
// connections cannot use up the order confirmations of real clients either.
// Over a limit the chat, order or sign-up is still saved; only its email is skipped (reminders and alerts wait until tomorrow).
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

const KA_MAIL_PER_IP = 10;   // emails one connection can trigger in a day, all kinds together
const KA_MAIL_PER_IP_KIND = ['order' => 3, 'visitor' => 5, 'owner' => 5];   // and per kind; an IPv6 /64 network counts as one connection
const KA_MAIL_PER_DAY = ['visitor' => 60, 'order' => 100, 'owner' => 60, 'auto' => 40, 'remind' => 48, 'reset' => 10];   // emails a day per kind, all visitors together (WIB day); 318 together, well under Gmail's 500 a day
const KA_MAIL_MUST = ['order', 'reset'];   // these still go out when the counter file cannot be read or saved (they have their own rate limits)
const KA_MAIL_FULL = [
  'visitor' => 'automatic emails to visitors (chat answer, saved cart, slot alert sign-up). Chats and sign-ups are still saved; their emails start again tomorrow.',
  'order' => 'order confirmation emails. Orders are still saved and posted here; for a real order, use "Send invoice to client" in admin.',
  'auto' => 'cart reminders and slot alerts. The rest go out tomorrow.',
  'remind' => 'unread-chat reminder emails to you. The Discord reminders continue.',
  'owner' => 'copies of new orders to your Gmail. New orders still come here on Discord.',
  'reset' => 'password reset emails ("Forgot password?"). Your password is unchanged; if this was not you, someone keeps pressing the button.',
];

/* The counter key of a connection: IPv6 addresses count per /64 network (one home or server can hold millions of addresses),
   the IP itself is never stored (short hash, the file starts again every day). */
function ka_mail_ipkey(string $ip): string {
  if ($ip === '') return '';
  $b = @inet_pton($ip);
  if (is_string($b) && strlen($b) === 16 && strncmp($b, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) !== 0) $ip = bin2hex(substr($b, 0, 8)) . '/64';
  return substr(hash('sha256', 'mail|' . $ip), 0, 20);
}

/* true = this email may go out (it is counted now). $ip = '' for automatic emails.
   $warn(string $text) is called once a day per kind, when that kind reaches its daily limit.
   When the counter file cannot be opened, read or saved, only the KA_MAIL_MUST kinds go out (they have their own rate limits). */
function ka_mail_budget(string $dir, string $kind, string $ip = '', ?callable $warn = null): bool {
  $must = in_array($kind, KA_MAIL_MUST, true);
  $f = @fopen($dir . '/mail-budget.json', 'c+');
  if (!$f) return $must;
  if (!flock($f, LOCK_EX)) { fclose($f); return $must; }
  $day = gmdate('Y-m-d', time() + 7 * 3600);
  $raw = (string)stream_get_contents($f);
  $s = json_decode($raw, true);
  $fresh = ['day' => $day, 'n' => [], 'ip' => [], 'ipk' => [], 'warned' => []];
  $valid = is_array($s) && is_array($s['n'] ?? null) && is_array($s['ip'] ?? null) && is_array($s['warned'] ?? null) && is_array($s['ipk'] ?? []);
  $damaged = trim($raw) !== '' && !$valid;
  if ($damaged) {   // a damaged file must not start the counts again from 0: the rest of the day counts as full, except the important kinds
    $s = $fresh;
    foreach (KA_MAIL_PER_DAY as $k => $c) if (!in_array($k, KA_MAIL_MUST, true)) { $s['n'][$k] = $c; $s['warned'][$k] = 1; }
  } elseif (!$valid || ($s['day'] ?? '') !== $day) $s = $fresh;
  $s['ipk'] = $s['ipk'] ?? [];
  $cap = KA_MAIL_PER_DAY[$kind] ?? 40;
  $h = ka_mail_ipkey($ip);
  $dayFull = (int)($s['n'][$kind] ?? 0) >= $cap;
  $ipOk = $h === '' || ((int)($s['ip'][$h] ?? 0) < KA_MAIL_PER_IP && (int)($s['ipk'][$kind][$h] ?? 0) < (KA_MAIL_PER_IP_KIND[$kind] ?? KA_MAIL_PER_IP));
  $ok = !$dayFull && $ipOk;
  if ($ok) {
    $s['n'][$kind] = (int)($s['n'][$kind] ?? 0) + 1;
    if ($h !== '') { $s['ip'][$h] = (int)($s['ip'][$h] ?? 0) + 1; $s['ipk'][$kind][$h] = (int)($s['ipk'][$kind][$h] ?? 0) + 1; }
  }
  $tell = $dayFull && empty($s['warned'][$kind]);
  if ($tell) $s['warned'][$kind] = 1;
  $js = (string)json_encode($s);
  rewind($f); $w = $js !== '' ? fwrite($f, $js) : false;   // write first, then cut: a failed write never leaves an empty file
  $saved = $w === strlen($js) && ftruncate($f, $w);
  fflush($f); flock($f, LOCK_UN); fclose($f);
  if (!$saved && !$must) $ok = false;   // the count could not be saved: only the important kinds go out
  if ($warn && $damaged && $saved) { try { $warn('📧 The email counter file (keikoarts-data/mail-budget.json) was damaged. Until tomorrow (WIB) only order confirmations and password resets are emailed; chats, carts and sign-ups are still saved.'); } catch (\Throwable $e) {} }
  if ($tell && $warn) { try { $warn("📧 Daily email limit reached ($cap today): " . (KA_MAIL_FULL[$kind] ?? $kind) . ' Many in one day can mean someone is spamming the forms.'); } catch (\Throwable $e) {} }
  return $ok;
}
