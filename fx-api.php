<?php
@ini_set('display_errors', '0'); @ini_set('log_errors', '1');   // never show PHP errors to visitors, also when the host has display_errors On (audit 23 Dec 2026)
// Exchange rate USD → the visitor's currency, for the "≈ Rp …" line under the order total (approximate; invoices are always USD).
// Fetched by the server (ECB rates from frankfurter, open.er-api.com as backup) and cached for 12 hours in keikoarts-data/fx.json.
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=3600');

$cur = strtoupper((string)($_GET['c'] ?? ''));
$all = !empty($_GET['all']);   // header currency picker: every rate at once
if (!$all && !preg_match('/^[A-Z]{3}$/', $cur)) { http_response_code(400); echo '{"ok":false}'; exit; }

$dir = dirname(__DIR__, 2) . '/keikoarts-data';
if (!is_dir($dir) || !is_writable($dir)) $dir = __DIR__ . '/chat-data';
$file = "$dir/fx.json";
$c = json_decode((string)@file_get_contents($file), true);
if (!is_array($c) || empty($c['rates']) || time() - (int)($c['t'] ?? 0) > 43200 || (count($c['rates']) < 60 && time() - (int)($c['t'] ?? 0) > 3600)) {   // old caches held only 26 currencies
  $get = function (string $url) {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'keikoartist.com rates']);
    $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = $code === 200 ? json_decode((string)$r, true) : null;
    return is_array($j) ? $j : null;
  };
  $rates = [];
  $j = $get('https://open.er-api.com/v6/latest/USD'); if ($j && !empty($j['rates'])) $rates = $j['rates'];   // ~160 currencies
  $j = $get('https://api.frankfurter.app/latest?from=USD'); if ($j && !empty($j['rates'])) $rates = array_merge($rates, $j['rates']);   // ECB rates win where both have one
  $rates = array_filter($rates, function ($v, $k) { return is_string($k) && preg_match('/^[A-Z]{3}$/', $k) && is_numeric($v) && $v > 0; }, ARRAY_FILTER_USE_BOTH);
  if ($rates) { $rates['USD'] = 1; ksort($rates); $c = ['t' => time(), 'rates' => $rates]; @file_put_contents($file, json_encode($c)); }
}
if ($all) { if (empty($c['rates'])) { http_response_code(503); echo '{"ok":false}'; exit; } echo json_encode(['ok' => true, 'rates' => $c['rates'], 't' => (int)$c['t']]); exit; }
$v = (float)($c['rates'][$cur] ?? 0);
if ($v <= 0) { http_response_code(503); echo '{"ok":false}'; exit; }
echo json_encode(['ok' => true, 'cur' => $cur, 'rate' => $v, 't' => (int)$c['t']]);
