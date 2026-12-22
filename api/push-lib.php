<?php
/* =========================================================
   DAKÉ© · notifications du back office (Web Push)
   L'app du BO installée sur l'écran d'accueil de l'iPhone (iOS 16.4+) reçoit de vraies notifications,
   même fermée. Gratuit : le serveur OVH les envoie lui-même aux serveurs d'Apple (ou Google, Mozilla).
   Chiffrement aes128gcm (RFC 8291) et signature VAPID (RFC 8292) en PHP pur, avec OpenSSL.

   Fichiers (hors du site) :
     dake-push/vapid.json         la paire de clés du serveur (créée au premier usage)
     dake-push/abonnements.json   les appareils abonnés (iPhone, Mac…)
     dake-push/reglages.json      ce que Jay veut recevoir, par catégorie
   ========================================================= */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

const PUSH_CATS = [
  'demandes' => ['Demandes et séances', 'Une demande arrive par le site, un client accepte le nouveau créneau proposé'],
  'paiements' => ['Paiements', 'Un acompte est payé'],
  'reponses' => ['Réponses', 'Un prospect ou un client répond à ton e-mail (boîte contact@)'],
  'clics' => ['Prospects qui cliquent', 'Quelqu’un clique sur un lien de ton e-mail : c’est le moment'],
  'ouvertures' => ['Devis et galeries ouverts', 'Le client ouvre ton e-mail avec le devis, ou visite sa galerie pour la première fois'],
  'clients' => ['Espaces clients', 'Un client t’envoie sa sélection ou demande une modification'],
  'rappels' => ['Rappels de suivi', 'Une demande sans réponse depuis 24 h, un acompte pas payé 48 h après la confirmation'],
  'agent' => ['L’agent', 'Un e-mail va partir tout seul, de nouvelles pistes arrivent'],
  'matin' => ['Le point du matin', 'Chaque matin, ce qui t’attend aujourd’hui'],
];

