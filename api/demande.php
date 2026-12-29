<?php
/* =========================================================
   DAKÉ© · réception des demandes (séances, projets de marque)
   Appelé par le site au moment où le visiteur envoie sa demande.
   - une demande = un fichier JSON, rangé HORS du dossier public du site
     (/home/<compte>/dake-demandes), lisible seulement par le back office
   - un e-mail de notification part vers contact@dake.studio
   - garde-fous : taille maximale, champ piège anti-robots, 10 envois / heure / adresse
   ========================================================= */
require __DIR__ . '/dake-mail.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function reply($code, $data) { http_response_code($code); echo json_encode($data); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(405, ['ok' => false]);

$raw = file_get_contents('php://input', false, null, 0, 40000);
$in = json_decode($raw, true);
if (!is_array($in)) reply(400, ['ok' => false]);
// Champ piège : invisible pour un humain, rempli par les robots
if (!empty($in['site'])) reply(200, ['ok' => true]);

$type = in_array($in['type'] ?? '', ['seance', 'projet'], true) ? $in['type'] : 'autre';
$canal = in_array($in['canal'] ?? '', ['email', 'instagram', 'site'], true) ? $in['canal'] : 'site';

// Nettoyage : uniquement des textes courts, à plat
function clean($v, $max = 2000) {
  if (is_array($v)) return array_slice(array_map(fn($x) => clean($x, 300), $v), 0, 30);
  if (is_bool($v) || is_int($v) || is_float($v)) return $v;
  $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$v));
  return mb_substr($v, 0, $max);
}
$data = [];
foreach ((array)($in['data'] ?? []) as $k => $v) {
  if (!preg_match('/^[a-zA-Z_]{1,40}$/', (string)$k)) continue;
  $data[$k] = clean($v);
}
if (!$data) reply(400, ['ok' => false]);

$base = dirname($_SERVER['DOCUMENT_ROOT']) . '/dake-demandes';
if (!is_dir($base) && !@mkdir($base, 0700, true)) reply(500, ['ok' => false]);

// Limite : 10 demandes par heure et par adresse (empreinte, l'adresse n'est pas gardée)
$who = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|dake');
$limFile = $base . '/.limites.json';
$lim = json_decode(@file_get_contents($limFile) ?: '{}', true) ?: [];
$now = time();
$lim = array_filter($lim, fn($t) => max($t) > $now - 3600);
$mine = array_values(array_filter($lim[$who] ?? [], fn($t) => $t > $now - 3600));
if (count($mine) >= 10) reply(429, ['ok' => false]);
$mine[] = $now; $lim[$who] = $mine;
@file_put_contents($limFile, json_encode($lim), LOCK_EX);

