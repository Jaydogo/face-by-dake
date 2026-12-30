<?php
/* DAKÉ© · les liens de transfert en dake.studio, en attendant la refonte. Les transferts vivent dans le site d'essai (dossier voisin « staging ») :
   ce fichier sert la même page, les mêmes scripts et la même API, sans changer l'adresse affichée. Rien d'autre du site d'essai n'est accessible ici.
   À retirer quand la refonte prendra la place de ce site : elle a déjà ces adresses. */
$S = dirname($_SERVER['DOCUMENT_ROOT']) . '/staging'; $u = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
header('X-Robots-Tag: noindex, nofollow, noarchive');
if ($u === '/api/transfert.php' && is_file("$S/api/transfert.php")) {
  // La page appelle l'API depuis dake.studio : l'origine est contrôlée ici, puis tout se passe comme sur le site d'essai (adresses du back office, notifications, dossiers)
  $h = $_SERVER['HTTP_HOST'] ?? ''; $o = parse_url($_SERVER['HTTP_ORIGIN'] ?? ''); $oh = ($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : '');
  $_SERVER['HTTP_ORIGIN'] = $oh !== '' && hash_equals($h, $oh) ? 'https://staging.dake.studio' : ''; $_SERVER['HTTP_HOST'] = 'staging.dake.studio';
  $_SERVER['DOCUMENT_ROOT'] = $S; $_SERVER['SCRIPT_FILENAME'] = "$S/api/transfert.php"; chdir("$S/api"); require "$S/api/transfert.php"; exit;
}
$f = preg_match('#^/transfert/[a-z0-9-]+\.(js|css)$#', $u) || in_array($u, ['/transfert/partage.jpg', '/dake-foot.js', '/dake-foot.css', '/favicon-96.png'], true) ? $u : (preg_match('#^/(t/[a-z0-9]{12}|[a-z0-9]+(-[a-z0-9]+)*-(?=[a-z]*[0-9])[a-z0-9]{6})/?$#', $u) ? '/transfert/index.html' : '');
if ($f === '' || !is_file($S . $f)) { http_response_code(404); header('Content-Type: text/html; charset=utf-8'); exit('<!doctype html><meta charset="utf-8"><title>404</title><p>Page introuvable</p>'); }
$e = '"' . md5($f . filemtime($S . $f) . filesize($S . $f)) . '"'; header('Cache-Control: no-cache'); header("ETag: $e");
header('Content-Type: ' . ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'png' => 'image/png', 'jpg' => 'image/jpeg'][pathinfo($f, PATHINFO_EXTENSION)]);
if ($f === '/transfert/index.html') { header('X-Frame-Options: DENY'); header('Referrer-Policy: no-referrer'); }
if (str_replace(['W/', '-gzip'], '', $_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $e) { http_response_code(304); exit; }
readfile($S . $f);