function push_dir() { $d = dirname($_SERVER['DOCUMENT_ROOT']) . '/dake-push'; if (!is_dir($d)) @mkdir($d, 0700, true); return $d; }
function push_lire($n, $def = []) { return json_decode(@file_get_contents(push_dir() . "/$n.json") ?: 'null', true) ?? $def; }
function push_modifier($n, callable $f) {
  $fh = fopen(push_dir() . "/$n.json", 'c+'); flock($fh, LOCK_EX);
  $x = json_decode(stream_get_contents($fh) ?: '{}', true) ?: [];
  $r = $f($x);
  ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
  flock($fh, LOCK_UN); fclose($fh); return $r;
}
function push_b64($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function push_unb64($s) { return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
function push_reglages() { $r = push_lire('reglages'); $o = []; foreach (PUSH_CATS as $k => $_) $o[$k] = !isset($r[$k]) || $r[$k]; return $o; }

// Clé publique brute (65 octets, 0x04 || X || Y) d'une clé EC OpenSSL
function push_brut($k) {
  $e = openssl_pkey_get_details($k)['ec'];
  return "\x04" . str_pad($e['x'], 32, "\0", STR_PAD_LEFT) . str_pad($e['y'], 32, "\0", STR_PAD_LEFT);
}
// Clé publique brute → clé OpenSSL (enveloppe SubjectPublicKeyInfo P-256)
function push_cle_pub($brut) {
  $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $brut;
  return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
}
function push_nouvelle_cle() { return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); }

// La paire VAPID du serveur : créée une fois, gardée hors du site
function push_vapid() {
  static $v = null; if ($v) return $v;
  $v = push_lire('vapid', null);
  if (!$v) {
    $k = push_nouvelle_cle(); openssl_pkey_export($k, $pem);
    $v = ['pem' => $pem, 'pub' => push_b64(push_brut($k)), 'cree' => gmdate('c')];
    file_put_contents(push_dir() . '/vapid.json', json_encode($v, JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod(push_dir() . '/vapid.json', 0600);
  }
  return $v;
}

// Jeton VAPID (JWT ES256) pour le service d'envoi de l'appareil
function push_jwt($endpoint) {
  $v = push_vapid(); $u = parse_url($endpoint);
  $h = push_b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
  $c = push_b64(json_encode(['aud' => $u['scheme'] . '://' . $u['host'], 'exp' => time() + 12 * 3600, 'sub' => 'mailto:contact@dake.studio']));
  openssl_sign("$h.$c", $der, $v['pem'], OPENSSL_ALGO_SHA256);
  // Signature DER (SEQUENCE de deux INTEGER) → r || s de 32 octets chacun
  $p = 3 + (ord($der[1]) & 0x80 ? 1 : 0); $rl = ord($der[$p]); $r = substr($der, $p + 1, $rl);
  $p += 2 + $rl; $sl = ord($der[$p]); $s = substr($der, $p + 1, $sl);
  $fix = fn($x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
  return "$h.$c." . push_b64($fix($r) . $fix($s));
}

// Chiffre un message pour un abonnement (RFC 8291, un seul bloc)
function push_chiffrer($texte, $p256dh, $auth) {
  $ua = push_unb64($p256dh); $secret = push_unb64($auth);
  if (strlen($ua) !== 65 || strlen($secret) !== 16) return null;
  $k = push_nouvelle_cle(); $as = push_brut($k);
  $ecdh = openssl_pkey_derive(push_cle_pub($ua), $k); if ($ecdh === false) return null;
  $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $ua . $as, $secret);
  $sel = random_bytes(16);
  $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sel);
  $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sel);
  $chiffre = openssl_encrypt($texte . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
  return $sel . pack('N', 4096) . chr(65) . $as . $chiffre . $tag;
}

/* Envoie une notification à tous les appareils abonnés.
   $cat : une des PUSH_CATS (coupée dans les réglages → rien ne part). $url : ouverte au toucher.
   $calme (secondes) : une notification de même $tag déjà partie dans ce délai → rien ne part
   (ex. un prospect qui clique dix fois sur le même e-mail ne fait vibrer qu'une fois). */
function push_envoyer($cat, $titre, $corps, $url = '/admin/', $tag = '', $calme = 0) {
  push_fil($cat, $titre, $corps, $url, $tag);
  $r = push_reglages(); if (isset($r[$cat]) && !$r[$cat]) { push_noter($cat, $titre, 'catégorie coupée'); return 0; }
  $A = push_lire('abonnements'); if (!$A || !function_exists('curl_multi_init')) { push_noter($cat, $titre, 'aucun appareil abonné'); return 0; }
  $tag = $tag ?: $cat . '-' . substr(md5($titre . $corps), 0, 8);
  // Un seul passage sous verrou : anti-doublon et compteur de la pastille de l'icône
  $badge = push_modifier('etat', function (&$x) use ($tag, $calme) {
    $now = time(); $x['vus'] = array_filter($x['vus'] ?? [], fn($t) => $now - $t < 7 * 86400);
    if ($calme && isset($x['vus'][$tag]) && $now - $x['vus'][$tag] < $calme) return -1;
    $x['vus'][$tag] = $now; $x['non_lus'] = (int)($x['non_lus'] ?? 0) + 1; return $x['non_lus'];
  });
  if ($badge < 0) return 0;
  $msg = json_encode(['titre' => mb_substr($titre, 0, 80), 'corps' => mb_substr($corps, 0, 220), 'url' => $url, 'tag' => $tag, 'cat' => $cat, 'badge' => $badge], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  $v = push_vapid(); $mh = curl_multi_init(); $H = [];
  foreach ($A as $id => $a) {
    $corpsChiffre = push_chiffrer($msg, $a['p256dh'] ?? '', $a['auth'] ?? ''); if ($corpsChiffre === null) continue;
    $ch = curl_init($a['endpoint']);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $corpsChiffre, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3,
      CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: high',
        // Topic : du base64url valide (« agent » ou « matin », 5 lettres, n'en est pas). Un par étiquette : iPhone éteint, deux demandes restent deux notifications
        'Topic: ' . md5($tag), 'Authorization: vapid t=' . push_jwt($a['endpoint']) . ', k=' . $v['pub']]]);
    curl_multi_add_handle($mh, $ch); $H[$id] = $ch;
  }
  do { $st = curl_multi_exec($mh, $act); if ($act) curl_multi_select($mh, 1); } while ($act && $st === CURLM_OK);
  $ok = 0; $morts = []; $codes = [];
  foreach ($H as $id => $ch) {
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    // Apple, Google et Mozilla disent pourquoi ils refusent ({"reason":"…"}) : on le garde dans le journal
    $pourquoi = ''; if ($code && ($code < 200 || $code >= 300)) { $b = (string)curl_multi_getcontent($ch); $pourquoi = (json_decode($b, true)['reason'] ?? '') ?: mb_substr(trim(strip_tags($b)), 0, 60); }
    $codes[] = ($A[$id]['appareil'] ?: 'appareil') . ' ' . ($code >= 200 && $code < 300 ? 'accepté' : ($code ? "refusé ($code" . ($pourquoi !== '' ? ' ' . $pourquoi : '') . ')' : 'injoignable'));
    if ($code >= 200 && $code < 300) $ok++;
    elseif (in_array($code, [404, 410], true)) $morts[] = $id; // appareil désabonné : on l'oublie (un 403 peut être passager, on le garde)
    curl_multi_remove_handle($mh, $ch);
  }
  curl_multi_close($mh);
  push_modifier('abonnements', function (&$x) use ($morts, $H, $ok) {
    foreach ($morts as $id) unset($x[$id]);
    foreach (array_keys($H) as $id) if (isset($x[$id]) && !in_array($id, $morts, true)) $x[$id]['dernier'] = gmdate('c');
  });
  push_noter($cat, $titre, $codes ? implode(', ', $codes) : 'abonnement illisible');
  return $ok;
}
/* Centre de notifications (la cloche du BO) : garde ce que les données du site ne racontent pas déjà
   (l'agent, les rappels, les réponses, le point du matin), même si la catégorie est coupée sur l'iPhone.
   Même étiquette dans la journée → la ligne est remplacée, pas ajoutée. */
