<?php
// Daily email limit (security audit LAIN-05, 28 Dec 2026). The emails that visitors can make the site send from Keiko's Gmail
// (chat answer, saved cart, slot alert sign-up, order confirmation) and the automatic ones (cart reminder, slot alert,
// unread-chat reminder) have a daily limit, so nobody can use up the Gmail sending quota that invoices and replies need.
// Over the limit the chat, order or sign-up is still saved; only its email is skipped (reminders and alerts wait until tomorrow).
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

const KA_MAIL_PER_IP = 10;   // emails one connection can trigger in a day, all kinds together
const KA_MAIL_PER_DAY = ['visitor' => 40, 'order' => 40, 'auto' => 40, 'remind' => 48];   // emails a day per kind, all visitors together (WIB day)
const KA_MAIL_FULL = [
  'visitor' => 'automatic emails to visitors (chat answer, saved cart, slot alert sign-up). Chats and sign-ups are still saved; their emails start again tomorrow.',
  'order' => 'order confirmation emails. Orders are still saved and posted here; for a real order, use "Send invoice to client" in admin.',
  'auto' => 'cart reminders and slot alerts. The rest go out tomorrow.',
  'remind' => 'unread-chat reminder emails to you. The Discord reminders continue.',
];

/* true = this email may go out (it is counted now). $ip = '' for automatic emails.
   $warn(string $text) is called once a day per kind, when that kind reaches its daily limit. */
function ka_mail_budget(string $dir, string $kind, string $ip = '', ?callable $warn = null): bool {
  $f = @fopen($dir . '/mail-budget.json', 'c+');
  if (!$f) return true;
  flock($f, LOCK_EX);
  $day = gmdate('Y-m-d', time() + 7 * 3600);
  $s = json_decode((string)stream_get_contents($f), true);
  if (!is_array($s) || ($s['day'] ?? '') !== $day) $s = ['day' => $day, 'n' => [], 'ip' => [], 'warned' => []];
  $cap = KA_MAIL_PER_DAY[$kind] ?? 40;
  $h = $ip !== '' ? substr(hash('sha256', 'mail|' . $ip), 0, 20) : '';
  $dayFull = (int)($s['n'][$kind] ?? 0) >= $cap;
  $ok = !$dayFull && ($h === '' || (int)($s['ip'][$h] ?? 0) < KA_MAIL_PER_IP);
  if ($ok) { $s['n'][$kind] = (int)($s['n'][$kind] ?? 0) + 1; if ($h !== '') $s['ip'][$h] = (int)($s['ip'][$h] ?? 0) + 1; }
  $tell = $dayFull && empty($s['warned'][$kind]);
  if ($tell) $s['warned'][$kind] = 1;
  ftruncate($f, 0); rewind($f); fwrite($f, json_encode($s)); fflush($f); flock($f, LOCK_UN); fclose($f);
  if ($tell && $warn) { try { $warn("📧 Daily email limit reached ($cap today): " . (KA_MAIL_FULL[$kind] ?? $kind) . ' Many in one day can mean someone is spamming the forms.'); } catch (\Throwable $e) {} }
  return $ok;
}