$id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
$rec = [
  'id' => $id,
  'recu' => gmdate('c'),
  'type' => $type,
  'canal' => $canal,
  'page' => clean($in['page'] ?? '', 300),
  'langue' => clean($in['langue'] ?? 'fr', 5),
  'site' => clean($_SERVER['HTTP_HOST'] ?? '', 100),
  'data' => $data,
];
if (!@file_put_contents("$base/$id.json", json_encode($rec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX)) reply(500, ['ok' => false]);

// Notification à contact@ : même mise en page que les e-mails clients, l'essentiel en haut,
// e-mail / téléphone / Instagram cliquables, bouton vers le back office. « Répondre » écrit au client.
$nom = trim(($data['prenom'] ?? '') . ' ' . ($data['nom'] ?? ''));
$quoi = $type === 'seance' ? 'Séance' : ($type === 'projet' ? 'Projet de marque' : 'Demande');
$staging = str_starts_with($_SERVER['HTTP_HOST'] ?? '', 'staging.');
$sujet = ($staging ? '[TEST] ' : '') . "Nouvelle demande · $quoi" . ($nom ? " · $nom" : '');
// Date du formulaire (2026-11-12) écrite en toutes lettres : « jeudi 12 novembre 2026 »
function jour_fr($v) {
  if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return $v;
  $j = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
  $mo = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
  $t = mktime(12, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
  return $j[(int)date('w', $t)] . ' ' . (int)$m[3] . ' ' . $mo[(int)$m[2] - 1] . ' ' . $m[1];
}
$txt = fn($v) => is_array($v) ? implode(', ', array_filter($v, fn($x) => $x !== '')) : (is_bool($v) ? ($v ? 'oui' : 'non') : trim((string)$v));
$v = fn($k) => $txt($data[$k] ?? '');
$bo = $staging ? 'https://staging.dake.studio/admin/' : 'https://face.dake.studio/admin/';
// Contact cliquable
$ig = ltrim($v('instagram'), '@');
$contact = array_values(array_filter([
  $v('email') ? ['E-mail', $v('email'), 'mailto:' . $v('email')] : null,
  $v('telephone') ? ['Téléphone', $v('telephone'), 'tel:' . preg_replace('/[^\d+]/', '', $v('telephone'))] : null,
  $ig ? ['Instagram', '@' . $ig, 'https://instagram.com/' . rawurlencode($ig)] : null,
]));
if ($type === 'seance') {
  $formule = preg_replace('/\s*\(([^)]*€[^)]*)\)\s*$/u', ' · $1', $v('formule'));
  $hs = str_replace('.', ',', (string)round((float)($data['heures_sup'] ?? 0), 2));
  $quand = trim(jour_fr($v('date')) . ($v('moment') ? ', ' . $v('moment') : '')) . (!empty($data['flexible']) ? ' · flexible' : '');
  $art = ['polas' => 'des Polas', 'decouverte' => 'un Book Découverte', 'book' => 'un Book', 'signature' => 'un Book Signature', 'demo' => 'une Scène de jeu'][$v('offre')] ?? null;
  $nomF = trim(preg_replace('/\s*\([^)]*€[^)]*\)\s*$/u', '', $v('formule')));
  // Formule ajoutée ou renommée dans le back office : son nom tel quel
  if (!in_array($nomF, ['Polas / Digitals', 'Book Découverte', 'Starter Book', 'Book', 'Book Signature', 'Signature Book', 'Scène de jeu', 'Acting scene'], true)) $art = '';
  if (!$art) $art = $nomF !== '' ? 'réserver « ' . $nomF . ' »' : 'une séance';
  $titre = ($v('prenom') ?: 'Quelqu’un') . " veut $art.";
  $details = array_values(array_filter([
    ['Séance', $formule . ($hs ? " + $hs h" : '')],
    $v('options') ? ['Options', $v('options')] : null,
    $v('demandes') ? ['Demandes', $v('demandes')] : null,
    ['Date', $quand],
    $v('total') ? ['Total', $v('total') . ($v('acompte') ? ' · acompte ' . $v('acompte') : '')] : null,
    ['Nom', $nom],
    ...$contact,
    ($v('profil') || $v('objectif')) ? ['Profil', implode(' · ', array_filter([$v('profil'), $v('objectif')]))] : null,
  ], fn($r) => $r && $r[1] !== ''));
} else {
  $titre = ($v('prenom') ?: 'Quelqu’un') . ($v('production') ? ' propose un projet : ' . $v('production') . '.' : ' a envoyé une demande.');
  $known = ['production', 'talents', 'casting_par_dake', 'livrables', 'diffusion', 'periode', 'flexible', 'lieu', 'budget', 'prenom', 'nom', 'role', 'email', 'telephone', 'instagram', 'brief', 'message'];
  $details = array_values(array_filter([
    $v('production') ? ['Production', $v('production')] : null,
    ($v('talents') || !empty($data['casting_par_dake'])) ? ['Casting', implode(' + ', array_filter([$v('talents'), !empty($data['casting_par_dake']) ? 'casting par DAKÉ©' : '']))] : null,
    $v('livrables') ? ['Livrables', $v('livrables')] : null,
    $v('diffusion') ? ['Diffusion', $v('diffusion')] : null,
    ($v('periode') || !empty($data['flexible'])) ? ['Période', trim(jour_fr($v('periode')) . (!empty($data['flexible']) ? ' · flexible' : ''), ' ·')] : null,
    $v('lieu') ? ['Lieu', $v('lieu')] : null,
    $v('budget') ? ['Budget', $v('budget')] : null,
    ['Nom', implode(', ', array_filter([$nom, $v('role')]))],
    ...$contact,
    // Champs d'un autre formulaire : affichés tels quels
    ...array_map(fn($k) => [ucfirst(str_replace('_', ' ', $k)), $txt($data[$k])], array_values(array_filter(array_keys($data), fn($k) => !in_array($k, $known, true) && $txt($data[$k]) !== ''))),
  ], fn($r) => $r && $r[1] !== ''));
}
$blocs = array_values(array_filter([
  ['titre' => $titre],
  "$quoi " . ($type === 'projet' ? 'reçu' : 'reçue') . ' le ' . date('d/m/Y à H:i') . ($canal !== 'site' ? " (via $canal)" : ' depuis ' . ($rec['site'] ?: 'le site')) . '.',
  ['details' => $details],
  $v('brief') ? "Brief :\n" . $v('brief') : '',
  $v('message') ? "Message :\n" . $v('message') : '',
  ['cta' => 'Ouvrir dans le back office', 'url' => $bo, 'note' => $v('email') ? 'Répondre à cet e-mail écrit directement à ' . ($v('prenom') ?: 'la personne') : ''],
]));
$hdr = !empty($data['email']) && filter_var($data['email'], FILTER_VALIDATE_EMAIL) ? ['Reply-To' => $data['email']] : [];
dake_mail('contact@dake.studio', $sujet, 'Nouvelle demande', $blocs, $hdr, false);

// Accusé de réception au visiteur (voir dake_accuse dans dake-mail.php)
// Le résultat est gardé dans la demande : le back office peut dire si le mail est parti
if (!empty($data['email']) && filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
  $rec['accuse'] = dake_accuse($data['email'], $type, '', $rec['langue'], $data['prenom'] ?? '') ? 'envoye' : 'echec';
  @file_put_contents("$base/$id.json", json_encode($rec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
} else $rec['accuse'] = 'sans-email';

// Notification sur l'iPhone (app du BO installée), envoyée après la réponse au visiteur
require_once __DIR__ . '/push-lib.php';
push_apres('demandes', 'Nouvelle demande · ' . ($nom ?: 'site'), $sujet, '/admin/#demande=' . $id, 'demande-' . $id);

reply(200, ['ok' => true, 'id' => $id]);