function push_fil($cat, $titre, $corps, $url, $tag) {
  if (!in_array($cat, ['agent', 'rappels', 'reponses', 'matin'], true)) return;
  push_modifier('fil', function (&$x) use ($cat, $titre, $corps, $url, $tag) {
    if ($tag !== '') $x = array_filter($x, fn($l) => ($l['tag'] ?? '') !== $tag || time() - strtotime($l['t']) > 20 * 3600);
    array_unshift($x, ['t' => gmdate('c'), 'cat' => $cat, 'titre' => mb_substr($titre, 0, 120), 'corps' => mb_substr($corps, 0, 260), 'url' => $url, 'tag' => $tag]);
    $x = array_slice(array_values($x), 0, 80);
  });
}

// Journal des 15 derniers envois : pour savoir où une notification s'est perdue
function push_noter($cat, $titre, $res) {
  push_modifier('envois', function (&$x) use ($cat, $titre, $res) {
    array_unshift($x, ['quand' => gmdate('c'), 'cat' => $cat, 'titre' => mb_substr($titre, 0, 80), 'res' => $res]); $x = array_slice($x, 0, 15);
  });
}

// Envoi après la réponse : le visiteur (clic, demande) n'attend pas les serveurs d'Apple
function push_apres($cat, $titre, $corps, $url = '/admin/', $tag = '', $calme = 0) {
  static $file = null;
  if ($file === null) {
    $file = [];
    register_shutdown_function(function () use (&$file) {
      if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
      foreach ($file as $p) { try { push_envoyer(...$p); } catch (Throwable $e) { try { push_noter($p[0], $p[1], 'erreur : ' . mb_substr($e->getMessage(), 0, 120)); } catch (Throwable $e2) {} } }
    });
  }
  $file[] = [$cat, $titre, $corps, $url, $tag, $calme];
}

// Le BO est ouvert : la pastille de l'icône repart de zéro
function push_lus() { push_modifier('etat', function (&$x) { $x['non_lus'] = 0; }); }
