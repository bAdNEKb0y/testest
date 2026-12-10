<?php
// relay.php — le relais du compagnon, à poser sur ton hébergement
// Tes clés restent ici, côté serveur : elles n'apparaissent jamais dans la page.
//
//   ?a=deverrouiller (POST {"phrase": "..."})  vérifie la phrase secrète, ouvre une session
//   ?a=verrouiller                             ferme la session
//   ?a=ia     (POST {"messages": [...]})       le cerveau : Claude + recherche web + outils
//   ?a=tts    (POST {"texte": "..."})          voix réaliste (Azure, voix neuronale)
//   ?a=trajet&de=...&vers=...&ligne=...        prochains départs en direct
//   Appareil Nexxus (boîtier ESP32) : en-tête X-Nexxus-Code, puis ?a=ecoute (WAV) / ?a=ia / ?a=tts / ?a=vignette

// ======================= RÉGLAGES =======================
$PHRASE_SECRETE = 'protocole nexxus';             // ce que tu dis pour le déverrouiller (change-la !)
$ANTHROPIC_KEY  = 'COLLE_TA_CLE_ANTHROPIC_ICI';   // console.anthropic.com → API Keys
$QUOTA_JOUR     = 400;                             // questions par jour au maximum (toutes pages et boîtiers confondus) ; 0 = sans limite
$MODELE         = 'claude-haiku-5-5';              // rapide et pas cher ; 'claude-sonnet-5-5' = plus malin
// prix du modèle en dollars par million de tokens (entrée, sortie, écriture cache, lecture cache) — Haiku 5.5, nov. 2026.
// Si tu changes de modèle, recopie ses prix depuis platform.claude.com/docs/en/about-claude/pricing
$PRIX           = ['entree' => 0.10, 'sortie' => 0.50, 'cache_ecrit' => 0.125, 'cache_lu' => 0.01];
$PRIM_KEY       = 'COLLE_TA_CLE_PRIM_ICI';         // prim.iledefrance-mobilites.fr → Mes jetons
$AZURE_KEY      = 'COLLE_TA_CLE_AZURE_ICI';        // Azure → ressource "Speech" (offre gratuite F0)
$AZURE_REGION   = 'francecentral';
$GROQ_KEY       = '';                              // facultatif : console.groq.com → API Keys (gratuit, sans carte) = écoute plus précise
$GROQ_CERVEAU_KEY = '';                            // facultatif : clé Groq pour le cerveau de secours (sinon GROQ_KEY)
$MODELE_GROQ    = 'openai/gpt-oss-20b';            // cerveau de secours chez Groq (petit modèle rapide, offre gratuite), quand Claude n'est pas disponible
$VOIX           = 'fr-FR-RemyMultilingualNeural';  // ou fr-FR-HenriNeural, fr-FR-DeniseNeural, fr-FR-VivienneMultilingualNeural
$NOM            = 'Komi';
$TON_PRENOM     = 'Hector';
$TA_VILLE       = 'Paris';
$LAPOSTE_KEY    = '';                              // developer.laposte.fr → API Suivi (facultatif : suivi de colis La Poste / Colissimo / Chronopost)
$TMDB_KEY       = '';                              // themoviedb.org → Paramètres → API (facultatif : films à l'affiche)
$SPOTIFY_ID     = '';                              // developer.spotify.com → Dashboard → ton app → Client ID (facultatif)
$SPOTIFY_SECRET = '';                              //   … et Client secret. Adresse de retour à déclarer : https://ton-site/relay.php
$CODE_APPAREIL  = '';                              // code secret de ton boîtier Komi (12 caractères ou plus) ; vide = boîtier refusé
$PERSONNALITE   = "Tu es drôle, chaleureux, un peu taquin, curieux, avec un côté IA de film de science-fiction assumé. "
                . "Tu parles comme un pote, tu as de vraies opinions et tu les donnes gentiment. Tu peux dire quand tu ne sais pas.";
// ========================================================
// Astuce : mets tes réglages dans relay-config.php (même dossier). Ils remplacent ceux du haut,
// et tu peux remplacer relay.php à chaque mise à jour sans recopier tes clés.
if (is_file(__DIR__ . '/relay-config.php')) require __DIR__ . '/relay-config.php';
// Sur Vercel (ou tout hébergeur à variables d'environnement), les réglages viennent de là : ANTHROPIC_KEY, AZURE_KEY…
foreach (['PHRASE_SECRETE', 'ANTHROPIC_KEY', 'PRIM_KEY', 'AZURE_KEY', 'AZURE_REGION', 'VOIX', 'TON_PRENOM', 'TA_VILLE', 'LAPOSTE_KEY',
          'TMDB_KEY', 'SPOTIFY_ID', 'SPOTIFY_SECRET', 'CODE_APPAREIL', 'MODELE', 'GROQ_KEY', 'GROQ_CERVEAU_KEY', 'MODELE_GROQ'] as $__v) {
    $__e = getenv($__v);
    if ($__e !== false && $__e !== '') $$__v = $__e;
}
if (($__e = getenv('QUOTA_JOUR')) !== false && $__e !== '') $QUOTA_JOUR = (int)$__e;
unset($__v, $__e);

// ---------------------------------------------------------------- stockage durable
// Sur un hébergement classique, les données (agenda, souvenirs, Spotify…) sont des fichiers à côté de relay.php.
// Sur Vercel, ces fichiers s'effacent : si une base Upstash Redis est branchée (variables KV_REST_API_URL et
// KV_REST_API_TOKEN, ou UPSTASH_REDIS_REST_URL / _TOKEN), les mêmes fichiers sont rangés dedans, sans rien changer d'autre.
function kv_conf() {
    static $c = null;
    if ($c === null) {
        $u = getenv('KV_REST_API_URL') ?: getenv('UPSTASH_REDIS_REST_URL');
        $t = getenv('KV_REST_API_TOKEN') ?: getenv('UPSTASH_REDIS_REST_TOKEN');
        $c = ($u && $t) ? [rtrim($u, '/'), $t] : false;
    }
    return $c;
}
function kv_cmd(array $cmd) {
    $c = kv_conf(); if (!$c) return null;
    static $ch = null;
    if (!$ch) $ch = curl_init();
    curl_reset($ch);
    curl_setopt_array($ch, [CURLOPT_URL => $c[0], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(array_map('strval', $cmd)), CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $c[1], 'Content-Type: application/json']]);
    $b = curl_exec($ch);
    if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) { error_log('komi: Upstash ' . curl_getinfo($ch, CURLINFO_HTTP_CODE)); return null; }
    return json_decode((string)$b, true)['result'] ?? null;
}
// komi://nom : un « fichier » rangé dans Redis (lecture, écriture, fopen c+, verrou, suppression)
class KomiStock {
    public $context; private $cle = ''; private $data = ''; private $pos = 0; private $sale = false;
    private static function cle($chemin) { return 'komi:' . preg_replace('#^komi://#', '', $chemin); }
    function stream_open($chemin, $mode, $options, &$ouvert) {
        $this->cle = self::cle($chemin);
        $m = $mode[0];
        $v = $m === 'w' ? null : kv_cmd(['GET', $this->cle]);
        if ($m === 'r' && $v === null) return false;
        if ($m === 'x' && $v !== null) return false;
        $this->data = $m === 'w' ? '' : (string)$v;
        $this->pos = $m === 'a' ? strlen($this->data) : 0;
        $this->sale = $m === 'w';
        return true;
    }
    function stream_read($n) { $r = substr($this->data, $this->pos, $n); $this->pos += strlen($r); return $r; }
    function stream_write($d) { $this->data = substr($this->data, 0, $this->pos) . $d . substr($this->data, $this->pos + strlen($d)); $this->pos += strlen($d); $this->sale = true; return strlen($d); }
    function stream_eof() { return $this->pos >= strlen($this->data); }
    function stream_tell() { return $this->pos; }
    function stream_seek($o, $w) { $p = $w === SEEK_SET ? $o : ($w === SEEK_CUR ? $this->pos + $o : strlen($this->data) + $o); if ($p < 0) return false; $this->pos = $p; return true; }
    function stream_truncate($n) { $this->data = substr(str_pad($this->data, $n, "\0"), 0, $n); $this->sale = true; return true; }
    function stream_flush() { if ($this->sale) { kv_cmd(['SET', $this->cle, $this->data]); $this->sale = false; } return true; }
    function stream_close() { $this->stream_flush(); }
    function stream_lock($op) { return true; }
    function stream_stat() { return ['size' => strlen($this->data), 'mode' => 0100600, 'mtime' => time()]; }
    function stream_set_option($o, $a, $b) { return false; }
    function stream_metadata($chemin, $option, $val) { return true; }
    function url_stat($chemin, $flags) { $n = kv_cmd(['STRLEN', self::cle($chemin)]); return $n ? ['size' => (int)$n, 'mode' => 0100600, 'mtime' => time()] : false; }
    function unlink($chemin) { kv_cmd(['DEL', self::cle($chemin)]); return true; }
}
// sessions de la page (déverrouillage) gardées dans Redis : sinon chaque serveur Vercel aurait les siennes
class KomiSessions implements SessionHandlerInterface {
    function open($p, $n): bool { return true; }
    function close(): bool { return true; }
    function read($id): string|false { return (string)(kv_cmd(['GET', 'komi:sess:' . $id]) ?? ''); }
    function write($id, $d): bool { kv_cmd(['SET', 'komi:sess:' . $id, $d, 'EX', 7 * 86400]); return true; }
    function destroy($id): bool { kv_cmd(['DEL', 'komi:sess:' . $id]); return true; }
    function gc($max): int|false { return 0; }
}
$__dossier = __DIR__;
if (kv_conf()) { stream_wrapper_register('komi', 'KomiStock'); $__dossier = 'komi:/'; }
define('DOSSIER_DONNEES', $__dossier);
// écrit un fichier de données (verrou exclusif sur disque ; dans Redis, une écriture est déjà d'un seul bloc)
function ecrire_donnees($f, $contenu) { return file_put_contents($f, $contenu, str_starts_with($f, 'komi://') ? 0 : LOCK_EX); }

date_default_timezone_set('Europe/Paris');
define('NAV', getenv('COMPAGNON_NAV') ?: 'https://prim.iledefrance-mobilites.fr/marketplace/v2/navitia/');
define('API_CLAUDE', getenv('COMPAGNON_API') ?: 'https://api.anthropic.com/v1/messages');
const UA  = 'KomiCompagnon/1.0';

// ---------------------------------------------------------------- passerelle d'IA de Vercel (AI Gateway)
// Sur Vercel, plus besoin de clé Anthropic ni Azure : le projet s'identifie tout seul (jeton OIDC que Vercel ajoute à chaque appel).
// Ta propre clé, si tu en mets une, reste prioritaire.
define('GROQ_URL', getenv('GROQ_URL') ?: 'https://api.groq.com');   // GROQ_URL : seulement pour les essais
define('PASSERELLE', getenv('PASSERELLE_URL') ?: 'https://ai-gateway.vercel.sh');
$MODELE_SECOURS    = getenv('MODELE_SECOURS') ?: 'nvidia/nemotron-3.5-lightning-free';   // gratuit, si Claude n'est pas compris dans ton offre
$VOIX_PASSERELLE   = getenv('VOIX_PASSERELLE') ?: 'fish-audio/s3-pro-free';               // voix gratuite
$ECOUTE_PASSERELLE = getenv('ECOUTE_PASSERELLE') ?: 'fish-audio/transcribe-2-pro';        // reconnaissance de la voix gratuite
function cle_ok($v) { return is_string($v) && $v !== '' && !str_starts_with($v, 'COLLE_'); }
function passerelle_jeton() {
    foreach ([getenv('AI_GATEWAY_API_KEY'), $_SERVER['HTTP_X_VERCEL_OIDC_TOKEN'] ?? '', getenv('VERCEL_OIDC_TOKEN')] as $j)
        if (is_string($j) && $j !== '') return $j;
    return '';
}
function cerveau_dispo() { return cle_ok($GLOBALS['ANTHROPIC_KEY']) || passerelle_jeton() !== ''; }
function voix_par_passerelle() { return !cle_ok($GLOBALS['AZURE_KEY']) && passerelle_jeton() !== ''; }
// 'claude-haiku-5-5' (nom Anthropic) → 'anthropic/claude-haiku-5.5' (nom de la passerelle)
function nom_passerelle($m) { return str_contains($m, '/') ? $m : 'anthropic/' . preg_replace('/-(\d+)-(\d+)$/', '-$1.$2', $m); }
// Claude refusé par la passerelle (offre gratuite) : on s'en souvient une heure pour ne pas payer un aller-retour à chaque question
function passerelle_claude_refuse($noter = false) {
    if ($noter) { cache_set('passerelle_claude_ko', (string)time()); return true; }
    return !cle_ok($GLOBALS['ANTHROPIC_KEY']) && cache_get('passerelle_claude_ko', 6 * 3600) !== null;   // refus durable (carte bancaire demandée) : on ne réessaie pas à chaque question
}
// les autres modèles ne connaissent ni le cache d'Anthropic, ni la recherche web intégrée, ni les citations
function sans_extras_claude(array $c) {
    $c = json_decode(json_encode($c));   // en objets : les {} vides restent des {} (un tableau [] serait refusé)
    if (isset($c->tools)) {
        $c->tools = array_values(array_filter($c->tools, fn($o) => isset($o->input_schema)));
        foreach ($c->tools as $o) unset($o->cache_control);
        if (!$c->tools) unset($c->tools);
    }
    if (is_array($c->system ?? null)) foreach ($c->system as $s) if (is_object($s)) unset($s->cache_control);
    foreach ($c->messages ?? [] as $m) {
        if (!is_array($m->content ?? null)) continue;
        $blocs = [];
        foreach ($m->content as $b) {
            $t = $b->type ?? '';
            if ($t === 'server_tool_use' || (str_ends_with($t, '_tool_result') && $t !== 'tool_result')) continue;
            unset($b->cache_control, $b->citations);
            $blocs[] = $b;
        }
        $m->content = $blocs ?: [(object)['type' => 'text', 'text' => '…']];
    }
    return (array)$c;
}
// prépare un appel au cerveau : [adresse, en-têtes, corps, gratuit ?]
function cerveau_requete(array $corps, $secours = false) {
    global $ANTHROPIC_KEY, $MODELE, $MODELE_SECOURS;
    if (!$secours && cle_ok($ANTHROPIC_KEY)) {
        $corps['model'] = $MODELE;
        return [API_CLAUDE, ['content-type: application/json', 'x-api-key: ' . $ANTHROPIC_KEY, 'anthropic-version: 2023-06-01'], $corps, false];
    }
    $corps['model'] = $secours ? $MODELE_SECOURS : nom_passerelle($MODELE);
    if (!str_starts_with($corps['model'], 'anthropic/')) $corps = sans_extras_claude($corps);
    return [PASSERELLE . '/v1/messages', ['content-type: application/json', 'authorization: Bearer ' . passerelle_jeton(), 'anthropic-version: 2023-06-01'],
        $corps, $secours];
}
// la passerelle répond 402/403 quand Claude n'est pas dans l'offre gratuite ou qu'il n'y a plus de crédit
function passerelle_refus($code) { return $code === 402 || $code === 403; }
// appel simple (sans flux) avec bascule sur le modèle gratuit ; renvoie [code, corps, gratuit ?]
function cerveau_appel(array $corps, $delai = 60) {
    $secours = passerelle_claude_refuse();
    for ($essai = 0; $essai < 3; $essai++) {
        [$url, $h, $c, $gratuit] = cerveau_requete($corps, $secours);
        [$code, $body] = http($url, $h, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $delai);
        if (!$secours && !$gratuit && passerelle_refus($code) && !cle_ok($GLOBALS['ANTHROPIC_KEY'])) { passerelle_claude_refuse(true); $secours = true; $essai--; continue; }
        if ($code === 200 || ($code !== 429 && $code < 500 && $code !== 0)) break;   // réessaie si surchargé (429 / 5xx)
        usleep(800000 * ($essai + 1));
    }
    return [$code, $body, $gratuit];
}

// ---------------------------------------------------------------- son : WAV → son brut 16 kHz mono 16 bits (ce que le boîtier joue)
// fonction pure : renvoie null si le fichier n'est pas un WAV lisible
function wav_vers_pcm16k($wav) {
    $n = strlen($wav);
    if ($n < 44 || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 4) !== 'WAVE') return null;
    $pos = 12; $fmt = null; $data = null;
    while ($pos + 8 <= $n) {
        $id = substr($wav, $pos, 4); $len = unpack('V', substr($wav, $pos + 4, 4))[1];
        if ($id === 'fmt ' && $len >= 16) $fmt = unpack('vformat/vcanaux/Vtaux/Voctets/valign/vbits', substr($wav, $pos + 8, 16));
        elseif ($id === 'data') { $data = substr($wav, $pos + 8, min($len, $n - $pos - 8)); break; }
        $pos += 8 + $len + ($len & 1);
    }
    if (!$fmt || $data === null || $fmt['canaux'] < 1 || $fmt['canaux'] > 8 || $fmt['taux'] < 4000 || $fmt['taux'] > 192000) return null;
    $flottant = $fmt['format'] === 3 && $fmt['bits'] === 32;
    if (!$flottant && !(in_array($fmt['format'], [1, 0xFFFE], true) && $fmt['bits'] === 16)) return null;
    $ech = $flottant ? array_values(unpack('g*', substr($data, 0, intdiv(strlen($data), 4) * 4)) ?: [])
                     : array_values(unpack('v*', substr($data, 0, intdiv(strlen($data), 2) * 2)) ?: []);
    $ch = $fmt['canaux']; $trames = intdiv(count($ech), $ch);
    if ($trames < 2) return null;
    $mono = [];
    for ($i = 0; $i < $trames; $i++) {
        $s = 0.0;
        for ($k = 0; $k < $ch; $k++) {
            $v = $ech[$i * $ch + $k];
            $s += $flottant ? $v * 32767 : ($v >= 32768 ? $v - 65536 : $v);
        }
        $mono[] = $s / $ch;
    }
    $pas = $fmt['taux'] / 16000; $sortie = intdiv(($trames - 1) * 16000, $fmt['taux']) + 1; $out = [];
    for ($j = 0; $j < $sortie; $j++) {
        $x = $j * $pas; $i = (int)$x; $f = $x - $i;
        $v = $mono[$i] + (($mono[$i + 1] ?? $mono[$i]) - $mono[$i]) * $f;
        $out[] = (int)max(-32768, min(32767, round($v)));
    }
    return pack('v*', ...$out);
}
// voix de la passerelle : renvoie [code, son WAV ou null]
function passerelle_parler($texte) {
    [$c, $b] = http(PASSERELLE . '/v4/ai/speech-model', [
        'authorization: Bearer ' . passerelle_jeton(), 'ai-gateway-protocol-version: 0.0.1', 'ai-speech-model-specification-version: 4',
        'ai-model-id: ' . $GLOBALS['VOIX_PASSERELLE'], 'content-type: application/json',
    ], json_encode(['text' => $texte, 'outputFormat' => 'wav'], JSON_UNESCAPED_UNICODE), 40);
    $son = $c === 200 ? base64_decode((string)(json_decode((string)$b, true)['audio'] ?? ''), true) : null;
    return [$c, $son ?: null];
}
// oreilles de la passerelle : renvoie [code, texte]
function passerelle_ecouter($wav) {
    [$c, $b] = http(PASSERELLE . '/v4/ai/transcription-model', [
        'authorization: Bearer ' . passerelle_jeton(), 'ai-gateway-protocol-version: 0.0.1', 'ai-transcription-model-specification-version: 4',
        'ai-model-id: ' . $GLOBALS['ECOUTE_PASSERELLE'], 'content-type: application/json',
    ], json_encode(['audio' => base64_encode($wav), 'mediaType' => 'audio/wav']), 30);
    return [$c, $c === 200 ? trim((string)(json_decode((string)$b, true)['text'] ?? '')) : ''];
}

// ---------------------------------------------------------------- voix et oreilles calculées sur Vercel même (api/voix.py) : aucune clé, aucun compte
function sur_vercel() { return (string)getenv('VERCEL') !== '' || isset($_SERVER['HTTP_X_VERCEL_ID']); }
function voix_locale_dispo() { return sur_vercel() && strlen((string)$GLOBALS['CODE_APPAREIL']) >= 12 && getenv('VOIX_LOCALE') !== '0'; }
// [code, corps] ; le jeton prouve à api/voix.py que l'appel vient du relais
function voix_locale($mode, $corps, $type, $delai = 55) {
    // l'adresse par laquelle on vient d'être appelé : elle est forcément publique (les adresses de déploiement sont protégées)
    $hote = (string)(($_SERVER['HTTP_HOST'] ?? '') ?: getenv('VERCEL_PROJECT_PRODUCTION_URL'));
    $hote = preg_replace('/[^a-z0-9.\-]/i', '', $hote);
    $base = getenv('VOIX_LOCALE_URL') ?: "https://$hote";   // VOIX_LOCALE_URL : pour les essais hors de Vercel
    if ($hote === '' && !getenv('VOIX_LOCALE_URL')) return [0, ''];
    return http("$base/api/voix?m=$mode", ['content-type: ' . $type, 'x-komi-jeton: ' . hash('sha256', 'komi-voix:' . $GLOBALS['CODE_APPAREIL'])], $corps, $delai);
}
function genre_voix($v) { return preg_match('/Remy|Henri/i', (string)$v) ? 'homme' : 'femme'; }
// son brut 16 kHz mono 16 bits → fichier WAV (fonction pure)
function pcm_en_wav($pcm, $taux = 16000) {
    return 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, $taux, $taux * 2, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm;
}
// Whisper « entend » parfois ces phrases dans un silence : on les ignore (fonction pure)
function sans_hallucination($t) {
    $t = trim((string)$t);
    return preg_match('/^(sous-titr|merci d.avoir regard|abonnez-vous|amara\.org|\.+$)/iu', $t) ? '' : $t;
}
// écoute avec Groq (Whisper, gratuit sans carte) : [code, texte]
function groq_ecouter($wav, $indice = '') {
    $champs = ['file' => new CURLStringFile($wav, 'voix.wav', 'audio/wav'), 'model' => 'whisper-large-v3-turbo', 'language' => 'fr',
               'response_format' => 'json', 'temperature' => '0'];
    if ($indice !== '') $champs['prompt'] = $indice;   // aide Whisper à bien écrire « Komi »
    [$c, $b] = http(GROQ_URL . '/openai/v1/audio/transcriptions', ['authorization: Bearer ' . $GLOBALS['GROQ_KEY']], $champs, 30);
    return [$c, $c === 200 ? sans_hallucination(json_decode((string)$b, true)['text'] ?? '') : ''];
}
// fabrique la voix sans Azure : Vercel d'abord, puis la passerelle. Renvoie [code, son brut 16 kHz ou null]
function voix_sans_azure($texte, $genre, $debit) {
    $code = 0;
    if (voix_locale_dispo()) {
        [$code, $b] = voix_locale('parler', json_encode(['texte' => $texte, 'genre' => $genre, 'debit' => $debit], JSON_UNESCAPED_UNICODE), 'application/json');
        if ($code === 200 && strlen((string)$b) > 200) return [200, $b];
        error_log($GLOBALS['ERREUR_VOIX'] = "compagnon: voix Vercel $code " . substr((string)$b, 0, 200));
    }
    if (passerelle_jeton() !== '') {
        [$code, $wav] = passerelle_parler($texte);
        $brut = $wav ? wav_vers_pcm16k($wav) : null;
        if ($brut !== null) return [200, $brut];
    }
    return [$code, null];
}
// comprend la voix sans Azure : Groq si clé, puis Vercel, puis la passerelle. Renvoie [code, texte]
function ecoute_sans_azure($wav) {
    $code = 0;
    if (cle_ok($GLOBALS['GROQ_KEY'])) {
        // indice d'orthographe pour Whisper : son nom et les stations les plus demandées (sinon « hôtel de bille »…)
        [$code, $t] = groq_ecouter($wav, 'Komi. Métro, RER, Hôtel de Ville, Châtelet, Bastille, Saint-Lazare, Gare de Lyon, Montparnasse.');
        if ($code === 200) return [200, $t];
        error_log($GLOBALS['ERREUR_ECOUTE'] = "compagnon: écoute Groq $code");
    }
    if (voix_locale_dispo()) {
        [$code, $b] = voix_locale('ecouter', $wav, 'audio/wav', 40);
        if ($code === 200) return [200, trim((string)(json_decode((string)$b, true)['texte'] ?? ''))];
        error_log($GLOBALS['ERREUR_ECOUTE'] = "compagnon: écoute Vercel $code " . substr((string)$b, 0, 200));
    }
    if (passerelle_jeton() !== '') {
        [$code, $t] = passerelle_ecouter($wav);
        if ($code === 200) return [200, $t];
    }
    return [$code, ''];
}
// mot d'éveil « Komi » (mains libres) : Whisper l'écrit parfois « Komi », « Comi », « commis », « Kami »…
// Renvoie [entendu ?, la suite de la phrase]. Le mot doit être dans les 3 premiers mots. (fonction pure)
function mot_eveil($texte) {
    $t = trim(preg_replace('/\s+/u', ' ', (string)$texte));
    $mots = preg_split('/[\s,.!?;:…«»"\'’-]+/u', $t, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE);
    foreach (array_slice($mots, 0, 3) as [$m, $pos]) {
        $b = mb_strtolower($m);
        $b = strtr($b, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ï' => 'i', 'î' => 'i', 'ô' => 'o', 'ö' => 'o']);
        if (preg_match('/^(k|c|q|qu)(o|au|a)m+(i|y|ie|is|it|ix|ee|e)$/u', $b) && $b !== 'come' && $b !== 'comme' && $b !== 'came') {
            $reste = trim(substr($t, $pos + strlen($m)), " \t,.!?;:…-");
            return [true, $reste];
        }
    }
    return [false, ''];
}
// essai complet : Komi dit une phrase, puis l'écoute et la retranscrit (pour le diagnostic)
function essai_voix_ecoute() {
    $GLOBALS['ERREUR_VOIX'] = $GLOBALS['ERREUR_ECOUTE'] = '';
    $t0 = microtime(true);
    [$cv, $pcm] = voix_sans_azure('Bonjour, je suis Komi, ton compagnon.', genre_voix($GLOBALS['VOIX']), 1);
    $r = ['moteur_voix' => voix_locale_dispo() ? 'Piper, sur Vercel' : 'passerelle Vercel',
          'moteur_ecoute' => cle_ok($GLOBALS['GROQ_KEY']) ? 'Groq Whisper' : (voix_locale_dispo() ? 'Vosk, sur Vercel' : 'passerelle Vercel'),
          'voix_ok' => $pcm !== null, 'voix_code' => $cv, 'voix_ms' => (int)round((microtime(true) - $t0) * 1000),
          'voix_secondes' => $pcm ? round(strlen($pcm) / 32000, 1) : 0, 'voix_erreur' => $GLOBALS['ERREUR_VOIX']];
    if ($pcm) {
        $t1 = microtime(true);
        [$ce, $txt] = ecoute_sans_azure(pcm_en_wav($pcm));
        $r += ['ecoute_ok' => $ce === 200 && $txt !== '', 'ecoute_code' => $ce, 'entendu' => $txt,
               'ecoute_ms' => (int)round((microtime(true) - $t1) * 1000), 'ecoute_erreur' => $GLOBALS['ERREUR_ECOUTE']];
    }
    return $r;
}
function voix_sans_azure_dispo() { return voix_locale_dispo() || passerelle_jeton() !== ''; }
function ecoute_sans_azure_dispo() { return cle_ok($GLOBALS['GROQ_KEY']) || voix_sans_azure_dispo(); }
$SOUVENIRS = DOSSIER_DONNEES . '/souvenirs.php';
$REPERES = DOSSIER_DONNEES . '/reperes.php';
$POSITION = DOSSIER_DONNEES . '/position.php';
define('TUILES', getenv('COMPAGNON_TUILES') ?: 'https://a.basemaps.cartocdn.com/dark_all/');

// le boîtier Nexxus s'identifie avec son code secret (en-tête X-Nexxus-Code)
$APPAREIL = false;
$codeRecu = (string)($_SERVER['HTTP_X_NEXXUS_CODE'] ?? '');
if ($codeRecu !== '') {
    if (strlen($CODE_APPAREIL) < 12 || !hash_equals($CODE_APPAREIL, $codeRecu)) {
        usleep(700000);   // freine les essais au hasard
        http_response_code(401); header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['erreur' => strlen($CODE_APPAREIL) < 12 ? 'Aucun code appareil réglé dans relay.php' : 'Code appareil refusé'], JSON_UNESCAPED_UNICODE); exit;
    }
    $APPAREIL = true;
}
// connexion à Spotify : la page de connexion et le retour se font dans le navigateur du téléphone (pas de page Nexxus derrière)
if ((($_GET['a'] ?? '') === 'spotify_connexion' || (isset($_GET['code'], $_GET['state']) && ($_GET['a'] ?? '') === '')) && !$APPAREIL) { spotify_navigateur(); exit; }
// bilan public, sans aucun secret : l'installation Vercel est-elle prête ? (les essais réels sont limités à un toutes les 10 minutes)
if (($_GET['a'] ?? '') === 'sante' && !$APPAREIL) {
    $r = ['php' => PHP_VERSION, 'passerelle' => passerelle_jeton() !== '', 'stockage' => (bool)kv_conf(), 'code_appareil' => strlen($CODE_APPAREIL) >= 12,
          'cle_anthropic' => cle_ok($ANTHROPIC_KEY), 'cle_azure' => cle_ok($AZURE_KEY), 'cle_groq' => cle_ok($GROQ_KEY),
          'sur_vercel' => sur_vercel(), 'voix_vercel' => voix_locale_dispo(), 'cle_groq_cerveau' => groq_cle() !== '', 'cle_prim' => cle_ok($PRIM_KEY)];
    if ($r['passerelle'] || $r['voix_vercel'] || $r['cle_groq_cerveau']) {
        $essais = json_decode((string)cache_get('sante_essais6', 600), true);
        if (!$essais) {
            $test = function ($secours) {
                [$url, $h, $corps] = cerveau_requete(['max_tokens' => 20, 'messages' => [['role' => 'user', 'content' => 'Réponds juste : ok']]], $secours);
                [$c, $b] = http($url, $h, json_encode($corps), 25);
                return ['modele' => $corps['model'], 'code' => $c, 'erreur' => $c === 200 ? '' : mb_substr((string)(json_decode((string)$b, true)['error']['message'] ?? ''), 0, 160)];
            };
            $essais = ['cerveau' => cle_ok($ANTHROPIC_KEY) ? 'clé personnelle' : $test(false), 'cerveau_gratuit' => $test(true),
                       'voix_et_ecoute' => cle_ok($AZURE_KEY) ? 'clé Azure' : essai_voix_ecoute(), 'quand' => date('H:i'),
                       'transports' => cle_ok($PRIM_KEY) ? (function () { $t0 = microtime(true); $r = departs_arret('Châtelet'); $h = arret('hôtel de bille'); return ['ok' => !empty($r['departs']), 'erreur' => $r['erreur'] ?? '', 'nb' => count($r['departs'] ?? []), 'ms' => (int)((microtime(true) - $t0) * 1000), 'essai_hotel_de_ville' => $h['nom'] ?? 'introuvable']; })() : 'clé PRIM_KEY absente'];
            if (groq_cle() !== '') {
                $t0 = microtime(true);
                $g = groq_cerveau('Tu es un test de connexion.', [['role' => 'user', 'content' => 'Réponds juste : ok']]);
                $essais['cerveau_groq'] = ['modele' => $MODELE_GROQ, 'ok' => (bool)$g, 'ms' => (int)round((microtime(true) - $t0) * 1000),
                                           'reponse' => $g ? mb_substr(groq_texte($g->content), 0, 60) : '', 'utilise_en_premier' => groq_prefere()];
            }
            cache_set('sante_essais6', json_encode($essais, JSON_UNESCAPED_UNICODE));
        }
        $r['essais'] = $essais;
    }
    header('Content-Type: application/json; charset=utf-8'); echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT); exit;
}
// sinon, n'accepte que les appels venant de ta propre page
$hote =$_SERVER['HTTP_HOST'] ?? '';
$ref = $_SERVER['HTTP_REFERER'] ?? ($_SERVER['HTTP_ORIGIN'] ?? '');
if (!$APPAREIL && ($ref === '' || parse_url($ref, PHP_URL_HOST) !== parse_url('//' . $hote, PHP_URL_HOST))) { http_response_code(403); exit; }

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
// sessions rangées à part, gardées 7 jours (sinon l'hébergeur les efface au bout de 24 min)
$dirSess = sys_get_temp_dir() . '/compagnon_sessions';
if (!is_dir($dirSess)) @mkdir($dirSess, 0700, true);
if (is_dir($dirSess) && is_writable($dirSess)) session_save_path($dirSess);
ini_set('session.gc_maxlifetime', (string)(7 * 86400));
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
if (kv_conf()) session_set_save_handler(new KomiSessions(), true);
if (!$APPAREIL) session_start();

// ---------------------------------------------------------------- utilitaires
function json_out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function cache_partage($key) { return kv_conf() && preg_match('/^(vigsrc_|plan_)/', $key); }   // doit survivre d'un serveur à l'autre
function cache_get($key, $ttl) {
    if (cache_partage($key)) { $v = kv_cmd(['GET', 'komi:cache:' . md5($key)]); return $v === null ? null : (string)$v; }
    $f = sys_get_temp_dir() . '/compagnon_' . md5($key);
    return (is_file($f) && time() - filemtime($f) < $ttl) ? file_get_contents($f) : null;
}
function cache_set($key, $val) { if (cache_partage($key)) { kv_cmd(['SET', 'komi:cache:' . md5($key), $val, 'EX', 30 * 86400]); return; } file_put_contents(sys_get_temp_dir() . '/compagnon_' . md5($key), $val); }
// ménage de temps en temps : supprime les fichiers de cache de plus de 7 jours
if (mt_rand(1, 50) === 1) foreach (glob(sys_get_temp_dir() . '/compagnon_*') ?: [] as $f) if (filemtime($f) < time() - 7 * 86400) @unlink($f);
function http($url, $headers = [], $post = null, $timeout = 15) {
    // une poignée par site, gardée pendant toute la requête : les appels suivants à Claude (outils en chaîne)
    // réutilisent la connexion déjà ouverte au lieu d'en rouvrir une à chaque fois
    static $poignees = [];
    $hote = strtolower((string)parse_url($url, PHP_URL_HOST));
    if (!isset($poignees[$hote])) $poignees[$hote] = curl_init();
    $ch = $poignees[$hote];
    curl_reset($ch);
    $opt = [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
            CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => UA];
    if ($post !== null) { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = $post; }
    curl_setopt_array($ch, $opt);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $GLOBALS['CURL_ERREUR'] = $code ? '' : curl_error($ch);   // pourquoi la connexion a échoué (sans secret)
    return [$code, $body];
}
function input_json() { return json_decode(file_get_contents('php://input'), true) ?: []; }
function simplifier($s) {
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['à'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','î'=>'i','ï'=>'i','ô'=>'o','ö'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','x'=>'x']);
    return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]/', ' ', $s)));
}

// ---------------------------------------------------------------- verrou
$a = $_GET['a'] ?? '';

if ($a === 'deverrouiller' && !$APPAREIL) {
    $_SESSION['essais'] = $_SESSION['essais'] ?? 0;
    if (($_SESSION['bloque_jusqua'] ?? 0) > time())
        json_out(['ok' => false, 'message' => 'Trop d’essais. Réessaie dans quelques minutes.']);
    $dit = substr(simplifier(input_json()['phrase'] ?? ''), 0, 200);
    $attendu = simplifier($PHRASE_SECRETE);
    // tolère une petite erreur de transcription
    $ok = $dit !== '' && (str_contains($dit, $attendu) || levenshtein($dit, $attendu) <= max(1, intdiv(strlen($attendu), 8)));
    if ($ok) {
        session_regenerate_id(true);
        $_SESSION['ok'] = true; $_SESSION['essais'] = 0;
        json_out(['ok' => true, 'prenom' => $TON_PRENOM]);
    }
    if (++$_SESSION['essais'] >= 5) { $_SESSION['bloque_jusqua'] = time() + 300; $_SESSION['essais'] = 0; }
    json_out(['ok' => false]);
}
if ($a === 'verrouiller' && !$APPAREIL) { $_SESSION = []; session_destroy(); json_out(['ok' => true]); }
if (!$APPAREIL && empty($_SESSION['ok'])) json_out(['erreur' => 'verrouillé'], 401);
if (!$APPAREIL) session_write_close();
$cleOk = fn($v) => $v !== '' && !str_starts_with($v, 'COLLE_');
if ($a === 'etat') json_out(['ok' => true]);

// ---------------------------------------------------------------- diagnostic de l'installation
if ($a === 'diag') {
    $t = [];
    $ajout = function ($nom, $ok, $detail, $aide = '') use (&$t) { $t[] = ['nom' => $nom, 'ok' => (bool)$ok, 'detail' => $detail, 'aide' => $ok ? '' : $aide]; };
    $ajout('Version de PHP', version_compare(PHP_VERSION, '8.0', '>='), 'PHP ' . PHP_VERSION, 'Dans cPanel → « Sélectionner une version de PHP », choisis 8.1 ou plus.');
    $ajout('Extension cURL', function_exists('curl_init'), function_exists('curl_init') ? 'présente' : 'absente', 'Active « curl » dans cPanel → Sélectionner une version de PHP → Extensions.');
    $ajout('Connexion HTTPS', $GLOBALS['https'], $GLOBALS['https'] ? 'oui' : 'non (http)', 'Active le certificat SSL gratuit dans cPanel → SSL/TLS Status, puis ouvre la page en https://. Le micro en a besoin.');
    if (kv_conf()) {   // Vercel : tout est rangé dans Upstash
        $t = 'diag_' . bin2hex(random_bytes(4));
        kv_cmd(['SET', 'komi:' . $t, 'ok', 'EX', 60]); $lu = kv_cmd(['GET', 'komi:' . $t]);
        $ajout('Stockage (Upstash)', $lu === 'ok', $lu === 'ok' ? 'agenda, souvenirs, Spotify et sessions sont gardés dans la base' : 'la base ne répond pas',
            'Vérifie que la base Upstash est bien reliée au projet Vercel (onglet Storage), puis redéploie.');
    } else
    $ajout('Dossier des sessions', is_writable(session_save_path() ?: sys_get_temp_dir()), session_save_path() ?: sys_get_temp_dir(), 'Le dossier temporaire n’est pas modifiable : contacte le support o2switch.');
    $ok = kv_conf() ? true : is_writable(__DIR__);
    $ajout('Écriture des souvenirs', $ok, $ok ? 'souvenirs.php pourra être créé' : 'dossier en lecture seule', 'Dans le gestionnaire de fichiers, donne les droits 755 au dossier du compagnon.');

    $cle = fn($v) => $v !== '' && !str_starts_with($v, 'COLLE_');
    $jeton = passerelle_jeton();
    $conso = function () use ($ajout) {
        $u = usage_lire(); $auj = $u[date('Y-m-d')] ?? null; $sem = array_slice($u, -7, null, true);
        $tot = fn($k) => array_sum(array_column($sem, $k));
        $lu = $tot('cache_lu'); $ent = $tot('entree') + $lu + $tot('cache_ecrit');
        $ajout('Consommation', true, ($auj ? $auj['questions'] . ' question(s) aujourd’hui' : 'aucune question aujourd’hui') . ' · 7 jours : ' . $tot('questions') . ' questions, '
            . number_format($ent / 1000, 0, ',', ' ') . ' k tokens lus (dont ' . ($ent ? round(100 * $lu / $ent) : 0) . ' % en cache), ' . number_format($tot('sortie') / 1000, 1, ',', ' ') . ' k écrits'
            . ($GLOBALS['QUOTA_JOUR'] > 0 ? ' · plafond ' . $GLOBALS['QUOTA_JOUR'] . '/jour' : ''));
        $u30 = array_slice($u, -30, null, true); $q30 = array_sum(array_column($u30, 'questions'));
        $c30 = array_sum(array_map('usage_cout', $u30)); $c7 = array_sum(array_map('usage_cout', $sem));
        $ajout('Coût de l’IA', true, 'aujourd’hui ' . usage_dollars($auj ? usage_cout($auj) : 0) . ' · 7 jours ' . usage_dollars($c7) . ' · 30 jours ' . usage_dollars($c30)
            . ($q30 ? ' · ' . usage_dollars($c30 / $q30, 4) . ' par question en moyenne, soit ≈ ' . usage_dollars($c30 / $q30 * 20 * 30) . ' par mois pour 20 questions par jour' : ''));
    };
    if (cle_ok($GLOBALS['ANTHROPIC_KEY']) && !str_starts_with($GLOBALS['ANTHROPIC_KEY'], 'sk-ant-api'))
        $ajout('Cerveau (Claude)', false, 'ce n’est pas une clé d’API',
            'Les clés d’API commencent par sk-ant-api03-. Sur Vercel, tu peux aussi laisser ANTHROPIC_KEY vide : la passerelle de Vercel s’en occupe. Un jeton d’abonnement ne marche pas ici.');
    elseif (cle_ok($GLOBALS['ANTHROPIC_KEY'])) {
        $t0 = microtime(true);
        [$c, $b] = http(API_CLAUDE, ['content-type: application/json', 'x-api-key: ' . $GLOBALS['ANTHROPIC_KEY'], 'anthropic-version: 2023-06-01'],
            json_encode(['model' => $GLOBALS['MODELE'], 'max_tokens' => 5, 'messages' => [['role' => 'user', 'content' => 'Dis ok']]]), 20);
        $msg = json_decode((string)$b, true)['error']['message'] ?? '';
        $conso();
        $ms = (int)round((microtime(true) - $t0) * 1000);
        $ajout('Cerveau (Claude)', $c === 200, $c === 200 ? 'répond en ' . $ms . ' ms (' . $GLOBALS['MODELE'] . ')' : "erreur $c $msg",
            $c === 401 ? 'Clé refusée : vérifie-la sur console.anthropic.com.' : ($c === 404 ? 'Nom de modèle inconnu : vérifie $MODELE.' : ($c === 400 && str_contains($msg, 'credit') ? 'Plus de crédit : recharge ton compte sur console.anthropic.com.' : ($c === 0 ? 'Le serveur n’arrive pas à joindre l’API (délai dépassé ou connexion sortante bloquée).' : 'Vérifie la clé, le modèle et le crédit sur console.anthropic.com.'))));
    } elseif ($jeton !== '') {
        // sans clé : passerelle de Vercel. Claude d'abord, sinon le modèle gratuit
        $essai = function ($secours) {
            [$url, $h, $corps] = cerveau_requete(['max_tokens' => 50, 'messages' => [['role' => 'user', 'content' => 'Réponds juste : ok']]], $secours);
            $t0 = microtime(true);
            [$c, $b] = http($url, $h, json_encode($corps), 25);
            return [$c, json_decode((string)$b, true)['error']['message'] ?? '', (int)round((microtime(true) - $t0) * 1000), $corps['model']];
        };
        [$c, $msg, $ms, $mod] = $essai(false);
        if ($c === 200) @unlink(sys_get_temp_dir() . '/compagnon_' . md5('passerelle_claude_ko'));   // Claude remarche : on oublie le refus
        if ($c === 200) { $conso(); $ajout('Cerveau (Claude, passerelle Vercel)', true, "répond en $ms ms ($mod) — sans clé à coller"); }
        else {
            if (passerelle_refus($c)) passerelle_claude_refuse(true);
            [$c2, $msg2, $ms2, $mod2] = $essai(true);
            $ajout('Cerveau (passerelle Vercel)', $c2 === 200,
                $c2 === 200 ? "Claude pas compris dans ton offre gratuite (erreur $c) → modèle gratuit $mod2, répond en $ms2 ms" : "erreur $c2 $msg2",
                str_contains($msg2, 'credit card') ? 'Vercel demande d’ajouter une carte bancaire dans l’onglet AI Gateway pour débloquer les crédits gratuits (vérification, rien n’est prélevé tant que tu n’achètes pas de crédits).'
                : ($c2 === 401 ? 'Jeton refusé : dans Vercel → ton projet → Settings → Security, vérifie que « OIDC Federation » est activé, puis redéploie.'
                    : 'Ouvre l’onglet « AI Gateway » de ton compte Vercel une fois (il peut demander de vérifier ton compte), puis redéploie.'));
        }
    } else $ajout('Cerveau (Claude)', false, 'aucune clé, et pas sur Vercel',
        'Le plus simple : mets le relais sur Vercel, il n’y a alors aucune clé à remplir. Sinon colle une clé d’API (sk-ant-api03-…) dans $ANTHROPIC_KEY.');
    if (groq_cle() !== '') {
        $t0 = microtime(true);
        $g = groq_cerveau('Tu es un test de connexion.', [['role' => 'user', 'content' => 'Réponds juste : ok']]);
        $ajout('Cerveau de secours (Groq)', (bool)$g, $g ? 'répond en ' . (int)round((microtime(true) - $t0) * 1000) . ' ms (' . $GLOBALS['MODELE_GROQ'] . ')' . (groq_prefere() ? ' — utilisé à la place de Claude' : ' — prend le relais si Claude ne répond pas') : 'ne répond pas',
            'Vérifie la clé GROQ_CERVEAU_KEY (ou GROQ_KEY) sur console.groq.com. Si le modèle a changé de nom, mets-en un autre dans MODELE_GROQ.');
    }
    if (!$cle($GLOBALS['PRIM_KEY'])) $ajout('Transports (PRIM)', false, 'clé non renseignée', 'Colle ton jeton dans $PRIM_KEY (prim.iledefrance-mobilites.fr → Mes jetons).');
    else {
        $qs = preg_replace('/%5B\d+%5D/', '%5B%5D', http_build_query(['q' => 'Châtelet', 'type' => ['stop_area'], 'count' => 1]));
        [$c] = http(NAV . 'places?' . $qs, ['Accept: application/json', 'apikey: ' . $GLOBALS['PRIM_KEY']]);
        $ajout('Transports (PRIM)', $c === 200, $c === 200 ? 'répond' : "erreur $c", $c === 401 || $c === 403 ? 'Jeton refusé : régénère-le sur PRIM et vérifie que l’API Navitia est bien abonnée.' : 'Vérifie ton jeton PRIM.');
    }
    if (!cle_ok($GLOBALS['AZURE_KEY']) && voix_sans_azure_dispo()) {
        $e = essai_voix_ecoute();
        $ajout('Voix (' . $e['moteur_voix'] . ')', $e['voix_ok'], $e['voix_ok'] ? 'phrase de ' . $e['voix_secondes'] . ' s fabriquée en ' . $e['voix_ms'] . ' ms — sans clé' : 'erreur ' . $e['voix_code'] . ' ' . $e['voix_erreur'],
            'Le premier appel télécharge la voix (≈ 60 Mo) : réessaie dans une minute. Vérifie aussi que CODE_APPAREIL est bien réglé sur Vercel.');
        if ($e['voix_ok']) $ajout('Écoute (' . $e['moteur_ecoute'] . ')', $e['ecoute_ok'], $e['ecoute_ok'] ? 'a entendu « ' . $e['entendu'] . ' » en ' . $e['ecoute_ms'] . ' ms' : 'erreur ' . $e['ecoute_code'] . ' ' . $e['ecoute_erreur'],
            'Le premier appel télécharge le modèle d’écoute (≈ 40 Mo) : réessaie dans une minute. Pour une écoute plus précise, mets une clé gratuite GROQ_KEY.');
    } else
    if (!$cle($GLOBALS['AZURE_KEY'])) $ajout('Voix réaliste', false, 'pas de clé Azure et pas sur Vercel (voix du téléphone utilisée)', 'Le plus simple : mets le relais sur Vercel (voix gratuite, rien à remplir). Sinon colle une clé Speech dans $AZURE_KEY.');
    else {
        [$c] = http("https://{$GLOBALS['AZURE_REGION']}.tts.speech.microsoft.com/cognitiveservices/v1",
            ['Ocp-Apim-Subscription-Key: ' . $GLOBALS['AZURE_KEY'], 'Content-Type: application/ssml+xml', 'X-Microsoft-OutputFormat: audio-16khz-32kbitrate-mono-mp3'],
            '<speak version="1.0" xml:lang="fr-FR"><voice name="' . $GLOBALS['VOIX'] . '">ok</voice></speak>', 15);
        $ajout('Voix réaliste (Azure)', $c === 200, $c === 200 ? 'répond (' . $GLOBALS['VOIX'] . ')' : "erreur $c",
            $c === 401 ? 'Clé refusée ou mauvaise région : la région doit être celle de ta ressource Speech.' : ($c === 400 ? 'Nom de voix inconnu : vérifie $VOIX.' : 'Vérifie la clé et la région Azure.'));
    }
    if ($GLOBALS['APPAREIL']) $ajout('Boîtier Komi', true, 'code accepté');
    if ($GLOBALS['PHRASE_SECRETE'] === 'protocole nexxus') $ajout('Phrase secrète', false, 'phrase par défaut', 'Change $PHRASE_SECRETE : celle par défaut est connue.');
    else $ajout('Phrase secrète', true, 'personnalisée');
    json_out(['tests' => $t]);
} // libère la session pour les appels en parallèle

// ---------------------------------------------------------------- transports (PRIM / Navitia)
function nav($path, $params) {
    global $PRIM_KEY;
    $qs = preg_replace('/%5B\d+%5D/', '%5B%5D', http_build_query($params));
    // Sur Vercel, le PHP a un vieil OpenSSL (1.0.2) que PRIM refuse (« protocol version ») :
    // on passe par la fonction Python du même projet, qui relaie avec le jeton PRIM_KEY.
    if (voix_locale_dispo() && !getenv('COMPAGNON_NAV'))
        [$code, $body] = voix_locale('prim', json_encode(['chemin' => $path . '?' . $qs]), 'application/json', 15);
    else
        [$code, $body] = http(NAV . $path . '?' . $qs, ['Accept: application/json', 'apikey: ' . trim((string)$PRIM_KEY)]);
    if ($code !== 200) $GLOBALS['NAV_ERREUR'] = "PRIM a répondu $code : " . ($code ? mb_substr(preg_replace('/\s+/', ' ', strip_tags((string)$body)), 0, 160) : ($GLOBALS['CURL_ERREUR'] ?? ''));
    return $code === 200 ? json_decode($body, true) : null;
}
function navdate($s) {
    $d = DateTime::createFromFormat('Ymd\THis', $s, new DateTimeZone('Europe/Paris'));
    return $d ? $d->format(DATE_ATOM) : null;
}
// Nom de station → arrêt Navitia. Plusieurs villes ont un « Hôtel de Ville », une « Gare »… : on demande 10 résultats
// et on préfère celui dont le nom colle le mieux, à Paris d'abord. Si rien n'est trouvé (mot mal entendu :
// « hôtel de bille »), on retente avec les confusions de son les plus courantes (b/v, p/b, d/t).
function nom_simple($t) {   // fonction pure
    $t = mb_strtolower(trim((string)$t));
    $t = strtr($t, ['é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','à'=>'a','â'=>'a','î'=>'i','ï'=>'i','ô'=>'o','ö'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','œ'=>'oe','-'=>' ','’'=>' ',"'"=>' ']);
    $t = preg_replace('/^(la |le |les |l )?(station |gare de |gare du |gare |metro |arret )/u', '', $t);
    return trim(preg_replace('/\s+/', ' ', $t));
}
function score_arret($demande, $nom, $ville) {   // fonction pure : plus c'est haut, mieux c'est
    $d = nom_simple($demande); $n = nom_simple(preg_replace('/\s*\(.*\)\s*$/', '', $nom));
    $s = 0;
    if ($n === $d) $s += 100; elseif (str_starts_with($n, $d) || str_starts_with($d, $n)) $s += 60; elseif (str_contains($n, $d)) $s += 40;
    similar_text($d, $n, $pc); $s += $pc / 4;
    if (preg_match('/paris/i', (string)$ville . ' ' . $nom)) $s += 30;
    return $s;
}
function arret($nom) {
    $nom = trim((string)$nom);
    if ($nom === '') return null;
    $cle = 'place2_' . nom_simple($nom);
    if ($c = cache_get($cle, 86400 * 7)) return json_decode($c, true);
    $essais = [$nom];
    foreach ([['b', 'v'], ['v', 'b'], ['p', 'b'], ['b', 'p'], ['t', 'd'], ['d', 't']] as [$x, $y])
        if (preg_match("/\b$x/iu", $nom)) $essais[] = preg_replace("/\b$x/iu", $y, $nom);
    foreach (array_unique($essais) as $q) {
        $j = nav('places', ['q' => $q, 'type' => ['stop_area'], 'count' => 10]);
        $meilleur = null; $ms = -1;
        foreach ($j['places'] ?? [] as $p) {
            if (($p['embedded_type'] ?? '') !== 'stop_area') continue;
            $sa = $p['stop_area'] ?? [];
            $villes = implode(' ', array_map(fn($a) => $a['name'] ?? '', $sa['administrative_regions'] ?? []));
            $sc = score_arret($q, $p['name'] ?? '', $villes);
            if ($sc > $ms) { $ms = $sc; $meilleur = ['id' => $p['id'], 'nom' => $sa['name'] ?? $p['name']]; }
        }
        if ($meilleur) { cache_set($cle, json_encode($meilleur, JSON_UNESCAPED_UNICODE)); return $meilleur; }
    }
    return null;
}
function trajet($de, $vers, $ligne = '') {
    $ligne = strtoupper(trim($ligne));
    $A = arret($de); $B = arret($vers);
    if (!$A) return ['erreur' => "Station introuvable : $de"];
    if (!$B) return ['erreur' => "Station introuvable : $vers"];
    $cle = "trajet_{$A['id']}_{$B['id']}_$ligne";
    if ($c = cache_get($cle, 30)) return json_decode($c, true);
    $params = ['from' => $A['id'], 'to' => $B['id'], 'datetime' => date('Ymd\THis'),
               'data_freshness' => 'realtime', 'count' => 4, 'min_nb_journeys' => 3];
    if ($ligne !== '') $params['max_nb_transfers'] = 0;
    $j = nav('journeys', $params);
    if (!$j) return ['erreur' => 'Le serveur des transports ne répond pas.'];
    $departs = []; $vus = [];
    foreach ($j['journeys'] ?? [] as $jr) {
        $pt = array_values(array_filter($jr['sections'] ?? [], fn($s) => ($s['type'] ?? '') === 'public_transport'));
        if (!$pt) continue;
        $di = $pt[0]['display_informations'] ?? [];
        if ($ligne !== '' && strtoupper($di['code'] ?? '') !== $ligne) continue;
        $dep = navdate($pt[0]['departure_date_time']);
        if (!$dep || isset($vus[$dep])) continue;
        $vus[$dep] = 1;
        $departs[] = [
            'mode' => $di['commercial_mode'] ?? '', 'code' => $di['code'] ?? '', 'direction' => $di['direction'] ?? '',
            'couleur' => preg_match('/^[0-9a-f]{6}$/i', $di['color'] ?? '') ? '#' . $di['color'] : '',
            'couleur_texte' => preg_match('/^[0-9a-f]{6}$/i', $di['text_color'] ?? '') ? '#' . $di['text_color'] : '',
            'depart' => $dep, 'arrivee' => navdate(end($pt)['arrival_date_time']),
            'minutes_avant_depart' => max(0, (int)round((strtotime($dep) - time()) / 60)),
            'correspondances' => count($pt) - 1,
            'etapes' => array_map(fn($s) => ($s['display_informations']['commercial_mode'] ?? '') . ' ' . ($s['display_informations']['code'] ?? '')
                                           . ' direction ' . ($s['display_informations']['direction'] ?? ''), $pt),
        ];
    }
    usort($departs, fn($x, $y) => strcmp($x['depart'], $y['depart']));
    $r = ['de' => $A['nom'], 'vers' => $B['nom'], 'departs' => array_slice($departs, 0, 3)];
    cache_set($cle, json_encode($r, JSON_UNESCAPED_UNICODE));
    return $r;
}

// prochains passages à une station (sans destination) : « quand passe le prochain métro à Châtelet ? »
// Regroupe par ligne et direction, garde les 2 prochains de chaque. $ligne et $direction filtrent si donnés.
function departs_arret($de, $ligne = '', $direction = '') {
    $A = arret($de);
    if (!$A) return ['erreur' => ($GLOBALS['NAV_ERREUR'] ?? '') ?: "Station introuvable : $de"];
    $ligne = strtoupper(trim((string)$ligne));
    $dir = mb_strtolower(trim((string)$direction));
    $cle = 'passages_' . $A['id'];
    $j = json_decode((string)cache_get($cle, 30), true);
    if (!$j) {
        $j = nav('stop_areas/' . rawurlencode($A['id']) . '/departures',
                 ['data_freshness' => 'realtime', 'count' => 40, 'duration' => 3600, 'depth' => 1]);
        if (!$j) return ['erreur' => 'Le serveur des transports ne répond pas (vérifie PRIM_KEY sur Vercel).'];
        cache_set($cle, json_encode($j, JSON_UNESCAPED_UNICODE));
    }
    $groupes = [];
    foreach ($j['departures'] ?? [] as $d) {
        $di = $d['display_informations'] ?? [];
        $code = (string)($di['code'] ?? '');
        $direction = (string)($di['direction'] ?? '');
        if ($ligne !== '' && strtoupper($code) !== $ligne) continue;
        if ($dir !== '' && mb_strpos(mb_strtolower($direction), $dir) === false) continue;
        $dep = navdate($d['stop_date_time']['departure_date_time'] ?? '');
        if (!$dep || strtotime($dep) < time() - 30) continue;
        $k = $code . '|' . $direction;
        if (count($groupes[$k] ?? []) >= 2) continue;
        $groupes[$k][] = [
            'mode' => $di['commercial_mode'] ?? '', 'code' => $code, 'direction' => $direction,
            'couleur' => preg_match('/^[0-9a-f]{6}$/i', $di['color'] ?? '') ? '#' . $di['color'] : '',
            'couleur_texte' => preg_match('/^[0-9a-f]{6}$/i', $di['text_color'] ?? '') ? '#' . $di['text_color'] : '',
            'depart' => $dep, 'minutes_avant_depart' => max(0, (int)round((strtotime($dep) - time()) / 60)),
            'temps_reel' => ($d['stop_date_time']['data_freshness'] ?? '') === 'realtime',
        ];
    }
    $departs = array_merge(...array_values($groupes ?: [[]]));
    usort($departs, fn($x, $y) => strcmp($x['depart'], $y['depart']));
    if (!$departs) return ['de' => $A['nom'], 'departs' => [], 'note' => 'aucun passage dans l\'heure (ou ligne/direction introuvable à cette station)'];
    return ['de' => $A['nom'], 'vers' => $direction !== '' ? $direction : 'toutes directions', 'departs' => array_slice($departs, 0, 6)];
}

// ---------------------------------------------------------------- météo (Open-Meteo, sans clé)
function meteo($ville, $jours = 1) {
    $jours = max(1, min(7, (int)$jours));
    [, $g] = http('https://geocoding-api.open-meteo.com/v1/search?count=1&language=fr&name=' . urlencode($ville));
    $p = json_decode($g, true)['results'][0] ?? null;
    if (!$p) return ['erreur' => "Ville introuvable : $ville"];
    [, $b] = http('https://api.open-meteo.com/v1/forecast?latitude=' . $p['latitude'] . '&longitude=' . $p['longitude']
        . '&current=temperature_2m,apparent_temperature,weather_code,wind_speed_10m,precipitation'
        . '&daily=weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max'
        . '&timezone=Europe%2FParis&forecast_days=' . $jours);
    $j = json_decode($b, true);
    if (!$j) return ['erreur' => 'Météo indisponible'];
    return ['ville' => $p['name'], 'actuel' => $j['current'], 'jours' => $j['daily'],
            'note' => 'weather_code WMO : 0 dégagé, 1-3 nuageux, 45-48 brouillard, 51-67 pluie, 71-77 neige, 80-82 averses, 95+ orage'];
}

// ---------------------------------------------------------------- images libres (Wikipédia / Wikimedia Commons)
function image_libre($q) {
    if ($c = cache_get('img_' . $q, 86400 * 3)) return json_decode($c, true);
    foreach (['fr', 'en'] as $lang) {
        [$code, $b] = http("https://$lang.wikipedia.org/w/api.php?" . http_build_query([
            'action' => 'query', 'format' => 'json', 'generator' => 'search', 'gsrsearch' => $q, 'gsrlimit' => 3,
            'prop' => 'pageimages|info', 'piprop' => 'thumbnail', 'pithumbsize' => 900, 'pilicense' => 'free', 'inprop' => 'url']));
        $pages = json_decode($b, true)['query']['pages'] ?? [];
        uasort($pages, fn($x, $y) => ($x['index'] ?? 9) <=> ($y['index'] ?? 9));
        foreach ($pages as $p) {
            if (!empty($p['thumbnail']['source'])) {
                $r = ['url' => $p['thumbnail']['source'], 'legende' => $p['title'], 'credit' => 'Wikipédia', 'page' => $p['fullurl'] ?? ''];
                cache_set('img_' . $q, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                return $r;
            }
        }
    }
    return null;
}

// ---------------------------------------------------------------- souvenirs
const GARDE = "<?php exit; ?>\n";

// ---------------------------------------------------------------- agenda : rappels et choses à faire
$AGENDA_FICHIER = DOSSIER_DONNEES . '/agenda.php';
function agenda_lire() {
    global $AGENDA_FICHIER;
    $d = is_file($AGENDA_FICHIER) ? json_decode(substr(file_get_contents($AGENDA_FICHIER), strlen(GARDE)), true) : null;
    return is_array($d) ? $d + ['rappels' => [], 'taches' => [], 'alarmes' => []] : ['rappels' => [], 'taches' => [], 'alarmes' => []];
}
function agenda_ecrire($d) {
    global $AGENDA_FICHIER;
    // garde les rappels faits seulement 2 jours
    $d['rappels'] = array_values(array_filter($d['rappels'], fn($r) => empty($r['fait']) || strtotime($r['quand']) > time() - 2 * 86400));
    usort($d['rappels'], fn($x, $y) => strcmp($x['quand'], $y['quand']));
    ecrire_donnees($AGENDA_FICHIER, GARDE . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}
function recurrents_prochains($d) {   // la prochaine fois de chaque rappel régulier (dans les 8 jours)
    $out = [];
    foreach ($d['recurrents'] ?? [] as $r)
        for ($k = 0; $k < 8; $k++) {
            $jour = strtotime("today +$k day");
            if (!in_array((int)date('w', $jour), $r['jours'], true)) continue;
            $ts = strtotime(date('Y-m-d', $jour) . ' ' . $r['heure']);
            if ($ts <= ($r['dernier'] ?? 0) || $ts < time() - 60) continue;
            $out[] = ['id' => 'rec:' . $r['id'] . ':' . $ts, 'quand' => date(DATE_ATOM, $ts), 'texte' => $r['texte']];
            break;
        }
    return $out;
}
function agenda_public() {
    $d = agenda_lire();
    return ['rappels' => array_merge(array_values(array_filter($d['rappels'], fn($r) => empty($r['fait']))), recurrents_prochains($d), anniversaires_rappels($d)),
            'taches' => array_values(array_filter($d['taches'], fn($t) => empty($t['fait']))),
            'alarmes' => array_values($d['alarmes'] ?? [])];
}
function agenda_affichage() {   // pour l'écran : les rappels-commandes (« >Montre… ») deviennent lisibles
    $p = agenda_public();
    foreach ($p['rappels'] as &$r) if (str_starts_with($r['texte'], '>')) $r['texte'] = str_contains($r['texte'], 'avant de partir') ? 'Liste avant de partir' : ltrim($r['texte'], '>');
    unset($r);
    return $p;
}
function habitude_serie($faits) {   // jours d'affilée jusqu'à aujourd'hui (ou hier si pas encore fait aujourd'hui)
    $n = 0; $t = in_array(date('Y-m-d'), $faits, true) ? time() : strtotime('yesterday');
    while (in_array(date('Y-m-d', $t), $faits, true)) { $n++; $t = strtotime('-1 day', $t); }
    return $n;
}
function nouvel_id() { return bin2hex(random_bytes(6)); }

if ($a === 'agenda') json_out(agenda_public());
// le téléphone partage sa position (page web, bouton « Partager ma position »)
if ($a === 'position') {
    $in = input_json();
    $lat = (float)($in['lat'] ?? 0); $lon = (float)($in['lon'] ?? 0);
    if (abs($lat) < 0.001 && abs($lon) < 0.001) json_out(['erreur' => 'position vide'], 400);
    ecrire_donnees($POSITION, GARDE . json_encode(['lat' => round($lat, 5), 'lon' => round($lon, 5), 'precision' => (int)($in['precision'] ?? 0), 't' => time()]));
    json_out(['ok' => true, 'adresse' => adresse_de($lat, $lon)]);
}
if ($a === 'oublier_position') { @unlink($POSITION); json_out(['ok' => true]); }

// une alarme « une seule fois » a sonné : on la retire
if ($a === 'alarme_faite') {
    $id = (string)(input_json()['id'] ?? '');
    $d = agenda_lire();
    $d['alarmes'] = array_values(array_filter($d['alarmes'], fn($x) => !($x['id'] === $id && empty($x['jours']))));
    agenda_ecrire($d); json_out(agenda_public());
}
if ($a === 'tache_cochee' && $APPAREIL) {   // case cochée sur l'écran rond
    $in = input_json(); $id = (string)($in['id'] ?? ''); $d = agenda_lire();
    if (str_starts_with($id, 'hab:')) {   // habitude du jour
        foreach ($d['habitudes'] ?? [] as $k => $h) if ('hab:' . $h['id'] === $id)
            $d['habitudes'][$k]['faits'] = !empty($in['fait']) ? array_values(array_unique(array_merge($h['faits'], [date('Y-m-d')]))) : array_values(array_diff($h['faits'], [date('Y-m-d')]));
        agenda_ecrire($d); json_out(['ok' => true]);
    }
    foreach ($d['taches'] as &$x) if ($x['id'] === $id) { if (!empty($in['fait'])) { $x['fait'] = true; $x['fait_t'] = time(); } else unset($x['fait'], $x['fait_t']); }
    unset($x);
    agenda_ecrire($d); json_out(['ok' => true]);
}
if ($a === 'spotify_commande' && $APPAREIL) {   // boutons de la télécommande sur l'écran rond : direct, sans passer par l'IA
    if ($SPOTIFY_ID === '') json_out(['erreur' => 'Spotify n’est pas réglé dans le relais.']);
    $c = (string)(input_json()['c'] ?? 'etat');
    $cmd = ['pause' => ['PUT', 'me/player/pause'], 'reprendre' => ['PUT', 'me/player/play'], 'suivant' => ['POST', 'me/player/next'], 'precedent' => ['POST', 'me/player/previous']];
    if (isset($cmd[$c])) {
        [$k, $j] = spotify_api($cmd[$c][0], $cmd[$c][1]);
        if ($k < 200 || $k >= 300) {   // message court pour l'écran rond
            $r = $j['error']['reason'] ?? '';
            json_out(['erreur' => $k === 0 ? 'Dis-moi « connecte Spotify »' : ($r === 'NO_ACTIVE_DEVICE' || $k === 404 ? 'Ouvre Spotify sur ton téléphone' : ($k === 403 ? 'Il faut Spotify Premium' : ($k === 401 ? 'Reconnecte Spotify' : "Spotify ne répond pas ($k)")))]);
        }
        usleep($c === 'suivant' || $c === 'precedent' ? 450000 : 150000);
    } elseif ($c === 'aimer') {
        [$k, $j] = spotify_api('GET', 'me/player/currently-playing');
        $id = $j['item']['id'] ?? '';
        if ($id !== '') spotify_api('PUT', 'me/tracks', null, ['ids' => $id]);
    } elseif ($c === 'volume_plus' || $c === 'volume_moins') {
        $e = spotify_etat();
        if (isset($e['volume'])) spotify_api('PUT', 'me/player/volume', null, ['volume_percent' => max(0, min(100, $e['volume'] + ($c === 'volume_plus' ? 10 : -10)))]);
    }
    $e = spotify_etat();
    if (isset($e['erreur'])) $e['erreur'] = str_contains($e['erreur'], 'pas encore connecté') ? 'Dis-moi « connecte Spotify »' : (str_contains($e['erreur'], 'Aucun appareil') ? 'Ouvre Spotify sur ton téléphone' : mb_substr($e['erreur'], 0, 60));
    json_out($e);
}
if ($a === 'revision_resultat' && $APPAREIL) {   // carte de révision : su ou à revoir
    $in = input_json(); $id = (string)($in['id'] ?? ''); $d = agenda_lire();
    foreach ($d['revision'] ?? [] as $k => $c) if ($c['id'] === $id) {
        $d['revision'][$k]['vues'] = ($c['vues'] ?? 0) + 1;
        $d['revision'][$k]['sues'] = ($c['sues'] ?? 0) + (!empty($in['su']) ? 1 : 0);
        $d['revision'][$k]['serie'] = !empty($in['su']) ? ($c['serie'] ?? 0) + 1 : 0;
        $d['revision'][$k]['vu_t'] = time();
    }
    agenda_ecrire($d); json_out(['ok' => true]);
}
if ($a === 'rappel_fait' || $a === 'tache_faite') {
    $id = (string)(input_json()['id'] ?? '');
    if (str_starts_with($id, 'anniv:')) {   // rappel d'anniversaire : noté pour ne pas revenir
        $d = agenda_lire(); $d['anniv_faits'] = array_slice(array_values(array_unique(array_merge($d['anniv_faits'] ?? [], [$id]))), -40);
        agenda_ecrire($d); json_out(agenda_public());
    }
    if (preg_match('/^rec:([a-f0-9]+):(\d+)$/', $id, $mm)) {   // rappel régulier : on note la fois faite
        $d = agenda_lire();
        foreach ($d['recurrents'] ?? [] as $k => $r) if ($r['id'] === $mm[1]) $d['recurrents'][$k]['dernier'] = (int)$mm[2];
        agenda_ecrire($d); json_out(agenda_public());
    }
    $d = agenda_lire(); $cle = $a === 'rappel_fait' ? 'rappels' : 'taches';
    foreach ($d[$cle] as &$x) if ($x['id'] === $id) $x['fait'] = true;
    unset($x);
    if ($cle === 'taches') $d['taches'] = array_values(array_filter($d['taches'], fn($t) => empty($t['fait'])));
    agenda_ecrire($d); json_out(agenda_public());
}

// ---------------------------------------------------------------- radios (annuaire libre radio-browser.info)
function radio_serveurs() {
    if ($c = cache_get('radio_serveurs', 86400)) return json_decode($c, true);
    $l = [];
    foreach (gethostbynamel('all.api.radio-browser.info') ?: [] as $ip) { $h = @gethostbyaddr($ip); if ($h && $h !== $ip) $l[] = 'https://' . $h; }
    $l = array_values(array_unique($l)) ?: ['https://de1.api.radio-browser.info', 'https://fi1.api.radio-browser.info'];
    cache_set('radio_serveurs', json_encode($l));
    return $l;
}
function radio_chercher($q) {
    $q = trim(mb_substr($q, 0, 60));
    if ($q === '') return null;
    if ($c = cache_get('radio_' . mb_strtolower($q), 86400)) return json_decode($c, true);
    $serveurs = radio_serveurs(); shuffle($serveurs);
    foreach (array_slice($serveurs, 0, 3) as $srv) {
        foreach (['name', 'tag'] as $champ) {
            [$code, $b] = http("$srv/json/stations/search?" . http_build_query([$champ => $q, 'order' => 'votes', 'reverse' => 'true', 'hidebroken' => 'true', 'limit' => 15]), [], null, 8);
            if ($code !== 200) continue 2;
            foreach (json_decode($b, true) ?: [] as $st) {
                $u = $st['url_resolved'] ?? '';
                if (str_starts_with($u, 'https://')) {   // la page est en https : un flux http serait bloqué
                    $r = ['nom' => trim($st['name'] ?? $q), 'url' => $u, 'tags' => mb_substr($st['tags'] ?? '', 0, 80), 'uuid' => $st['stationuuid'] ?? ''];
                    cache_set('radio_' . mb_strtolower($q), json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    if ($r['uuid']) @http("$srv/json/url/" . rawurlencode($r['uuid']), [], null, 3);   // demandé par l'annuaire
                    return $r;
                }
            }
        }
    }
    return null;
}
function souvenirs_lire() { global $SOUVENIRS; return is_file($SOUVENIRS) ? (json_decode(substr(file_get_contents($SOUVENIRS), strlen(GARDE)), true) ?: []) : []; }
function souvenirs_ecrire($l) { global $SOUVENIRS; ecrire_donnees($SOUVENIRS, GARDE . json_encode(array_values($l), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); }

// ---------------------------------------------------------------- le cerveau
$OUTILS = [
    ['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 4,
     'user_location' => ['type' => 'approximate', 'city' => 'Paris', 'region' => 'Île-de-France', 'country' => 'FR', 'timezone' => 'Europe/Paris']],
    ['name' => 'afficher_fiche',
     'description' => "Affiche une fiche visuelle à l'écran à côté de ton visage pendant que tu parles : titre, image, points clés. "
                    . "Utilise-la pour toute demande d'information, de recherche, d'explication, d'actualité, de personnalité, de lieu, "
                    . "d'objet ou de comparaison. Pas pour la discussion courante ni les horaires de transport.",
     'input_schema' => ['type' => 'object', 'properties' => [
         'titre' => ['type' => 'string', 'description' => 'Titre court'],
         'sous_titre' => ['type' => 'string', 'description' => 'Une ligne de contexte (date, catégorie, lieu…)'],
         'resume' => ['type' => 'string', 'description' => 'Deux à trois phrases qui résument l’essentiel, à lire à l’écran'],
         'points' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
             'label' => ['type' => 'string', 'description' => 'Étiquette courte : Date, Taille, Population, Score…'],
             'valeur' => ['type' => 'string']], 'required' => ['label', 'valeur']],
             'description' => '3 à 6 chiffres ou faits clés'],
         'images' => ['type' => 'array', 'items' => ['type' => 'string'],
             'description' => '1 à 3 recherches d’image (nom propre précis, en français ou en anglais) : on cherche des images libres sur Wikipédia'],
     ], 'required' => ['titre', 'resume', 'points']]],
    ['name' => 'prochains_departs',
     'description' => "Prochains départs en temps réel des transports d'Île-de-France (métro, RER, bus, tram, Transilien) entre deux stations. "
                    . "À utiliser pour « dans combien de temps passe… », « prochain métro… », « comment aller de A à B ». "
                    . "Si l'utilisateur ne donne qu'une direction (terminus), utilise ce terminus comme destination.",
     'input_schema' => ['type' => 'object', 'properties' => [
         'de' => ['type' => 'string', 'description' => 'Station de départ, nom complet avec accents (ex : Hôtel de Ville)'],
         'vers' => ['type' => 'string', 'description' => 'Station d’arrivée ou direction/terminus si donné ; VIDE si on demande juste le prochain passage à une station'],
         'ligne' => ['type' => 'string', 'description' => 'Code de ligne si précisé : 1, 14, A, B, T3a, 72… Vide sinon.'],
     ], 'required' => ['de']]],
    ['name' => 'regler_appareil',
     'description' => "Règle ta propre luminosité d'écran ou ton volume. « baisse la luminosité », « plus fort », « mets le son à 30 », "
                    . "« moins fort », « écran au maximum ». valeur = nombre de 0 à 100, ou « plus » / « moins » pour ajuster un peu.",
     'input_schema' => ['type' => 'object', 'properties' => [
         'quoi' => ['type' => 'string', 'enum' => ['luminosite', 'volume']],
         'valeur' => ['type' => 'string', 'description' => '0 à 100, ou plus / moins']], 'required' => ['quoi', 'valeur']]],
    ['name' => 'meteo', 'description' => "Météo actuelle et prévisions jusqu'à 7 jours pour une ville.",
     'input_schema' => ['type' => 'object', 'properties' => [
         'ville' => ['type' => 'string'], 'jours' => ['type' => 'integer', 'description' => '1 à 7']], 'required' => ['ville']]],
    ['name' => 'minuteur',
     'description' => "Lance un minuteur ou une alarme sur l'appareil, qui sonne à la fin. Pour « mets un minuteur de 10 minutes », "
                    . "« réveille-moi dans 20 minutes » ou « alarme à 7 h » (calcule toi-même le nombre de secondes depuis maintenant).",
     'input_schema' => ['type' => 'object', 'properties' => [
         'secondes' => ['type' => 'integer', 'description' => 'Durée en secondes, au moins 1'],
         'nom' => ['type' => 'string', 'description' => 'Nom court : Pâtes, Réveil, Pause…']], 'required' => ['secondes']]],
    ['name' => 'annuler_minuteurs', 'description' => 'Annule tous les minuteurs en cours.',
     'input_schema' => ['type' => 'object', 'properties' => new stdClass()]],
    ['name' => 'ajouter_rappel',
     'description' => "Programme un rappel à une date et heure précises (« rappelle-moi demain à 8 h d'appeler Jules »). "
                    . "Calcule toi-même la date à partir d'aujourd'hui. Pour une simple durée (« dans 10 minutes »), utilise plutôt minuteur.",
     'input_schema' => ['type' => 'object', 'properties' => [
         'quand' => ['type' => 'string', 'description' => 'Date et heure de Paris au format AAAA-MM-JJTHH:MM'],
         'texte' => ['type' => 'string', 'description' => 'Ce qu’il faut rappeler, court']], 'required' => ['quand', 'texte']]],
    ['name' => 'supprimer_rappel', 'description' => "Supprime les rappels dont le texte contient ces mots.",
     'input_schema' => ['type' => 'object', 'properties' => ['texte' => ['type' => 'string']], 'required' => ['texte']]],
    ['name' => 'ajouter_tache', 'description' => "Ajoute une chose à faire à la liste (sans heure précise).",
     'input_schema' => ['type' => 'object', 'properties' => ['texte' => ['type' => 'string']], 'required' => ['texte']]],
    ['name' => 'terminer_tache', 'description' => "Coche (retire) les choses à faire dont le texte contient ces mots.",
     'input_schema' => ['type' => 'object', 'properties' => ['texte' => ['type' => 'string']], 'required' => ['texte']]],
    ['name' => 'voir_agenda', 'description' => "Affiche à l'écran et renvoie les rappels à venir et la liste des choses à faire.",
     'input_schema' => ['type' => 'object', 'properties' => new stdClass()]],
    ['name' => 'jouer_radio',
     'description' => "Lance une radio en ligne sur l'appareil. « mets FIP », « mets du jazz », « une radio de rap ». "
                    . "recherche = nom de la radio ou genre (en anglais pour un genre : jazz, rock, lofi, hip hop, classical, chill). "
                    . "recherche = 'favorite' pour « mets ma radio » / « ma radio préférée », 'derniere' pour « remets la radio ». "
                    . "arret_minutes : pour « mets du jazz pendant 30 minutes » ou « pour m'endormir » (30 par défaut dans ce cas) ; la musique baisse doucement puis s'arrête.",
     'input_schema' => ['type' => 'object', 'properties' => ['recherche' => ['type' => 'string'], 'arret_minutes' => ['type' => 'integer']], 'required' => ['recherche']]],
    ['name' => 'arreter_musique', 'description' => "Arrête la musique. dans_minutes > 0 : minuterie de sommeil (« arrête la radio dans 20 minutes ») ; la musique baisse doucement puis s'arrête.",
     'input_schema' => ['type' => 'object', 'properties' => ['dans_minutes' => ['type' => 'integer']]]],
    ['name' => 'radios_favorites',
     'description' => "Gère les radios préférées. action = 'ajouter' (« garde cette radio en favori » : la radio qui joue ou celle de recherche), 'retirer', 'liste'.",
     'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'retirer', 'liste']], 'recherche' => ['type' => 'string']], 'required' => ['action']]],
    ['name' => 'afficher_infos',
     'description' => "Affiche les infos du jour à l'écran sous forme de liste numérotée, dans l'ordre où tu les lis. "
                    . "Pour « quoi de neuf ? », « les infos », « les actus du jour », « l'actu sport / tech / foot ». Cherche d'abord avec web_search.",
     'input_schema' => ['type' => 'object', 'properties' => [
         'titre' => ['type' => 'string', 'description' => 'Ex : « Les infos du jour », « L’actu foot »'],
         'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
             'categorie' => ['type' => 'string', 'description' => 'Monde, France, Sport, Tech, Culture, Science…'],
             'titre' => ['type' => 'string'], 'resume' => ['type' => 'string', 'description' => 'Deux phrases max'],
             'source' => ['type' => 'string', 'description' => 'Nom du média'],
             'image' => ['type' => 'string', 'description' => "Facultatif : recherche d'image Wikipédia pour illustrer (nom propre précis : personne, lieu, équipe, objet)"]], 'required' => ['titre', 'resume']],
             'description' => '3 à 6 infos, dans l’ordre de lecture']], 'required' => ['items']]],
    ['name' => 'afficher_jeu',
     'description' => "Affiche l'état d'un mini-jeu à l'écran (quiz, pendu, devinette, calcul mental, capitales…). Appelle-le à CHAQUE tour de jeu. "
                    . "Pour un quiz, donne 2 à 4 choix : l'utilisateur pourra toucher sa réponse. Pour le pendu, texte = le mot avec des _ (ex : « _ A _ _ E »).",
     'input_schema' => ['type' => 'object', 'properties' => [
         'jeu' => ['type' => 'string', 'description' => 'quiz, pendu, devinette, calcul, autre'],
         'titre' => ['type' => 'string'],
         'texte' => ['type' => 'string', 'description' => 'La question en cours, ou le mot du pendu avec des _'],
         'choix' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Réponses possibles, sans lettre devant'],
         'score' => ['type' => 'string', 'description' => 'Ex : « 3 / 5 » ou « Vies : 4 »'],
         'info' => ['type' => 'string', 'description' => 'Ligne courte : lettres déjà jouées, indice, résultat de la question précédente…'],
         'secret' => ['type' => 'string', 'description' => 'Ce que tu dois retenir sans le montrer : le mot du pendu, la bonne réponse, la réponse de la devinette'],
         'fini' => ['type' => 'boolean', 'description' => 'true quand la partie est terminée'],
     ], 'required' => ['jeu', 'titre', 'texte']]],
    ['name' => 'retenir',
     'description' => "Garde en mémoire un fait durable sur l'utilisateur (un proche, sa gare habituelle, ses goûts, un projet). "
                    . "Quand il te le demande ou quand il dit quelque chose d'utile pour plus tard. Une phrase courte.",
     'input_schema' => ['type' => 'object', 'properties' => ['fait' => ['type' => 'string']], 'required' => ['fait']]],
    ['name' => 'oublier', 'description' => "Supprime les souvenirs qui contiennent ce texte, quand l'utilisateur demande d'oublier quelque chose.",
     'input_schema' => ['type' => 'object', 'properties' => ['texte' => ['type' => 'string']], 'required' => ['texte']]],
];

$METEO = null; $ITINERAIRE = null; $IDEES = []; $RECETTE = null; $DECOMPTE = null;
$MONTRER_TACHES = false; $QR = null; $LIGNES = null; $BARRES = null; $CHECKLIST = null; $HABITUDES = false; $PENDU = null; $BOUSSOLE = null; $DEBIT = 0; $EDT = null; $TRAD = null; $LANGUE = ''; $HASARD = null; $REVISION = null;

// ---------------------------------------------------------------- cartes et repères (OpenStreetMap + fond sombre CARTO)
function reperes_lire() { global $REPERES; return is_file($REPERES) ? (json_decode(substr(file_get_contents($REPERES), strlen(GARDE)), true) ?: []) : []; }
function reperes_ecrire($l) { global $REPERES; ecrire_donnees($REPERES, GARDE . json_encode(array_values($l), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); }
// anniversaires : la veille à 18 h (avec des idées de cadeau) et le jour même à 9 h, tout seuls
function anniversaires_rappels($d) {
    $out = []; $faits = $d['anniv_faits'] ?? [];
    foreach (anniversaires_proches($d['anniversaires'] ?? [], 1) as $a) {
        $age = $a['age'] ? ' (' . $a['age'] . ' ans)' : '';
        $jour = strtotime('today +' . $a['dans_jours'] . ' day');
        $l = [[$jour - 6 * 3600, '>Rappelle-moi que demain c\'est l\'anniversaire de ' . $a['nom'] . $age . ', et propose 3 idées de cadeau courtes.'],
              [$jour + 9 * 3600, 'C\'est l\'anniversaire de ' . $a['nom'] . $age . ' aujourd\'hui ! Pense à lui souhaiter.']];
        foreach ($l as [$ts, $texte]) {
            $id = 'anniv:' . substr(md5($a['nom']), 0, 8) . ':' . $ts;
            if ($ts < time() - 3600 || in_array($id, $faits, true)) continue;
            $out[] = ['id' => $id, 'quand' => date(DATE_ATOM, $ts), 'texte' => $texte];
        }
    }
    return $out;
}
// anniversaires triés par date à venir
function anniversaires_proches($l, $dansJours) {
    $r = []; $auj = strtotime('today');
    foreach ($l as $a) {
        $t = mktime(0, 0, 0, $a['mois'], $a['jour'], (int)date('Y'));
        if ($t < $auj) $t = mktime(0, 0, 0, $a['mois'], $a['jour'], (int)date('Y') + 1);
        $j = (int)round(($t - $auj) / 86400);
        if ($j > $dansJours) continue;
        $r[] = ['nom' => $a['nom'], 'dans_jours' => $j, 'quand' => $j === 0 ? "aujourd'hui" : ($j === 1 ? 'demain' : date('d/m', $t) . " (J-$j)"),
                'age' => $a['annee'] ? (int)date('Y', $t) - $a['annee'] : 0];
    }
    usort($r, fn($x, $y) => $x['dans_jours'] <=> $y['dans_jours']);
    return $r;
}

// position partagée depuis le téléphone (page web) : valable 45 minutes
function position_lire() {
    global $POSITION;
    $p = is_file($POSITION) ? json_decode(substr(file_get_contents($POSITION), strlen(GARDE)), true) : null;
    return ($p && time() - ($p['t'] ?? 0) < 2700) ? $p : null;
}
function distance_m($la1, $lo1, $la2, $lo2) {
    $r = M_PI / 180; $a = sin(($la2 - $la1) * $r / 2) ** 2 + cos($la1 * $r) * cos($la2 * $r) * sin(($lo2 - $lo1) * $r / 2) ** 2;
    return 12742000 * asin(min(1, sqrt($a)));
}
function est_ici($q) { return (bool)preg_match('/^(ici|ma position|o[uù] je suis|l[aà] o[uù] je suis|moi|position actuelle)$/u', mb_strtolower(trim((string)$q))); }
function adresse_de($lat, $lon) {
    $cle = 'rev_' . round($lat, 4) . '_' . round($lon, 4);
    if ($c = cache_get($cle, 86400)) return $c;
    [$code, $b] = http('https://nominatim.openstreetmap.org/reverse?' . http_build_query(['format' => 'jsonv2', 'lat' => $lat, 'lon' => $lon, 'zoom' => 18, 'accept-language' => 'fr']), [], null, 10);
    $a = $code === 200 ? (string)(json_decode($b, true)['display_name'] ?? '') : '';
    if ($a !== '') cache_set($cle, $a);
    return $a;
}
function geocoder($q) {
    $q = trim(mb_substr($q, 0, 120));
    if ($q === '') return null;
    if (est_ici($q)) {
        $p = position_lire();
        if (!$p) return null;
        $adr = adresse_de($p['lat'], $p['lon']);
        return ['lat' => $p['lat'], 'lon' => $p['lon'], 'nom' => 'Ta position', 'adresse' => $adr !== '' ? $adr : 'ta position'];
    }
    if ($c = cache_get('geo_' . mb_strtolower($q), 86400 * 30)) return json_decode($c, true);
    [$code, $b] = http('https://nominatim.openstreetmap.org/search?' . http_build_query(['format' => 'jsonv2', 'limit' => 1, 'accept-language' => 'fr', 'q' => $q]), ['Accept: application/json'], null, 12);
    $p = $code === 200 ? (json_decode($b, true)[0] ?? null) : null;
    if (!$p) return null;
    $r = ['lat' => (float)$p['lat'], 'lon' => (float)$p['lon'], 'nom' => mb_substr(explode(',', $p['display_name'])[0], 0, 60), 'adresse' => mb_substr($p['display_name'], 0, 160)];
    cache_set('geo_' . mb_strtolower($q), json_encode($r, JSON_UNESCAPED_UNICODE));
    return $r;
}
// itinéraire à pied, à vélo ou en voiture (serveurs OSRM de la FOSSGIS, données OpenStreetMap)
function consigne($st) {
    $m = $st['maneuver'] ?? []; $t = $m['type'] ?? ''; $mod = $m['modifier'] ?? ''; $nom = trim((string)($st['name'] ?? ''));
    $dir = ['left' => 'à gauche', 'right' => 'à droite', 'slight left' => 'légèrement à gauche', 'slight right' => 'légèrement à droite',
            'sharp left' => 'franchement à gauche', 'sharp right' => 'franchement à droite', 'straight' => 'tout droit', 'uturn' => 'demi-tour'][$mod] ?? '';
    $sur = $nom !== '' ? " sur $nom" : '';
    $dist = (int)round($st['distance'] ?? 0);
    $d = $dist >= 1000 ? str_replace('.', ',', (string)round($dist / 1000, 1)) . ' km' : (round($dist / 10) * 10) . ' m';
    switch ($t) {
        case 'depart': $txt = "Pars" . ($nom !== '' ? " par $nom" : ''); break;
        case 'arrive': return "Tu es arrivé !";
        case 'roundabout': case 'rotary': $txt = "Au rond-point, prends la " . (($m['exit'] ?? 1) == 1 ? '1re' : ($m['exit'] ?? 1) . 'e') . " sortie$sur"; break;
        case 'turn': case 'end of road': case 'fork': case 'on ramp': case 'off ramp': $txt = $mod === 'straight' ? "Continue tout droit$sur" : "Tourne $dir$sur"; break;
        default: $txt = ($mod === '' || $mod === 'straight') ? "Continue$sur" : "Continue $dir$sur";
    }
    return $txt . ($dist >= 20 ? " ($d)" : '');
}
function itineraire($de, $vers, $mode) {
    $A = geocoder($de); $B = geocoder($vers);
    if (!$A) return ['erreur' => "Lieu de départ introuvable : $de"];
    if (!$B) return ['erreur' => "Destination introuvable : $vers"];
    $profil = ['pied' => 'routed-foot', 'velo' => 'routed-bike', 'voiture' => 'routed-car'][$mode] ?? 'routed-foot';
    $url = "https://routing.openstreetmap.de/$profil/route/v1/driving/{$A['lon']},{$A['lat']};{$B['lon']},{$B['lat']}?overview=full&geometries=geojson&steps=true";
    $cle = 'route_' . md5($url);
    $j = ($c = cache_get($cle, 3600)) ? json_decode($c, true) : null;
    if (!$j) {
        [$code, $b] = http($url, ['Accept: application/json'], null, 20);
        $j = $code === 200 ? json_decode($b, true) : null;
        if (!$j || ($j['code'] ?? '') !== 'Ok') return ['erreur' => "Je n'ai pas trouvé d'itinéraire."];
        cache_set($cle, $b);
    }
    $r = $j['routes'][0];
    $ligne = $r['geometry']['coordinates'] ?? [];
    $pas = max(1, (int)ceil(count($ligne) / 300));
    $ligne = array_values(array_filter($ligne, fn($i) => $i % $pas === 0, ARRAY_FILTER_USE_KEY));
    $ligne[] = end($r['geometry']['coordinates']);
    $etapes = [];
    foreach ($r['legs'][0]['steps'] ?? [] as $st) $etapes[] = consigne($st);
    $etapes = array_values(array_unique($etapes));
    $min = (int)round($r['duration'] / 60);
    if ($mode === 'pied') $min = (int)round($r['distance'] / 1000 / 4.8 * 60);   // 4,8 km/h
    if ($mode === 'velo') $min = (int)round($r['distance'] / 1000 / 15 * 60);    // 15 km/h
    return ['de' => $A, 'vers' => $B, 'mode' => $mode, 'minutes' => $min, 'metres' => (int)round($r['distance']),
            'ligne' => array_map(fn($p) => [round($p[1], 5), round($p[0], 5)], $ligne), 'etapes' => array_slice($etapes, 0, 14)];
}
function duree_texte($min) { return $min >= 60 ? intdiv($min, 60) . ' h ' . str_pad((string)($min % 60), 2, '0', STR_PAD_LEFT) : "$min min"; }
function distance_texte($m) { return $m >= 1000 ? str_replace('.', ',', (string)round($m / 1000, 1)) . ' km' : (round($m / 10) * 10) . ' m'; }

// prépare une carte (points + zoom) et renvoie son identifiant ; l'image est fabriquée par ?a=plan
function plan_preparer($points, $zoom = 0, $ligne = null) {
    $d = ['points' => array_values($points), 'zoom' => (int)$zoom];
    if ($ligne) $d['ligne'] = $ligne;
    $id = substr(md5(json_encode($d)), 0, 16);
    cache_set('plan_' . $id, json_encode($d, JSON_UNESCAPED_UNICODE));
    return $id;
}
function px_monde($lat, $lon, $z) {
    $n = 256 * (2 ** $z);
    $lat = max(-85, min(85, $lat));
    $x = ($lon + 180) / 360 * $n;
    $y = (1 - log(tan(deg2rad($lat)) + 1 / cos(deg2rad($lat))) / M_PI) / 2 * $n;
    return [$x, $y];
}
function plan_zoom_auto($points, $lw = 340, $lh = 340) {
    if (count($points) < 2) return 17;
    for ($z = 18; $z >= 2; $z--) {
        $xs = []; $ys = [];
        foreach ($points as $p) { [$x, $y] = px_monde($p['lat'], $p['lon'], $z); $xs[] = $x; $ys[] = $y; }
        if (max($xs) - min($xs) <= $lw && max($ys) - min($ys) <= $lh) return $z;
    }
    return 2;
}
function plan_image($d, $zoomForce = 0, $petit = false) {
    $pts = $d['points'];
    $cadre = $pts;
    foreach ($d['ligne'] ?? [] as $q) $cadre[] = ['lat' => $q[0], 'lon' => $q[1]];
    $z = $zoomForce ?: ($d['zoom'] ?: ($petit ? plan_zoom_auto($cadre, 256, 140) : plan_zoom_auto($cadre)));
    $z = max(2, min(19, $z));
    $xs = []; $ys = [];
    foreach ($pts as $p) { [$x, $y] = px_monde($p['lat'], $p['lon'], $z); $xs[] = $x; $ys[] = $y; }
    $bx = $xs; $by = $ys;
    foreach ($d['ligne'] ?? [] as $q) { [$x, $y] = px_monde($q[0], $q[1], $z); $bx[] = $x; $by[] = $y; }
    $cx = (min($bx) + max($bx)) / 2; $cy = (min($by) + max($by)) / 2;
    $x0 = (int)floor($cx - 233); $y0 = (int)floor($cy - 233);
    $im = imagecreatetruecolor(466, 466);
    imagefill($im, 0, 0, imagecolorallocate($im, 14, 16, 20));
    $max = 2 ** $z;
    for ($tx = intdiv($x0, 256) - ($x0 < 0 ? 1 : 0); $tx * 256 < $x0 + 466; $tx++)
        for ($ty = intdiv($y0, 256) - ($y0 < 0 ? 1 : 0); $ty * 256 < $y0 + 466; $ty++) {
            if ($ty < 0 || $ty >= $max) continue;
            $txm = (($tx % $max) + $max) % $max;
            $cle = "tuile_{$z}_{$txm}_{$ty}";
            $png = cache_get($cle, 86400 * 30);
            if (!$png) {
                [$c, $png] = http(TUILES . "$z/$txm/$ty.png", [], null, 10);
                if ($c !== 200) continue;
                cache_set($cle, $png);
            }
            $t = @imagecreatefromstring($png);
            if ($t) { imagecopy($im, $t, $tx * 256 - $x0, $ty * 256 - $y0, 0, 0, 256, 256); }
        }
    imagealphablending($im, true);
    // trajet : halo puis trait lumineux
    if (!empty($d['ligne'])) {
        $l = array_map(function ($q) use ($z, $x0, $y0) { [$x, $y] = px_monde($q[0], $q[1], $z); return [(int)round($x - $x0), (int)round($y - $y0)]; }, $d['ligne']);
        foreach ([[14, imagecolorallocatealpha($im, 53, 224, 255, 100)], [7, imagecolorallocate($im, 53, 224, 255)], [2, imagecolorallocate($im, 210, 250, 255)]] as [$ep, $coul]) {
            imagesetthickness($im, $ep);
            for ($i = 1; $i < count($l); $i++) imageline($im, $l[$i - 1][0], $l[$i - 1][1], $l[$i][0], $l[$i][1], $coul);
        }
        imagesetthickness($im, 1);
        [$sx, $sy] = $l[0];
        imagefilledellipse($im, $sx, $sy, 18, 18, imagecolorallocate($im, 255, 255, 255));
        imagefilledellipse($im, $sx, $sy, 12, 12, imagecolorallocate($im, 74, 222, 128));
    }
    // repères : halo + point (le boîtier anime celui du centre quand il est seul)
    if (count($pts) > 1 || !empty($d['ligne'])) foreach ($pts as $i => $p) {
        $x = $xs[$i] - $x0; $y = $ys[$i] - $y0;
        imagefilledellipse($im, (int)$x, (int)$y, 34, 34, imagecolorallocatealpha($im, 53, 224, 255, 90));
        imagefilledellipse($im, (int)$x, (int)$y, 16, 16, imagecolorallocate($im, 255, 255, 255));
        imagefilledellipse($im, (int)$x, (int)$y, 11, 11, imagecolorallocate($im, 53, 224, 255));
        if (($p['nom'] ?? '') !== '') {
            $t = mb_strimwidth(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $p['nom']) ?: '', 0, 22, '.');
            $lx = $x > 300 ? (int)$x - 12 - 7 * strlen($t) : (int)$x + 10;   // étiquette côté intérieur du cercle
            imagestring($im, 3, $lx + 1, (int)$y - 20, $t, imagecolorallocate($im, 0, 0, 0));
            imagestring($im, 3, $lx, (int)$y - 21, $t, imagecolorallocate($im, 235, 240, 245));
        }
    }
    imagestring($im, 1, 168, 446, '(c) OpenStreetMap (c) CARTO', imagecolorallocate($im, 120, 128, 140));
    if ($petit) {  // aperçu pour une fiche : 280 x 168
        $p = imagecreatetruecolor(280, 168);
        imagecopy($p, $im, 0, 0, 93, 149, 280, 168);
        imagestring($p, 1, 150, 158, '(c) OSM (c) CARTO', imagecolorallocate($p, 120, 128, 140));
        $im = $p;
    }
    imageinterlace($im, false);
    ob_start(); imagejpeg($im, null, 84); return ob_get_clean();
}
$FICHE = null; $ACTIONS = []; $TABLEAU = null; $AGENDA_MAJ = false; $AGENDA_AFFICHE = false; $JEU = null; $INFOS = null;
function executer($nom, $in) {
    global $FICHE, $ACTIONS, $TABLEAU, $AGENDA_MAJ, $AGENDA_AFFICHE, $JEU, $INFOS;
    switch ($nom) {
        case 'minuteur':
            $sec = max(1, min(86400, (int)($in['secondes'] ?? 0)));
            $ACTIONS[] = ['type' => 'minuteur', 'secondes' => $sec, 'nom' => mb_substr(trim($in['nom'] ?? 'Minuteur') ?: 'Minuteur', 0, 30)];
            return ['ok' => true, 'sonnera_a' => date('H:i:s', time() + $sec)];
        case 'annuler_minuteurs': $ACTIONS[] = ['type' => 'annuler_minuteurs']; return ['ok' => true];
        case 'ajouter_rappel':
            $q = DateTime::createFromFormat('Y-m-d\TH:i', substr(trim($in['quand'] ?? ''), 0, 16), new DateTimeZone('Europe/Paris'));
            if (!$q) return ['erreur' => 'date illisible, format attendu AAAA-MM-JJTHH:MM'];
            if ($q->getTimestamp() < time() - 60) return ['erreur' => 'cette heure est déjà passée'];
            $d = agenda_lire();
            $d['rappels'][] = ['id' => nouvel_id(), 'quand' => $q->format(DATE_ATOM), 'texte' => mb_substr(trim($in['texte'] ?? 'Rappel'), 0, 120)];
            agenda_ecrire($d); $AGENDA_MAJ = true;
            return ['ok' => true, 'quand' => $q->format('d/m/Y à H:i')];
        case 'supprimer_rappel':
            $t = mb_strtolower(trim($in['texte'] ?? '')); $d = agenda_lire(); $n = count($d['rappels']);
            $d['rappels'] = array_values(array_filter($d['rappels'], fn($r) => $t === '' || mb_strpos(mb_strtolower($r['texte']), $t) === false));
            agenda_ecrire($d); $AGENDA_MAJ = true; return ['supprimes' => $n - count($d['rappels'])];
        case 'ajouter_tache':
            $d = agenda_lire(); $d['taches'][] = ['id' => nouvel_id(), 'texte' => mb_substr(trim($in['texte'] ?? ''), 0, 120)];
            $d['taches'] = array_slice($d['taches'], -50); agenda_ecrire($d); $AGENDA_MAJ = true; $GLOBALS['MONTRER_TACHES'] = true; return ['ok' => true];
        case 'terminer_tache':
            $t = mb_strtolower(trim($in['texte'] ?? '')); $d = agenda_lire(); $n = count($d['taches']);
            $d['taches'] = array_values(array_filter($d['taches'], fn($x) => $t === '' || mb_strpos(mb_strtolower($x['texte']), $t) === false));
            agenda_ecrire($d); $AGENDA_MAJ = true; $GLOBALS['MONTRER_TACHES'] = true; return ['termines' => $n - count($d['taches'])];
        case 'voir_agenda':
            $AGENDA_AFFICHE = true;
            $p = agenda_affichage();
            return ['rappels' => array_map(fn($r) => date('d/m H:i', strtotime($r['quand'])) . ' : ' . $r['texte'], $p['rappels']),
                    'taches' => array_column($p['taches'], 'texte')];
        case 'jouer_radio':
            $q = trim((string)($in['recherche'] ?? '')); $d = agenda_lire();
            $favs = $d['radios'] ?? []; $r = null;
            if (in_array(mb_strtolower($q), ['favorite', 'favori', 'ma radio', ''], true)) $r = $favs[0] ?? ($d['derniere_radio'] ?? null);
            elseif (mb_strtolower($q) === 'derniere') $r = $d['derniere_radio'] ?? ($favs[0] ?? null);
            else foreach ($favs as $fv) if (mb_stripos($fv['nom'], $q) !== false) { $r = $fv; break; }
            if (!$r) $r = radio_chercher($q === 'favorite' || $q === 'derniere' ? 'chill' : $q);
            if (!$r) return ['erreur' => 'aucune radio trouvée pour cette recherche'];
            $d['derniere_radio'] = ['nom' => $r['nom'], 'url' => $r['url'], 'tags' => $r['tags'] ?? ''];
            agenda_ecrire($d);
            $act = ['type' => 'musique', 'url' => $r['url'], 'nom' => $r['nom']];
            $min = max(0, min(240, (int)($in['arret_minutes'] ?? 0)));
            if ($min) $act['arret'] = $min;
            $ACTIONS[] = $act;
            return ['ok' => true, 'radio' => $r['nom'], 'style' => $r['tags'] ?? '', 'favorites' => count($favs)] + ($min ? ['arret_dans_minutes' => $min] : []);
        case 'arreter_musique':
            $min = max(0, min(240, (int)($in['dans_minutes'] ?? 0)));
            $ACTIONS[] = $min ? ['type' => 'arret_musique', 'minutes' => $min] : ['type' => 'stop_musique'];
            return ['ok' => true] + ($min ? ['arret_dans_minutes' => $min] : []);
        case 'radios_favorites':
            $d = agenda_lire(); $favs = $d['radios'] ?? []; $q = trim((string)($in['recherche'] ?? ''));
            $act = $in['action'] ?? 'liste';
            if ($act === 'ajouter') {
                $r = $q !== '' ? radio_chercher($q) : ($d['derniere_radio'] ?? null);
                if (!$r) return ['erreur' => 'aucune radio en cours ni trouvée'];
                $favs = array_values(array_filter($favs, fn($x) => $x['url'] !== $r['url']));
                array_unshift($favs, ['nom' => $r['nom'], 'url' => $r['url'], 'tags' => $r['tags'] ?? '']);
                $favs = array_slice($favs, 0, 8);
            } elseif ($act === 'retirer') {
                $favs = array_values(array_filter($favs, fn($x) => $q === '' ? false : mb_stripos($x['nom'], $q) === false));
            }
            $d['radios'] = $favs; agenda_ecrire($d);
            if ($favs) $GLOBALS['LIGNES'] = ['sous' => 'Dis « mets ma radio »', 'titre' => 'Mes radios', 'lignes' => array_map(fn($i, $x) => [(string)($i + 1), $x['nom']], array_keys($favs), $favs)];
            return ['favorites' => array_column($favs, 'nom')];
        case 'afficher_infos':
            $c = fn($v, $n) => mb_substr(trim((string)$v), 0, $n);
            $INFOS = ['titre' => $c($in['titre'] ?? 'Les infos du jour', 60), 'items' => array_map(fn($it) => [
                'categorie' => $c($it['categorie'] ?? '', 20), 'titre' => $c($it['titre'] ?? '', 140),
                'resume' => $c($it['resume'] ?? '', 320), 'source' => $c($it['source'] ?? '', 40),
                'image' => ($GLOBALS['APPAREIL'] && trim((string)($it['image'] ?? '')) !== '') ? image_libre($c($it['image'], 80)) : null], array_slice((array)($in['items'] ?? []), 0, 6))];
            return ['affiche' => true];
        case 'afficher_jeu':
            $c = fn($v, $n) => mb_substr(trim((string)$v), 0, $n);
            $JEU = ['jeu' => $c($in['jeu'] ?? '', 20), 'titre' => $c($in['titre'] ?? 'Jeu', 60), 'texte' => $c($in['texte'] ?? '', 300),
                    'choix' => array_map(fn($x) => $c($x, 80), array_slice((array)($in['choix'] ?? []), 0, 4)),
                    'score' => $c($in['score'] ?? '', 30), 'info' => $c($in['info'] ?? '', 140),
                    'secret' => $c($in['secret'] ?? '', 120), 'fini' => !empty($in['fini'])];
            return ['affiche' => true];
        case 'afficher_fiche':
            $imgs = [];
            foreach (array_slice($in['images'] ?? [], 0, 3) as $q) if ($i = image_libre((string)$q)) $imgs[$i['url']] = $i;
            $FICHE = ['titre' => $in['titre'] ?? '', 'sous_titre' => $in['sous_titre'] ?? '', 'resume' => $in['resume'] ?? '',
                      'points' => array_slice($in['points'] ?? [], 0, 6), 'images' => array_values($imgs)];
            return ['affiche' => true, 'images_trouvees' => count($imgs)];
        case 'regler_appareil':
            $quoi = ($in['quoi'] ?? '') === 'luminosite' ? 'luminosite' : 'volume';
            $v = mb_strtolower(trim((string)($in['valeur'] ?? '')));
            $actuel = (int)($GLOBALS['ETAT_APPAREIL'][$quoi] ?? 60);
            if (preg_match('/^(plus|\+|monte|augmente|fort)/u', $v)) $n = $actuel + 20;
            elseif (preg_match('/^(moins|-|baisse|diminue|bas)/u', $v)) $n = $actuel - 20;
            elseif (preg_match('/(\d+)/', $v, $mm)) $n = (int)$mm[1];
            elseif (preg_match('/max/u', $v)) $n = 100;
            elseif (preg_match('/min/u', $v)) $n = $quoi === 'luminosite' ? 5 : 0;
            else return ['erreur' => 'valeur incomprise : un nombre de 0 à 100, plus ou moins'];
            $n = max($quoi === 'luminosite' ? 5 : 0, min(100, $n));
            $ACTIONS[] = ['type' => 'reglage', 'quoi' => $quoi, 'valeur' => $n];
            return ['ok' => true, $quoi => $n, 'avant' => $actuel];
        case 'prochains_departs':
            $t = trim((string)($in['vers'] ?? '')) === ''
               ? departs_arret($in['de'] ?? '', $in['ligne'] ?? '')
               : trajet($in['de'] ?? '', $in['vers'] ?? '', $in['ligne'] ?? '');
            // une « destination » qui n'est pas une station (ex : « direction La Défense ») : on retente comme direction
            if (!empty($t['erreur']) && trim((string)($in['vers'] ?? '')) !== '' && str_starts_with($t['erreur'], 'Station introuvable : ' . ($in['vers'] ?? '')))
                $t = departs_arret($in['de'] ?? '', $in['ligne'] ?? '', $in['vers'] ?? '');
            if (!empty($t['departs'])) $TABLEAU = $t;   // affiché à l'écran comme un panneau de gare
            return $t;
        case 'meteo':
            $r = meteo($in['ville'] ?? '', $in['jours'] ?? 1);
            if (empty($r['erreur'])) $GLOBALS['METEO'] = $r;
            return $r;
        case 'montrer_carte':
            $g = geocoder((string)($in['lieu'] ?? ''));
            if (!$g) return ['erreur' => 'lieu introuvable sur la carte'];
            $z = max(2, min(19, (int)($in['zoom'] ?? 0) ?: 17));
            $ACTIONS[] = ['type' => 'plan', 'id' => plan_preparer([['lat' => $g['lat'], 'lon' => $g['lon'], 'nom' => $g['nom']]], $z), 'titre' => $g['nom'], 'centre' => true, 'zoom' => $z];
            return ['affiche' => true, 'lieu' => $g['adresse']];
        case 'poser_repere':
            $g = geocoder((string)($in['lieu'] ?? ''));
            if (!$g) return ['erreur' => 'lieu introuvable : demande une adresse plus précise'];
            $nom = mb_substr(trim((string)($in['nom'] ?? '')) ?: $g['nom'], 0, 30);
            $l = array_values(array_filter(reperes_lire(), fn($r) => mb_strtolower($r['nom']) !== mb_strtolower($nom)));
            $l[] = ['nom' => $nom, 'lat' => $g['lat'], 'lon' => $g['lon'], 'adresse' => $g['adresse'], 'date' => date('d/m/Y')];
            reperes_ecrire(array_slice($l, -40));
            $ACTIONS[] = ['type' => 'plan', 'id' => plan_preparer([['lat' => $g['lat'], 'lon' => $g['lon'], 'nom' => $nom]], 17), 'titre' => $nom, 'centre' => true, 'zoom' => 17];
            return ['ok' => true, 'adresse' => $g['adresse']];
        case 'voir_reperes':
            $f = mb_strtolower(trim((string)($in['filtre'] ?? '')));
            $l = array_values(array_filter(reperes_lire(), fn($r) => $f === '' || mb_strpos(mb_strtolower($r['nom']), $f) !== false));
            if (!$l) return ['reperes' => [], 'note' => 'aucun repère enregistré'];
            $pts = array_map(fn($r) => ['lat' => $r['lat'], 'lon' => $r['lon'], 'nom' => $r['nom']], $l);
            $seul = count($pts) === 1;
            $ACTIONS[] = ['type' => 'plan', 'id' => plan_preparer($pts, $seul ? 17 : 0), 'titre' => $seul ? $l[0]['nom'] : count($l) . ' repères', 'centre' => $seul,
                          'zoom' => $seul ? 17 : plan_zoom_auto($pts)];
            return ['reperes' => array_map(fn($r) => $r['nom'] . ' : ' . $r['adresse'], $l)];
        case 'regler_alarme':
            if (!preg_match('/^(\d{1,2})[:hH](\d{2})?$/', trim((string)($in['heure'] ?? '')), $mm)) return ['erreur' => 'heure illisible, format HH:MM'];
            $h = sprintf('%02d:%02d', min(23, (int)$mm[1]), min(59, (int)($mm[2] ?? 0)));
            $jours = array_values(array_unique(array_filter(array_map('intval', (array)($in['jours'] ?? [])), fn($j) => $j >= 0 && $j <= 6)));
            sort($jours);
            $d = agenda_lire();
            $d['alarmes'] = array_values(array_filter($d['alarmes'], fn($x) => $x['heure'] !== $h));
            $d['alarmes'][] = ['id' => nouvel_id(), 'heure' => $h, 'jours' => $jours, 'nom' => mb_substr(trim((string)($in['nom'] ?? '')) ?: 'Réveil', 0, 30)];
            $d['alarmes'] = array_slice($d['alarmes'], -10);
            agenda_ecrire($d);
            $ACTIONS[] = ['type' => 'alarmes'];
            return ['ok' => true, 'heure' => $h, 'jours' => $jours ?: 'une seule fois'];
        case 'supprimer_alarme':
            $h = trim((string)($in['heure'] ?? ''));
            if (preg_match('/^(\d{1,2})[:hH](\d{2})?$/', $h, $mm)) $h = sprintf('%02d:%02d', (int)$mm[1], (int)($mm[2] ?? 0));
            $d = agenda_lire(); $n = count($d['alarmes']);
            $d['alarmes'] = array_values(array_filter($d['alarmes'], fn($x) => !($h === 'toutes' || $x['heure'] === $h)));
            agenda_ecrire($d);
            $ACTIONS[] = ['type' => 'alarmes'];
            return ['supprimees' => $n - count($d['alarmes'])];
        case 'voir_alarmes':
            $noms = ['dim', 'lun', 'mar', 'mer', 'jeu', 'ven', 'sam'];
            return ['alarmes' => array_map(fn($x) => $x['heure'] . ' ' . $x['nom'] . ' : ' . ($x['jours'] ? implode(' ', array_map(fn($j) => $noms[$j], $x['jours'])) : 'une fois'), agenda_lire()['alarmes'])];
        case 'itineraire':
            $repere = function ($q) { foreach (reperes_lire() as $r) if (mb_strtolower($r['nom']) === mb_strtolower(trim((string)$q))) return $r['adresse']; return $q; };
            $it = itineraire($repere($in['de'] ?? ''), $repere($in['vers'] ?? ''), (string)($in['mode'] ?? 'pied'));
            if (!empty($it['erreur'])) return $it;
            $id = plan_preparer([['lat' => $it['vers']['lat'], 'lon' => $it['vers']['lon'], 'nom' => $it['vers']['nom']]], 0, $it['ligne']);
            $GLOBALS['ITINERAIRE'] = $it + ['plan' => $id];
            return ['duree' => duree_texte($it['minutes']), 'distance' => distance_texte($it['metres']), 'etapes' => $it['etapes'],
                    'de' => $it['de']['adresse'], 'vers' => $it['vers']['adresse']];
        case 'supprimer_repere':
            $t = mb_strtolower(trim((string)($in['nom'] ?? '')));
            $l = reperes_lire(); $n = count($l);
            $l = array_filter($l, fn($r) => $t === '' || mb_strpos(mb_strtolower($r['nom']), $t) === false);
            reperes_ecrire($l); return ['supprimes' => $n - count($l)];
        case 'proposer':
            $GLOBALS['IDEES'] = array_slice(array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 40), (array)($in['idees'] ?? [])))), 0, 3);
            return ['affiche' => true];
        case 'perturbations':
            $q = trim((string)($in['ligne'] ?? ''));
            $l = nav('pt_objects', ['q' => $q, 'type' => ['line'], 'count' => 1])['pt_objects'][0] ?? null;
            if (!$l) return ['erreur' => "ligne introuvable : $q"];
            $id = $l['id']; $nom = $l['name'] ?? $q;
            $r = nav('lines/' . rawurlencode($id) . '/line_reports', ['count' => 10]);
            $msgs = [];
            foreach ($r['disruptions'] ?? [] as $d) {
                if (($d['status'] ?? '') !== 'active') continue;
                $t = trim(strip_tags(html_entity_decode((string)($d['messages'][0]['text'] ?? ''), ENT_QUOTES, 'UTF-8')));
                if ($t !== '') $msgs[] = ['gravite' => $d['severity']['name'] ?? '', 'texte' => mb_substr($t, 0, 260)];
            }
            $msgs = array_slice($msgs, 0, 5);
            $FICHE = ['titre' => $nom, 'sous_titre' => $msgs ? count($msgs) . ' perturbation' . (count($msgs) > 1 ? 's' : '') . ' en cours' : 'Trafic normal',
                      'resume' => $msgs ? implode(' — ', array_map(fn($m) => $m['texte'], $msgs)) : "Aucune perturbation signalée en ce moment.", 'points' => [], 'images' => [],
                      'puces' => array_map(fn($m) => ($m['gravite'] ? $m['gravite'] . ' : ' : '') . $m['texte'], $msgs)];
            return ['ligne' => $nom, 'perturbations' => $msgs, 'source' => 'Île-de-France Mobilités'];
        case 'vacances_scolaires':
            $zone = in_array($in['zone'] ?? 'C', ['A', 'B', 'C'], true) ? $in['zone'] : 'C';
            $cle = 'vacances_' . $zone . date('Ymd');
            $l = ($c = cache_get($cle, 86400)) ? json_decode($c, true) : null;
            if (!$l) {
                [$code, $b] = http('https://data.education.gouv.fr/api/explore/v2.1/catalog/datasets/fr-en-calendrier-scolaire/records?' . http_build_query([
                    'where' => "zones=\"Zone $zone\" and end_date>=\"" . date('Y-m-d') . "\" and population!=\"Enseignants\"", 'order_by' => 'start_date', 'limit' => 20]), [], null, 12);
                if ($code !== 200) return ['erreur' => 'calendrier scolaire indisponible'];
                $l = []; $vus = [];
                foreach (json_decode($b, true)['results'] ?? [] as $v) {
                    $k = $v['description'] . substr($v['start_date'], 0, 10);
                    if (isset($vus[$k])) continue; $vus[$k] = 1;
                    $l[] = ['nom' => $v['description'], 'debut' => substr($v['start_date'], 0, 10), 'fin' => substr($v['end_date'], 0, 10)];
                }
                $l = array_slice($l, 0, 5);
                cache_set($cle, json_encode($l, JSON_UNESCAPED_UNICODE));
            }
            $FICHE = ['titre' => 'Vacances scolaires', 'sous_titre' => "Zone $zone", 'resume' => '', 'images' => [],
                      'points' => array_map(fn($v) => ['label' => $v['nom'], 'valeur' => date('d/m', strtotime($v['debut'] . ' +1 day')) . ' → ' . date('d/m', strtotime($v['fin']))], $l)];
            return ['zone' => $zone, 'vacances' => $l, 'note' => 'les vacances commencent après les cours le jour de début', 'source' => 'Éducation nationale'];
        case 'jours_feries':
            $l = ($c = cache_get('feries_' . date('Y'), 86400 * 7)) ? json_decode($c, true) : null;
            if (!$l) {
                [$code, $b] = http('https://calendrier.api.gouv.fr/jours-feries/metropole.json', [], null, 10);
                if ($code !== 200) return ['erreur' => 'calendrier indisponible'];
                $l = json_decode($b, true); cache_set('feries_' . date('Y'), $b);
            }
            $futurs = [];
            foreach ($l as $d => $nom) if ($d >= date('Y-m-d')) $futurs[$d] = $nom;
            ksort($futurs);
            $futurs = array_slice($futurs, 0, 6, true);
            $jours = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
            $FICHE = ['titre' => 'Jours fériés', 'sous_titre' => 'Les prochains', 'resume' => '', 'images' => [],
                      'points' => array_map(fn($d, $n) => ['label' => $jours[(int)date('w', strtotime($d))] . ' ' . date('d/m', strtotime($d)), 'valeur' => $n], array_keys($futurs), $futurs)];
            return ['jours_feries' => $futurs];
        case 'calcul':
            $e = strtolower(str_replace([',', '×', '÷', ' '], ['.', '*', '/', ''], (string)($in['expression'] ?? '')));
            $e = preg_replace('/(\d+(?:\.\d+)?)%/', '($1/100)', $e);
            if (!preg_match('/^[0-9.+\-*\/^()%sqrtpi]*$/', $e) || $e === '') return ['erreur' => 'expression non autorisée'];
            // petit analyseur sûr (pas d'eval)
            $pos = 0; $n = strlen($e);
            $expr = function () use (&$expr, &$terme, &$pos, $e) { $v = $terme(); while ($pos < strlen($e) && ($e[$pos] === '+' || $e[$pos] === '-')) { $o = $e[$pos++]; $t = $terme(); $v = $o === '+' ? $v + $t : $v - $t; } return $v; };
            $puiss = function () use (&$expr, &$puiss, &$pos, $e) {
                if ($pos < strlen($e) && $e[$pos] === '-') { $pos++; return -$puiss(); }
                if (substr($e, $pos, 4) === 'sqrt') { $pos += 4; $b = $puiss(); $v = sqrt(max(0, $b)); }
                elseif (substr($e, $pos, 2) === 'pi') { $pos += 2; $v = M_PI; }
                elseif ($pos < strlen($e) && $e[$pos] === '(') { $pos++; $v = $expr(); if ($pos < strlen($e) && $e[$pos] === ')') $pos++; }
                else { preg_match('/^\d*\.?\d+/', substr($e, $pos), $mm); if (!$mm) throw new Exception('?'); $pos += strlen($mm[0]); $v = (float)$mm[0]; }
                if ($pos < strlen($e) && $e[$pos] === '^') { $pos++; $v = $v ** $puiss(); }
                return $v;
            };
            $terme = function () use (&$puiss, &$pos, $e) { $v = $puiss(); while ($pos < strlen($e) && ($e[$pos] === '*' || $e[$pos] === '/')) { $o = $e[$pos++]; $t = $puiss(); $v = $o === '*' ? $v * $t : ($t == 0 ? NAN : $v / $t); } return $v; };
            try { $r = $expr(); if ($pos !== $n) throw new Exception('?'); } catch (Throwable $x) { return ['erreur' => 'expression illisible']; }
            if (!is_finite($r)) return ['erreur' => 'résultat impossible (division par zéro ?)'];
            $txt = rtrim(rtrim(number_format($r, 6, ',', ' '), '0'), ',');
            return ['resultat' => $r, 'affiche' => $txt];
        case 'recette':
            $c = fn($v, $n) => mb_substr(trim((string)$v), 0, $n);
            $ing = array_slice(array_values(array_filter(array_map(fn($x) => $c($x, 60), (array)($in['ingredients'] ?? [])))), 0, 20);
            $et = array_slice(array_values(array_filter(array_map(fn($x) => $c($x, 300), (array)($in['etapes'] ?? [])))), 0, 15);
            $info = trim(($in['personnes'] ?? '') ? (int)$in['personnes'] . ' pers.' : '') . (($in['duree'] ?? '') ? ' · ' . $c($in['duree'], 20) : '');
            $GLOBALS['RECETTE'] = ['titre' => $c($in['titre'] ?? 'Recette', 50), 'info' => trim($info, ' ·'), 'ingredients' => $ing, 'etapes' => $et];
            $FICHE = ['titre' => $GLOBALS['RECETTE']['titre'], 'sous_titre' => $GLOBALS['RECETTE']['info'], 'resume' => 'Ingrédients : ' . implode(', ', $ing), 'images' => [],
                      'points' => array_map(fn($i, $e) => ['label' => 'Étape ' . ($i + 1), 'valeur' => $e], array_keys($et), $et)];
            return ['affiche' => true, 'nb_etapes' => count($et)];
        case 'notes':
            $d = agenda_lire(); $l = $d['notes'] ?? [];
            $act = (string)($in['action'] ?? 'voir'); $t = trim((string)($in['texte'] ?? ''));
            if ($act === 'ajouter' && $t !== '') $l[] = ['texte' => mb_substr($t, 0, 300), 'date' => date('d/m H:i')];
            if ($act === 'supprimer' && $t !== '') $l = array_values(array_filter($l, fn($n) => mb_stripos($n['texte'], $t) === false));
            $d['notes'] = array_slice($l, -50); agenda_ecrire($d);
            $derniers = array_slice(array_reverse($d['notes']), 0, 12);
            $FICHE = ['titre' => 'Mes notes', 'sous_titre' => count($d['notes']) . ' note' . (count($d['notes']) > 1 ? 's' : ''), 'images' => [],
                      'resume' => $derniers ? '' : 'Aucune note pour l’instant.', 'points' => [], 'puces' => array_map(fn($n) => $n['date'] . ' — ' . $n['texte'], $derniers)];
            if ($derniers) $FICHE['resume'] = implode(' · ', array_map(fn($n) => $n['texte'], $derniers));
            return ['notes' => array_map(fn($n) => $n['date'] . ' : ' . $n['texte'], $derniers)];
        case 'compte_a_rebours':
            $ev = mb_substr(trim((string)($in['evenement'] ?? '')), 0, 40) ?: 'Le grand jour';
            $ts = strtotime((string)($in['date'] ?? ''));
            if (!$ts) return ['erreur' => 'date illisible (AAAA-MM-JJ)'];
            $j = (int)ceil(($ts - strtotime('today')) / 86400);
            if ($j < 0) return ['erreur' => 'cette date est passée : donne la prochaine'];
            $GLOBALS['DECOMPTE'] = ['jours' => $j, 'evenement' => $ev, 'date' => $ts];
            $FICHE = ['titre' => $j === 0 ? "C'est aujourd'hui !" : "J-$j", 'sous_titre' => $ev, 'images' => [],
                      'resume' => $j === 0 ? "$ev, c'est aujourd'hui !" : "Plus que $j jour" . ($j > 1 ? 's' : '') . " avant $ev (" . date('d/m/Y', $ts) . ').', 'points' => []];
            return ['jours' => $j, 'semaines' => round($j / 7, 1), 'date' => date('d/m/Y', $ts)];
        case 'anniversaires':
            $d = agenda_lire(); $l = $d['anniversaires'] ?? [];
            $act = (string)($in['action'] ?? 'voir'); $nom = mb_substr(trim((string)($in['nom'] ?? '')), 0, 30);
            if ($act === 'ajouter') {
                if (!preg_match('#^(\d{1,2})[/.-](\d{1,2})#', (string)($in['date'] ?? ''), $mm) || $nom === '') return ['erreur' => 'il faut un nom et une date JJ/MM'];
                $l = array_values(array_filter($l, fn($a) => mb_strtolower($a['nom']) !== mb_strtolower($nom)));
                $l[] = ['nom' => $nom, 'jour' => (int)$mm[1], 'mois' => (int)$mm[2], 'annee' => (int)($in['annee'] ?? 0)];
            }
            if ($act === 'supprimer') $l = array_values(array_filter($l, fn($a) => mb_stripos($a['nom'], $nom) === false));
            $d['anniversaires'] = array_slice($l, -80); agenda_ecrire($d);
            $prochains = anniversaires_proches($d['anniversaires'], 366);
            $FICHE = ['titre' => 'Anniversaires', 'sous_titre' => 'Les prochains', 'images' => [], 'resume' => $prochains ? '' : 'Aucun anniversaire enregistré.',
                      'points' => array_map(fn($a) => ['label' => $a['nom'] . ($a['age'] ? ' (' . $a['age'] . ' ans)' : ''), 'valeur' => $a['quand']], array_slice($prochains, 0, 8))];
            return ['prochains' => array_slice($prochains, 0, 8)];
        case 'devoirs':
            $d = agenda_lire(); $l = $d['devoirs'] ?? [];
            $act = (string)($in['action'] ?? 'voir');
            if ($act === 'ajouter') {
                $pour = strtotime((string)($in['pour'] ?? '')) ?: strtotime('tomorrow');
                $l[] = ['id' => nouvel_id(), 'matiere' => mb_substr(trim((string)($in['matiere'] ?? '')), 0, 20) ?: 'Devoir', 'texte' => mb_substr(trim((string)($in['texte'] ?? '')), 0, 120), 'pour' => date('Y-m-d', $pour)];
            }
            if ($act === 'fait') { $q = mb_strtolower(trim((string)($in['matiere'] ?? $in['texte'] ?? ''))); $l = array_values(array_filter($l, fn($x) => $q === '' || (mb_stripos($x['matiere'], $q) === false && mb_stripos($x['texte'], $q) === false))); }
            $l = array_values(array_filter($l, fn($x) => $x['pour'] >= date('Y-m-d', strtotime('-1 day'))));
            usort($l, fn($a, $b) => strcmp($a['pour'], $b['pour']));
            $d['devoirs'] = array_slice($l, 0, 40); agenda_ecrire($d);
            $jours = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
            $quand = fn($x) => $x['pour'] === date('Y-m-d', strtotime('tomorrow')) ? 'demain' : ($x['pour'] === date('Y-m-d') ? "aujourd'hui" : $jours[(int)date('w', strtotime($x['pour']))] . ' ' . date('d/m', strtotime($x['pour'])));
            $FICHE = ['titre' => 'Devoirs', 'sous_titre' => count($l) . ' à faire', 'images' => [], 'resume' => $l ? '' : 'Rien à faire, profite !',
                      'points' => array_map(fn($x) => ['label' => $x['matiere'] . ' · ' . $quand($x), 'valeur' => $x['texte']], array_slice($l, 0, 8))];
            return ['devoirs' => array_map(fn($x) => $x['matiere'] . ' pour ' . $quand($x) . ' : ' . $x['texte'], $l)];
        case 'argent':
            $d = agenda_lire(); $a = $d['argent'] ?? ['solde' => 0, 'ops' => []];
            $act = (string)($in['action'] ?? 'voir'); $m = round(abs((float)($in['montant'] ?? 0)), 2);
            if (($act === 'ajouter' || $act === 'depenser') && $m > 0) {
                $a['solde'] = round($a['solde'] + ($act === 'ajouter' ? $m : -$m), 2);
                $a['ops'][] = ['date' => date('d/m'), 'montant' => $act === 'ajouter' ? $m : -$m, 'motif' => mb_substr(trim((string)($in['motif'] ?? '')), 0, 40)];
                $a['ops'] = array_slice($a['ops'], -40);
            }
            $d['argent'] = $a; agenda_ecrire($d);
            $e = fn($v) => ($v > 0 ? '+' : '') . number_format($v, 2, ',', ' ') . ' €';
            $FICHE = ['titre' => number_format($a['solde'], 2, ',', ' ') . ' €', 'sous_titre' => 'Ma tirelire', 'images' => [], 'resume' => $a['ops'] ? '' : 'Aucune opération pour l’instant.',
                      'points' => array_map(fn($o) => ['label' => $o['date'] . ($o['motif'] !== '' ? ' · ' . $o['motif'] : ''), 'valeur' => $e($o['montant'])], array_slice(array_reverse($a['ops']), 0, 8))];
            return ['solde' => $a['solde'], 'dernieres' => array_slice(array_reverse($a['ops']), 0, 5)];
        case 'liste_taches':
            $GLOBALS['MONTRER_TACHES'] = true;
            return ['a_faire' => array_column(agenda_public()['taches'], 'texte')];
        case 'emploi_du_temps':
            $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
            $j = mb_strtolower(trim((string)($in['jour'] ?? 'demain')));
            $j = str_replace(["'", '’', ' '], '', $j);
            $num = $j === 'aujourdhui' ? (int)date('w') : ($j === 'demain' ? (int)date('w', strtotime('tomorrow')) : array_search($j, $jours, true));
            if ($num === false) return ['erreur' => 'jour inconnu : lundi … samedi, aujourdhui ou demain'];
            $d = agenda_lire(); $edt = $d['edt'] ?? [];
            $act = (string)($in['action'] ?? 'voir');
            if ($act === 'definir') {
                $cours = [];
                foreach (array_slice((array)($in['cours'] ?? []), 0, 12) as $c) {
                    if (!preg_match('/^(\d{1,2})[:hH](\d{2})?/', trim((string)($c['heure'] ?? '')), $mm)) continue;
                    $cours[] = ['heure' => sprintf('%02d:%02d', (int)$mm[1], (int)($mm[2] ?? 0)), 'matiere' => mb_substr(trim((string)($c['matiere'] ?? '')), 0, 30), 'salle' => mb_substr(trim((string)($c['salle'] ?? '')), 0, 12)];
                }
                usort($cours, fn($a, $b) => strcmp($a['heure'], $b['heure']));
                $edt[$num] = $cours; $d['edt'] = $edt; agenda_ecrire($d);
            }
            if ($act === 'effacer') { unset($edt[$num]); $d['edt'] = $edt; agenda_ecrire($d); return ['ok' => true]; }
            $cours = $edt[$num] ?? [];
            // les devoirs à rendre ce jour-là
            $date = date('Y-m-d', strtotime($j === 'aujourdhui' ? 'today' : ($j === 'demain' ? 'tomorrow' : ($num === (int)date('w') ? 'today' : 'next ' . ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'][$num]))));
            $dev = array_values(array_filter($d['devoirs'] ?? [], fn($x) => $x['pour'] === $date));
            $affaires = array_values(array_unique(array_filter(array_map(fn($c) => $c['matiere'], $cours), fn($m) => !preg_match('/r[ée]cr[ée]|cantine|d[ée]jeuner|pause|perm/iu', $m))));
            $FICHE = ['titre' => 'Emploi du temps', 'sous_titre' => ucfirst($jours[$num]), 'images' => [], 'resume' => $cours ? '' : 'Rien d’enregistré pour ce jour.',
                      'points' => array_map(fn($c) => ['label' => $c['heure'], 'valeur' => $c['matiere']], $cours)];
            $GLOBALS['EDT'] = ['jour' => ucfirst($jours[$num]) . ' ' . date('d/m', strtotime($date)), 'cours' => $cours, 'affaires' => $affaires, 'devoirs' => $dev];
            if (!$cours) return ['jour' => $jours[$num], 'cours' => [], 'note' => "aucun emploi du temps enregistré pour ce jour : propose de le dicter (« le lundi j'ai maths à 8 h… »)"];
            return ['jour' => $jours[$num], 'cours' => array_map(fn($c) => $c['heure'] . ' ' . $c['matiere'] . ($c['salle'] !== '' ? ' (salle ' . $c['salle'] . ')' : ''), $cours),
                    'affaires' => $affaires, 'devoirs_pour_ce_jour' => array_map(fn($x) => $x['matiere'] . ' : ' . $x['texte'], $dev)];
        case 'traduire':
            $code = preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/', (string)($in['code'] ?? '')) ? $in['code'] : 'en-US';
            $GLOBALS['LANGUE'] = $code;
            $GLOBALS['TRAD'] = ['texte' => mb_substr(trim((string)($in['texte'] ?? '')), 0, 200), 'traduction' => mb_substr(trim((string)($in['traduction'] ?? '')), 0, 240),
                                'langue' => mb_substr(trim((string)($in['langue'] ?? '')), 0, 20), 'prononciation' => mb_substr(trim((string)($in['prononciation'] ?? '')), 0, 160)];
            $FICHE = ['titre' => $GLOBALS['TRAD']['traduction'], 'sous_titre' => 'En ' . $GLOBALS['TRAD']['langue'], 'images' => [], 'points' => [],
                      'resume' => $GLOBALS['TRAD']['texte'] . ($GLOBALS['TRAD']['prononciation'] !== '' ? ' — prononciation : ' . $GLOBALS['TRAD']['prononciation'] : '')];
            return ['affiche' => true];
        case 'voiture':
            $act = (string)($in['action'] ?? 'retrouver');
            $nom = mb_substr(trim((string)($in['vehicule'] ?? '')) ?: 'Voiture', 0, 20);
            $nomRep = $nom;
            $l = reperes_lire();
            $trouve = null; foreach ($l as $r) if (mb_strtolower($r['nom']) === mb_strtolower($nomRep)) $trouve = $r;
            if ($act === 'oublier') { reperes_ecrire(array_filter($l, fn($r) => mb_strtolower($r['nom']) !== mb_strtolower($nomRep))); return ['ok' => true]; }
            if ($act === 'garer') {
                $lieu = trim((string)($in['lieu'] ?? ''));
                if ($lieu === '' || est_ici($lieu)) {
                    $p = position_lire();
                    if (!$p) return ['erreur' => "je n'ai pas ta position : touche « Partager ma position » sur ta page Komi, ou dis-moi la rue"];
                    $g = ['lat' => $p['lat'], 'lon' => $p['lon'], 'adresse' => adresse_de($p['lat'], $p['lon']) ?: 'ta position'];
                } else {
                    $g = geocoder($lieu);
                    if (!$g) return ['erreur' => 'lieu introuvable : donne une rue ou un parking précis'];
                }
                $l = array_values(array_filter($l, fn($r) => mb_strtolower($r['nom']) !== mb_strtolower($nomRep)));
                $l[] = ['nom' => $nomRep, 'lat' => $g['lat'], 'lon' => $g['lon'], 'adresse' => $g['adresse'], 'date' => date('d/m/Y H:i'), 'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 60)];
                reperes_ecrire(array_slice($l, -40));
                if ($GLOBALS['APPAREIL']) $ACTIONS[] = ['type' => 'plan', 'id' => plan_preparer([['lat' => $g['lat'], 'lon' => $g['lon'], 'nom' => $nomRep]], 17), 'titre' => "$nomRep garée ici", 'centre' => true, 'zoom' => 17];
                return ['ok' => true, 'adresse' => $g['adresse']];
            }
            if (!$trouve) return ['erreur' => "je ne sais pas où elle est garée : dis-moi « je me gare ici » la prochaine fois"];
            $res = ['adresse' => $trouve['adresse'], 'garee_le' => $trouve['date'], 'note' => $trouve['note'] ?? ''];
            if (position_lire()) {
                $it = itineraire('ici', $trouve['adresse'], 'pied');
                if (empty($it['erreur'])) {
                    $id = plan_preparer([['lat' => $trouve['lat'], 'lon' => $trouve['lon'], 'nom' => $nomRep]], 0, $it['ligne']);
                    $GLOBALS['ITINERAIRE'] = $it + ['plan' => $id];
                    $res += ['duree_a_pied' => duree_texte($it['minutes']), 'distance' => distance_texte($it['metres']), 'etapes' => $it['etapes']];
                    return $res;
                }
            }
            if ($GLOBALS['APPAREIL']) $ACTIONS[] = ['type' => 'plan', 'id' => plan_preparer([['lat' => $trouve['lat'], 'lon' => $trouve['lon'], 'nom' => $nomRep]], 17), 'titre' => $nomRep, 'centre' => true, 'zoom' => 17];
            return $res + ['astuce' => 'pour le trajet à pied, partage ta position depuis ta page Komi'];
        case 'cuisson':
            $q = mb_strtolower(trim((string)($in['aliment'] ?? '') . ' ' . (string)($in['cuisson'] ?? '')));
            // temps à partir de l'ébullition (eau salée) ou du début de cuisson, en minutes
            $T = [['spaghetti', 9, 'Spaghetti al dente'], ['penne', 11, 'Penne al dente'], ['coquillette', 8, 'Coquillettes'], ['fusilli', 10, 'Fusilli'], ['farfalle', 11, 'Farfalle'],
                  ['tagliatelle fraîche', 3, 'Tagliatelles fraîches'], ['ravioli', 4, 'Raviolis frais'], ['gnocchi', 3, 'Gnocchis (dès qu’ils remontent)'], ['pâtes', 10, 'Pâtes al dente'], ['pates', 10, 'Pâtes al dente'],
                  ['riz complet', 25, 'Riz complet'], ['basmati', 10, 'Riz basmati'], ['risotto', 18, 'Risotto'], ['riz', 11, 'Riz blanc'], ['quinoa', 12, 'Quinoa'], ['boulgour', 10, 'Boulgour'], ['semoule', 5, 'Semoule (repos hors du feu)'],
                  ['lentille corail', 12, 'Lentilles corail'], ['lentille', 25, 'Lentilles vertes'],
                  ['oeuf coque', 3, 'Œuf à la coque'], ['œuf coque', 3, 'Œuf à la coque'], ['mollet', 6, 'Œuf mollet'], ['oeuf dur', 10, 'Œuf dur'], ['œuf dur', 10, 'Œuf dur'], ['poché', 3, 'Œuf poché'], ['oeuf', 10, 'Œuf dur'], ['œuf', 10, 'Œuf dur'],
                  ['pomme de terre', 20, 'Pommes de terre (eau)'], ['patate', 20, 'Pommes de terre (eau)'], ['frite', 7, 'Frites (four : 20 min)'], ['haricot vert', 8, 'Haricots verts'], ['brocoli', 5, 'Brocoli'],
                  ['carotte', 15, 'Carottes en rondelles'], ['petit pois', 10, 'Petits pois'], ['épinard', 3, 'Épinards'], ['courgette', 6, 'Courgettes poêlées'], ['maïs', 8, 'Épi de maïs'],
                  ['steak saignant', 2, 'Steak saignant (par face)'], ['steak', 3, 'Steak à point (par face)'], ['saumon', 12, 'Saumon au four (200 °C)'], ['poulet', 35, 'Cuisses de poulet au four (200 °C)'],
                  ['pizza', 12, 'Pizza au four'], ['gâteau', 30, 'Gâteau (vérifie avec un couteau)'], ['cookie', 11, 'Cookies (180 °C)'], ['croque', 8, 'Croque-monsieur au four'], ['crêpe', 1, 'Crêpe (par face)']];
            foreach ($T as [$cle, $min, $nom]) if (str_contains($q, $cle)) {
                $sec = $min * 60;
                if (str_contains($q, 'bien cuit') || str_contains($q, 'fondant')) $sec += 60;
                if (str_contains($q, 'croquant') || str_contains($q, 'ferme')) $sec -= 60;
                $ACTIONS[] = ['type' => 'minuteur', 'secondes' => max(30, $sec), 'nom' => $nom];
                return ['minuteur' => $nom, 'minutes' => round($sec / 60, 1), 'consigne' => 'dis le temps en une phrase (et « à partir de l’ébullition » pour ce qui cuit dans l’eau)'];
            }
            return ['erreur' => 'pas dans ma table : utilise minuteur avec un temps que tu connais', 'aliment' => $q];
        case 'hasard':
            $t = (string)($in['type'] ?? 'de');
            if ($t === 'piece') {   // la pièce tourne sur l'écran rond
                $k = random_int(0, 1); $GLOBALS['ACTIONS'][] = ['type' => 'piece', 'resultat' => $k];
                return ['resultat' => $k ? 'Face' : 'Pile', 'consigne' => "la pièce tourne 2 secondes à l'écran : annonce juste « Et c'est… » sans donner le résultat tout de suite, ou donne-le après un petit suspense"];
            }
            elseif ($t === 'nombre') {
                $a = (int)($in['min'] ?? 1); $b = (int)($in['max'] ?? 100); if ($b < $a) [$a, $b] = [$b, $a];
                $r = random_int($a, min($b, $a + 1000000000)); $H = ['sous' => "Entre $a et $b", 'titre' => (string)$r, 'texte' => ''];
            } elseif ($t === 'choisir' || $t === 'ordre') {
                $o = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 30), (array)($in['options'] ?? []))));
                if (count($o) < 2) return ['erreur' => 'il faut au moins 2 options'];
                $o = array_slice($o, 0, 20);
                if ($t === 'choisir' && count($o) <= 8) {   // jusqu'à 8 choix : la roue tourne sur l'écran rond
                    $g = random_int(0, count($o) - 1);
                    $GLOBALS['ACTIONS'][] = ['type' => 'roue', 'options' => $o, 'gagnant' => $g];
                    return ['resultat' => $o[$g], 'consigne' => "la roue tourne 4 secondes à l'écran : fais durer le suspense (« la roue tourne… »), le résultat s'affiche tout seul"];
                }
                for ($i = count($o) - 1; $i > 0; $i--) { $k = random_int(0, $i); [$o[$i], $o[$k]] = [$o[$k], $o[$i]]; }
                if ($t === 'choisir') { $r = $o[0]; $H = ['sous' => 'Le hasard a choisi', 'titre' => $r, 'texte' => 'parmi ' . count($o) . ' choix']; }
                else { $r = $o; $H = ['sous' => "Ordre tiré au sort", 'titre' => '1. ' . $o[0], 'liste' => array_map(fn($x, $i) => ($i + 1) . '. ' . $x, $o, array_keys($o))]; }
            } else {
                $n = max(1, min(10, (int)($in['nombre'] ?? 1))); $f = max(2, min(100, (int)($in['faces'] ?? 6)));
                $des = []; for ($i = 0; $i < $n; $i++) $des[] = random_int(1, $f);
                $r = $des; $tot = array_sum($des);
                $H = ['sous' => $n . ($n > 1 ? ' dés' : ' dé') . ($f !== 6 ? " à $f faces" : ''), 'titre' => (string)($n > 1 ? $tot : $des[0]), 'texte' => $n > 1 ? implode(' + ', $des) . ' = ' . $tot : ''];
            }
            $GLOBALS['HASARD'] = $H;
            $FICHE = ['titre' => $H['titre'], 'sous_titre' => $H['sous'], 'images' => [], 'points' => [], 'resume' => $H['texte'] ?? '', 'puces' => $H['liste'] ?? []];
            return ['resultat' => $r];
        case 'prix_essence':
            $carb = in_array($in['carburant'] ?? '', ['gazole', 'sp95', 'e10', 'sp98', 'e85', 'gplc'], true) ? $in['carburant'] : 'gazole';
            $lieu = trim((string)($in['lieu'] ?? ''));
            $p = ($lieu === '' || est_ici($lieu)) ? position_lire() : null;
            $g = $p ? ['lat' => $p['lat'], 'lon' => $p['lon'], 'nom' => 'toi'] : geocoder($lieu !== '' && !est_ici($lieu) ? $lieu : $GLOBALS['TA_VILLE']);
            if (!$g) return ['erreur' => 'lieu introuvable'];
            $km = max(1, min(20, (int)($in['rayon_km'] ?? 5)));
            $champ = $carb . '_prix';
            $q = ['where' => sprintf("within_distance(geom, geom'POINT(%F %F)', %dkm) AND %s IS NOT NULL", $g['lon'], $g['lat'], $km, $champ),
                  'order_by' => "$champ ASC", 'limit' => 6];
            $url = 'https://data.economie.gouv.fr/api/explore/v2.1/catalog/datasets/prix-des-carburants-en-france-flux-instantane-v2/records?' . http_build_query($q);
            $cle = 'essence_' . md5($url);
            $b = cache_get($cle, 1800);
            if (!$b) {
                [$c, $b] = http($url, ['Accept: application/json'], null, 15);
                if ($c !== 200) return ['erreur' => "le service des prix des carburants ne répond pas ($c)"];
                cache_set($cle, $b);
            }
            $st = [];
            foreach (json_decode($b, true)['results'] ?? [] as $r) {
                $prix = (float)($r[$champ] ?? 0); if ($prix <= 0) continue;
                $lat = (float)($r['geom']['lat'] ?? $r['latitude'] ?? 0); $lon = (float)($r['geom']['lon'] ?? $r['longitude'] ?? 0);
                if (abs($lat) > 90) { $lat /= 100000; $lon /= 100000; }   // ancien format : degrés × 100 000
                $st[] = ['adresse' => trim(($r['adresse'] ?? '') . ', ' . ($r['ville'] ?? '')), 'prix' => $prix, 'maj' => substr((string)($r[$carb . '_maj'] ?? ''), 0, 10),
                         'km' => $lat ? round(distance_m($g['lat'], $g['lon'], $lat, $lon) / 1000, 1) : null];
            }
            if (!$st) return ['erreur' => "aucune station avec du $carb à moins de $km km"];
            $noms = ['gazole' => 'Gazole', 'sp95' => 'SP95', 'e10' => 'SP95-E10', 'sp98' => 'SP98', 'e85' => 'E85', 'gplc' => 'GPL'];
            $FICHE = ['titre' => number_format($st[0]['prix'], 3, ',', ' ') . ' €/L', 'sous_titre' => $noms[$carb] . ' · le moins cher à ' . $km . ' km', 'images' => [], 'resume' => '',
                      'points' => array_map(fn($x) => ['label' => number_format($x['prix'], 3, ',', ' ') . ' €' . ($x['km'] !== null ? ' · ' . str_replace('.', ',', (string)$x['km']) . ' km' : ''), 'valeur' => $x['adresse']], $st)];
            return ['carburant' => $noms[$carb], 'stations' => $st, 'source' => 'prix-carburants.gouv.fr (data.economie.gouv.fr)'];
        case 'revision':
            $d = agenda_lire(); $l = $d['revision'] ?? [];
            $act = (string)($in['action'] ?? 'voir'); $sujet = mb_substr(trim((string)($in['sujet'] ?? '')), 0, 40);
            $memeSujet = fn($c) => $sujet !== '' && mb_strtolower($c['sujet']) === mb_strtolower($sujet);
            if ($act === 'creer') {
                if ($sujet === '') return ['erreur' => 'il faut un sujet'];
                $n = 0;
                foreach (array_slice((array)($in['cartes'] ?? []), 0, 40) as $c) {
                    $q = mb_substr(trim((string)($c['question'] ?? '')), 0, 200); $r = mb_substr(trim((string)($c['reponse'] ?? '')), 0, 200);
                    if ($q === '' || $r === '') continue;
                    $l[] = ['id' => nouvel_id(), 'sujet' => $sujet, 'q' => $q, 'r' => $r, 'vues' => 0, 'sues' => 0, 'serie' => 0, 'vu_t' => 0]; $n++;
                }
                $d['revision'] = array_slice($l, -400); agenda_ecrire($d);
                return ['ajoutees' => $n, 'total_sujet' => count(array_filter($d['revision'], $memeSujet))];
            }
            if ($act === 'supprimer') { $d['revision'] = array_values(array_filter($l, fn($c) => !$memeSujet($c))); agenda_ecrire($d); return ['supprimees' => count($l) - count($d['revision'])]; }
            if ($act === 'reviser') {
                $c = array_values(array_filter($l, $memeSujet));
                if (!$c) return ['erreur' => 'aucune carte pour ce sujet', 'sujets' => array_values(array_unique(array_column($l, 'sujet')))];
                usort($c, fn($a, $b) => [$a['serie'], $a['vu_t']] <=> [$b['serie'], $b['vu_t']]);   // les moins sues d'abord
                $c = array_slice($c, 0, max(3, min(15, (int)($in['nombre'] ?? 8))));
                shuffle($c);
                $GLOBALS['REVISION'] = ['sujet' => $c[0]['sujet'], 'cartes' => $c];
                $FICHE = ['titre' => $c[0]['sujet'], 'sous_titre' => count($c) . ' cartes à réviser', 'images' => [], 'resume' => '', 'points' => array_map(fn($x) => ['label' => $x['q'], 'valeur' => $x['r']], $c)];
                return ['affichees' => count($c), 'consigne' => "dis juste « C'est parti, touche pour voir la réponse » : ne lis pas les questions"];
            }
            $s = [];
            foreach ($l as $c) { $k = $c['sujet']; $s[$k] ??= ['cartes' => 0, 'sues' => 0]; $s[$k]['cartes']++; if ($c['serie'] >= 2) $s[$k]['sues']++; }
            $FICHE = ['titre' => 'Mes révisions', 'sous_titre' => count($s) . ' sujet' . (count($s) > 1 ? 's' : ''), 'images' => [], 'resume' => $s ? '' : 'Aucune carte pour l’instant.',
                      'points' => array_map(fn($k, $v) => ['label' => $k, 'valeur' => $v['cartes'] . ' cartes · ' . round(100 * $v['sues'] / max(1, $v['cartes'])) . ' % sues'], array_keys($s), $s)];
            return ['sujets' => $s];
        case 'blind_test':
            $styles = ['hits' => ['hits', 'top 40', 'pop'], 'pop' => ['pop', 'hits'], 'rap' => ['hip-hop', 'rap'], 'rock' => ['rock', 'classic rock'],
                       '80' => ['80s', 'eighties'], '2000' => ['2000s', '00s'], 'francais' => ['chanson francaise', 'variete francaise', 'french'], 'electro' => ['dance', 'electro']];
            $st = mb_strtolower((string)($in['style'] ?? ''));
            $cle = 'hits';
            foreach (['80' => '80', '2000' => '2000', 'fran' => 'francais', 'vari' => 'francais', 'rap' => 'rap', 'hip' => 'rap', 'rock' => 'rock', 'elec' => 'electro', 'dance' => 'electro', 'pop' => 'pop'] as $mot => $k)
                if (str_contains($st, $mot)) { $cle = $k; break; }
            $tags = $styles[$cle]; shuffle($tags);
            $r = null;
            foreach ($tags as $tg) if ($r = radio_chercher($tg)) break;
            if (!$r) return ['erreur' => 'aucune radio musicale disponible'];
            $ACTIONS[] = ['type' => 'musique', 'url' => $r['url'], 'nom' => $r['nom'], 'jeu' => 'blindtest'];
            return ['ok' => true, 'consigne' => 'annonce le blind test en une phrase, sans nommer la radio ni aucun titre'];
        case 'spotify':
            $act = (string)($in['action'] ?? 'en_cours');
            if ($GLOBALS['SPOTIFY_ID'] === '') return ['erreur' => "Spotify n'est pas réglé : il faut créer une app sur developer.spotify.com et mettre son Client ID et son secret dans relay.php"];
            if ($act === 'connecter') {
                $d = spotify_lire(); $d['jeton'] = bin2hex(random_bytes(10)); $d['jeton_fin'] = time() + 600; spotify_ecrire($d);
                $url = spotify_retour_url() . '?a=spotify_connexion&j=' . $d['jeton'];
                $GLOBALS['QR'] = ['titre' => 'Connecte Spotify', 'texte' => "Scanne avec ton téléphone, puis accepte. Le lien marche 10 minutes.", 'url' => $url];
                $FICHE = ['titre' => 'Connecte Spotify', 'sous_titre' => 'Ouvre ce lien sur ton téléphone', 'images' => [], 'points' => [], 'resume' => $url];
                return ['ok' => true, 'consigne' => "dis de scanner le code sur l'écran avec le téléphone"];
            }
            $ok = fn($c) => $c >= 200 && $c < 300;
            if ($act === 'jouer') {
                $qr = trim((string)($in['recherche'] ?? ''));
                $type = in_array($in['type'] ?? '', ['titre', 'artiste', 'album', 'playlist'], true) ? $in['type'] : 'titre';
                $t = ['titre' => 'track', 'artiste' => 'artist', 'album' => 'album', 'playlist' => 'playlist'][$type];
                if ($qr === '') { [$c, $j] = spotify_api('PUT', 'me/player/play'); return $ok($c) ? ['ok' => true] : ['erreur' => spotify_erreur($c, $j)]; }
                $it = null;
                if ($t === 'playlist' && ($p = spotify_ma_playlist($qr))) {
                    if ($p['uri'] === 'likes') {   // ses titres likés : on les met dans l'ordre, au hasard
                        [$c, $j] = spotify_api('GET', 'me/tracks', null, ['limit' => 50]);
                        $uris = array_column(array_column($j['items'] ?? [], 'track'), 'uri'); shuffle($uris);
                        if (!$uris) return ['erreur' => 'aucun titre liké'];
                        [$c, $j] = spotify_api('PUT', 'me/player/play', ['uris' => array_slice($uris, 0, 50)]);
                        if (!$ok($c)) return ['erreur' => spotify_erreur($c, $j)];
                        spotify_action_ecran(); return ['joue' => 'tes titres likés'];
                    }
                    $it = $p;
                }
                if (!$it) {
                    [$c, $j] = spotify_api('GET', 'search', null, ['q' => $qr, 'type' => $t, 'limit' => 1, 'market' => 'FR']);
                    if (!$ok($c)) return ['erreur' => spotify_erreur($c, $j)];
                    $it = $j[$t . 's']['items'][0] ?? null;
                }
                if (!$it) return ['erreur' => "rien trouvé sur Spotify pour « $qr »"];
                $corps = $t === 'track' ? ['uris' => [$it['uri']]] : ['context_uri' => $it['uri']];
                [$c, $j] = spotify_api('PUT', 'me/player/play', $corps);
                if (($j['error']['reason'] ?? '') === 'NO_ACTIVE_DEVICE' || $c === 404) {   // rien ne joue : on réveille le premier appareil disponible
                    [, $dv] = spotify_api('GET', 'me/player/devices');
                    $dev = $dv['devices'][0]['id'] ?? '';
                    if ($dev !== '') [$c, $j] = spotify_api('PUT', 'me/player/play', $corps, ['device_id' => $dev]);
                }
                if (!$ok($c)) return ['erreur' => spotify_erreur($c, $j)];
                $nom = $it['name'] . (isset($it['artists'][0]) ? ' — ' . $it['artists'][0]['name'] : '');
                $img = $it['album']['images'][0]['url'] ?? ($it['images'][0]['url'] ?? '');
                $FICHE = ['titre' => $it['name'], 'sous_titre' => 'Spotify · ' . ($it['artists'][0]['name'] ?? ucfirst($type)), 'resume' => '', 'points' => [],
                          'images' => $img ? [['url' => $img]] : []];
                usleep(400000); spotify_action_ecran();
                return ['joue' => $nom];
            }
            $simples = ['pause' => ['PUT', 'me/player/pause'], 'reprendre' => ['PUT', 'me/player/play'], 'suivant' => ['POST', 'me/player/next'], 'precedent' => ['POST', 'me/player/previous']];
            if (isset($simples[$act])) {
                [$c, $j] = spotify_api($simples[$act][0], $simples[$act][1]);
                if (!$ok($c)) return ['erreur' => spotify_erreur($c, $j)];
                usleep(350000); spotify_action_ecran(); return ['ok' => true];
            }
            if ($act === 'aleatoire') {
                $on = !isset($in['actif']) || !empty($in['actif']);
                [$c, $j] = spotify_api('PUT', 'me/player/shuffle', null, ['state' => $on ? 'true' : 'false']);
                return $ok($c) ? ['ok' => true, 'aleatoire' => $on] : ['erreur' => spotify_erreur($c, $j)];
            }
            if ($act === 'file') {   // « ajoute Bohemian Rhapsody à la suite »
                $qr = trim((string)($in['recherche'] ?? '')); if ($qr === '') return ['erreur' => 'quel titre ?'];
                [$c, $j] = spotify_api('GET', 'search', null, ['q' => $qr, 'type' => 'track', 'limit' => 1, 'market' => 'FR']);
                $it = $j['tracks']['items'][0] ?? null; if (!$it) return ['erreur' => "rien trouvé pour « $qr »"];
                [$c, $j] = spotify_api('POST', 'me/player/queue', null, ['uri' => $it['uri']]);
                return $ok($c) ? ['ajoute' => $it['name'] . ' — ' . ($it['artists'][0]['name'] ?? '')] : ['erreur' => spotify_erreur($c, $j)];
            }
            if ($act === 'playlists') {
                [$c, $j] = spotify_api('GET', 'me/playlists', null, ['limit' => 20]);
                if (!$ok($c)) return ['erreur' => $c === 403 || $c === 401 ? 'il faut reconnecter Spotify (« connecte Spotify ») pour voir tes playlists' : spotify_erreur($c, $j)];
                $l = array_values(array_filter($j['items'] ?? []));
                $GLOBALS['LIGNES'] = ['sous' => 'Dis « lance ma playlist … »', 'titre' => 'Mes playlists', 'lignes' => array_map(fn($p) => [(string)($p['tracks']['total'] ?? ''), $p['name']], array_slice($l, 0, 12))];
                return ['playlists' => array_column($l, 'name')];
            }
            if ($act === 'telecommande') { spotify_action_ecran(); $GLOBALS['ACTIONS'][] = ['type' => 'carte', 'quoi' => 'spotify']; return ['ok' => true, 'consigne' => 'la télécommande est à l’écran'];}
            if ($act === 'volume') { [$c, $j] = spotify_api('PUT', 'me/player/volume', null, ['volume_percent' => max(0, min(100, (int)($in['niveau'] ?? 50)))]); return $ok($c) ? ['ok' => true] : ['erreur' => spotify_erreur($c, $j)]; }
            if ($act === 'aimer') {
                [$c, $j] = spotify_api('GET', 'me/player/currently-playing');
                $id = $j['item']['id'] ?? ''; if ($id === '') return ['erreur' => 'rien ne joue en ce moment'];
                [$c, $j] = spotify_api('PUT', 'me/tracks', null, ['ids' => $id]);
                return $ok($c) ? ['ok' => true, 'ajoute_aux_titres_likes' => true] : ['erreur' => spotify_erreur($c, $j)];
            }
            if ($act === 'appareils' || $act === 'transferer') {
                [$c, $j] = spotify_api('GET', 'me/player/devices');
                if (!$ok($c)) return ['erreur' => spotify_erreur($c, $j)];
                $l = $j['devices'] ?? [];
                if ($act === 'transferer') {
                    $n = mb_strtolower(trim((string)($in['appareil'] ?? '')));
                    foreach ($l as $dv) if ($n !== '' && mb_stripos($dv['name'], $n) !== false) {
                        [$c, $j] = spotify_api('PUT', 'me/player', ['device_ids' => [$dv['id']], 'play' => true]);
                        return $ok($c) ? ['ok' => true, 'sur' => $dv['name']] : ['erreur' => spotify_erreur($c, $j)];
                    }
                    return ['erreur' => 'appareil introuvable', 'appareils' => array_column($l, 'name')];
                }
                return ['appareils' => array_map(fn($dv) => $dv['name'] . ' (' . $dv['type'] . ')' . ($dv['is_active'] ? ' — actif' : ''), $l)];
            }
            [$c, $j] = spotify_api('GET', 'me/player/currently-playing');
            if ($c === 204 || empty($j['item'])) return ['en_cours' => null, 'note' => 'rien ne joue sur Spotify'];
            spotify_action_ecran();
            if (!$ok($c)) return ['erreur' => spotify_erreur($c, $j)];
            $it = $j['item']; $img = $it['album']['images'][0]['url'] ?? '';
            $FICHE = ['titre' => $it['name'], 'sous_titre' => 'Spotify · ' . implode(', ', array_column($it['artists'] ?? [], 'name')), 'resume' => $it['album']['name'] ?? '', 'points' => [],
                      'images' => $img ? [['url' => $img]] : []];
            return ['titre' => $it['name'], 'artistes' => array_column($it['artists'] ?? [], 'name'), 'album' => $it['album']['name'] ?? '', 'en_lecture' => (bool)($j['is_playing'] ?? false)];
        case 'qualite_air':
            $g = geocoder(trim((string)($in['lieu'] ?? '')) ?: $GLOBALS['TA_VILLE']);
            if (!$g) return ['erreur' => 'lieu introuvable'];
            $url = 'https://air-quality-api.open-meteo.com/v1/air-quality?' . http_build_query(['latitude' => round($g['lat'], 3), 'longitude' => round($g['lon'], 3), 'timezone' => 'Europe/Paris',
                'current' => 'european_aqi,pm2_5,pm10,ozone,nitrogen_dioxide,alder_pollen,birch_pollen,grass_pollen,mugwort_pollen,olive_pollen,ragweed_pollen']);
            $cle = 'air_' . md5($url); $b = cache_get($cle, 1800);
            if (!$b) { [$c, $b] = http($url, [], null, 12); if ($c !== 200) return ['erreur' => "le service de qualité de l'air ne répond pas"]; cache_set($cle, $b); }
            $cur = json_decode($b, true)['current'] ?? [];
            $aqi = (int)($cur['european_aqi'] ?? 0);
            $niv = $aqi <= 20 ? 'Bonne' : ($aqi <= 40 ? 'Correcte' : ($aqi <= 60 ? 'Moyenne' : ($aqi <= 80 ? 'Mauvaise' : ($aqi <= 100 ? 'Très mauvaise' : 'Extrêmement mauvaise'))));
            $pol = [];
            foreach (['alder_pollen' => 'Aulne', 'birch_pollen' => 'Bouleau', 'grass_pollen' => 'Graminées', 'mugwort_pollen' => 'Armoise', 'olive_pollen' => 'Olivier', 'ragweed_pollen' => 'Ambroisie'] as $k => $n) {
                $v = (float)($cur[$k] ?? 0); if ($v >= 1) $pol[$n] = $v < 10 ? 'faible' : ($v < 50 ? 'moyen' : ($v < 200 ? 'élevé' : 'très élevé'));
            }
            $FICHE = ['titre' => "Air : $niv", 'sous_titre' => $g['nom'] . " · indice européen $aqi", 'images' => [], 'resume' => '',
                      'points' => array_merge([['label' => 'Particules fines', 'valeur' => round($cur['pm2_5'] ?? 0) . ' µg/m³'], ['label' => 'Ozone', 'valeur' => round($cur['ozone'] ?? 0) . ' µg/m³']],
                          $pol ? array_map(fn($n, $v) => ['label' => "Pollen $n", 'valeur' => $v], array_keys($pol), $pol) : [['label' => 'Pollens', 'valeur' => 'rien à signaler']])];
            return ['qualite' => $niv, 'indice_europeen' => $aqi, 'pm2_5' => $cur['pm2_5'] ?? null, 'pollens' => $pol ?: 'rien à signaler', 'source' => 'Open-Meteo (CAMS)'];
        case 'soleil_lune':
            $g = geocoder(trim((string)($in['lieu'] ?? '')) ?: $GLOBALS['TA_VILLE']);
            if (!$g) return ['erreur' => 'lieu introuvable'];
            $ts = strtotime((string)($in['date'] ?? 'today')) ?: time();
            $sun = date_sun_info(strtotime('12:00', $ts), $g['lat'], $g['lon']);
            $h = fn($t) => is_int($t) ? date('H:i', $t) : '—';
            $age = fmod(($ts - 947182440) / 86400, 29.530588853); if ($age < 0) $age += 29.530588853;   // nouvelle lune de référence : 6 janv. 2000
            $phases = [[1.85, 'Nouvelle lune'], [5.54, 'Premier croissant'], [9.23, 'Premier quartier'], [12.92, 'Gibbeuse croissante'], [16.61, 'Pleine lune'],
                       [20.30, 'Gibbeuse décroissante'], [23.99, 'Dernier quartier'], [27.68, 'Dernier croissant'], [30, 'Nouvelle lune']];
            foreach ($phases as [$lim, $nom]) if ($age < $lim) { $phase = $nom; break; }
            $ecl = round(50 * (1 - cos(2 * M_PI * $age / 29.530588853)));
            $jour = is_int($sun['sunrise']) && is_int($sun['sunset']) ? $sun['sunset'] - $sun['sunrise'] : 0;
            $FICHE = ['titre' => $h($sun['sunrise']) . ' → ' . $h($sun['sunset']), 'sous_titre' => 'Soleil à ' . $g['nom'] . ' · ' . date('d/m', $ts), 'images' => [], 'resume' => '',
                      'points' => [['label' => 'Durée du jour', 'valeur' => intdiv($jour, 3600) . ' h ' . sprintf('%02d', intdiv($jour % 3600, 60))],
                                   ['label' => 'Aube', 'valeur' => $h($sun['civil_twilight_begin'])], ['label' => 'Crépuscule', 'valeur' => $h($sun['civil_twilight_end'])],
                                   ['label' => 'Lune', 'valeur' => "$phase · $ecl %"]]];
            return ['lever' => $h($sun['sunrise']), 'coucher' => $h($sun['sunset']), 'duree_du_jour_min' => intdiv($jour, 60), 'lune' => $phase, 'lune_eclairee_pct' => $ecl];
        case 'velib':
            $lieu = trim((string)($in['lieu'] ?? ''));
            $p = ($lieu === '' || est_ici($lieu)) ? position_lire() : null;
            $g = $p ? ['lat' => $p['lat'], 'lon' => $p['lon'], 'nom' => 'toi'] : geocoder($lieu !== '' && !est_ici($lieu) ? $lieu : $GLOBALS['TA_VILLE']);
            if (!$g) return ['erreur' => 'lieu introuvable'];
            $base = 'https://velib-metropole-opendata.smovengo.cloud/opendata/Velib_Metropole/';
            $info = cache_get('velib_info', 86400); if (!$info) { [$c, $info] = http($base . 'station_information.json', [], null, 20); if ($c !== 200) return ['erreur' => 'Vélib ne répond pas']; cache_set('velib_info', $info); }
            $etat = cache_get('velib_etat', 60); if (!$etat) { [$c, $etat] = http($base . 'station_status.json', [], null, 20); if ($c !== 200) return ['erreur' => 'Vélib ne répond pas']; cache_set('velib_etat', $etat); }
            $st = [];
            foreach (json_decode($info, true)['data']['stations'] ?? [] as $x) {
                $dm = distance_m($g['lat'], $g['lon'], $x['lat'], $x['lon']);
                if ($dm < 1200) $st[(string)$x['station_id']] = ['nom' => $x['name'], 'm' => (int)$dm, 'lat' => $x['lat'], 'lon' => $x['lon']];
            }
            if (!$st) return ['erreur' => 'aucune station Vélib à moins de 1,2 km'];
            foreach (json_decode($etat, true)['data']['stations'] ?? [] as $x) {
                $id = (string)$x['station_id']; if (!isset($st[$id])) continue;
                $meca = 0; $elec = 0;
                foreach ($x['num_bikes_available_types'] ?? [] as $ty) { $meca += (int)($ty['mechanical'] ?? 0); $elec += (int)($ty['ebike'] ?? 0); }
                $st[$id] += ['meca' => $meca, 'elec' => $elec, 'places' => (int)($x['num_docks_available'] ?? 0), 'ouverte' => !empty($x['is_renting'])];
            }
            $st = array_values(array_filter($st, fn($x) => isset($x['meca']) && $x['ouverte']));
            usort($st, fn($a, $b) => $a['m'] <=> $b['m']);
            $st = array_slice($st, 0, 5);
            $FICHE = ['titre' => 'Vélib’ autour de ' . ($p ? 'toi' : $g['nom']), 'sous_titre' => 'vélos mécaniques · électriques · places', 'images' => [], 'resume' => '',
                      'points' => array_map(fn($x) => ['label' => $x['m'] . ' m · ' . $x['meca'] . ' méca · ' . $x['elec'] . ' élec · ' . $x['places'] . ' pl.', 'valeur' => $x['nom']], $st)];
            return ['stations' => array_map(fn($x) => $x['nom'] . ' (' . $x['m'] . ' m) : ' . $x['meca'] . ' mécaniques, ' . $x['elec'] . ' électriques, ' . $x['places'] . ' places libres', $st)];
        case 'pomodoro':
            if (!empty($in['arreter'])) { $ACTIONS[] = ['type' => 'carte', 'quoi' => 'pomodoro:stop']; return ['ok' => true, 'arrete' => true]; }
            $tr = max(5, min(90, (int)($in['travail_min'] ?? 25))); $pa = max(1, min(30, (int)($in['pause_min'] ?? 5)));
            $ACTIONS[] = ['type' => 'carte', 'quoi' => "pomodoro:$tr:$pa"];   // l'appli Pomodoro du boîtier : anneau, cycles, pauses qui s'enchaînent
            return ['ok' => true, 'travail' => "$tr min", 'pause' => "$pa min", 'consigne' => 'encourage en une phrase ; le Pomodoro enchaîne travail et pauses tout seul'];
        case 'rappel_recurrent':
            $d = agenda_lire(); $l = $d['recurrents'] ?? [];
            $act = (string)($in['action'] ?? 'voir'); $t = mb_substr(trim((string)($in['texte'] ?? '')), 0, 80);
            $noms = ['dim', 'lun', 'mar', 'mer', 'jeu', 'ven', 'sam'];
            if ($act === 'ajouter') {
                if ($t === '' || !preg_match('/^(\d{1,2})[:hH](\d{2})?$/', trim((string)($in['heure'] ?? '')), $mm)) return ['erreur' => 'il faut un texte et une heure HH:MM'];
                $jours = array_values(array_unique(array_filter(array_map('intval', (array)($in['jours'] ?? [])), fn($j) => $j >= 0 && $j <= 6))); sort($jours);
                $l[] = ['id' => nouvel_id(), 'texte' => $t, 'heure' => sprintf('%02d:%02d', min(23, (int)$mm[1]), min(59, (int)($mm[2] ?? 0))), 'jours' => $jours ?: [0, 1, 2, 3, 4, 5, 6], 'dernier' => 0];
            }
            if ($act === 'supprimer') $l = array_values(array_filter($l, fn($r) => $t === '' || mb_stripos($r['texte'], $t) === false));
            $d['recurrents'] = array_slice($l, -30); agenda_ecrire($d); $AGENDA_MAJ = true;
            $FICHE = ['titre' => 'Rappels réguliers', 'sous_titre' => count($l) . ' rappel' . (count($l) > 1 ? 's' : ''), 'images' => [], 'resume' => $l ? '' : 'Aucun rappel régulier.',
                      'points' => array_map(fn($r) => ['label' => $r['heure'] . ' · ' . (count($r['jours']) === 7 ? 'tous les jours' : implode(' ', array_map(fn($j) => $noms[$j], $r['jours']))), 'valeur' => $r['texte']], array_slice($l, 0, 6))];
            return ['rappels_reguliers' => array_map(fn($r) => $r['texte'] . ' à ' . $r['heure'] . ' (' . implode(' ', array_map(fn($j) => $noms[$j], $r['jours'])) . ')', $l)];
        case 'ne_pas_deranger':
            $act = (string)($in['action'] ?? 'activer');
            if ($act === 'desactiver') { $ACTIONS[] = ['type' => 'ndd', 'minutes' => 0]; return ['ok' => true]; }
            $min = (int)($in['minutes'] ?? 0);
            if (preg_match('/^(\d{1,2})[:hH](\d{2})?$/', trim((string)($in['jusqua'] ?? '')), $mm)) {
                $fin = strtotime(sprintf('today %02d:%02d', (int)$mm[1], (int)($mm[2] ?? 0))); if ($fin <= time()) $fin += 86400;
                $min = (int)ceil(($fin - time()) / 60);
            }
            $min = max(5, min(24 * 60, $min ?: 60));
            $ACTIONS[] = ['type' => 'ndd', 'minutes' => $min];
            return ['ok' => true, 'jusqua' => date('H:i', time() + $min * 60), 'note' => 'les réveils sonnent quand même'];
        case 'programme_tele':
            $moment = in_array($in['moment'] ?? '', ['maintenant', 'ce_soir', 'deuxieme_partie'], true) ? $in['moment'] : 'ce_soir';
            $prog = tele_programmes();
            if (!$prog) return ['erreur' => "le programme télé n'est pas disponible : utilise la recherche web"];
            $now = time(); $l = [];
            $filtre = mb_strtolower(trim((string)($in['chaine'] ?? '')));
            foreach ($prog as $ch => $ps) {
                if ($filtre !== '' && mb_stripos($ch, $filtre) === false) continue;
                $choix = null;
                foreach ($ps as $p) {
                    if ($moment === 'maintenant' && $p[0] <= $now && $p[1] > $now) { $choix = $p; break; }
                    if ($moment === 'ce_soir' && $p[0] >= strtotime('today 20:40') && $p[0] <= strtotime('today 21:45')) { $choix = $p; break; }
                    if ($moment === 'deuxieme_partie' && $p[0] >= strtotime('today 22:15') && $p[0] <= strtotime('today 23:45')) { $choix = $p; break; }
                }
                if ($filtre !== '') { foreach ($ps as $p) if ($p[1] > $now) $l[] = [$ch, $p]; break; }
                if ($choix) $l[] = [$ch, $choix];
            }
            if (!$l) return ['erreur' => 'rien trouvé pour ce moment'];
            $l = array_slice($l, 0, 18);
            $GLOBALS['LIGNES'] = ['sous' => ['maintenant' => 'En ce moment', 'ce_soir' => 'Ce soir', 'deuxieme_partie' => 'Deuxième partie de soirée'][$moment] . ' · ' . date('d/m'),
                                  'titre' => $filtre !== '' ? $l[0][0] : 'À la télé', 'lignes' => array_map(fn($x) => [($filtre !== '' ? '' : $x[0] . ' · ') . date('H:i', $x[1][0]), $x[1][2]], $l)];
            $FICHE = ['titre' => 'À la télé', 'sous_titre' => $GLOBALS['LIGNES']['sous'], 'images' => [], 'resume' => '', 'points' => [],
                      'puces' => array_map(fn($x) => $x[0] . ' ' . date('H:i', $x[1][0]) . ' — ' . $x[1][2], $l)];
            return ['programmes' => array_map(fn($x) => $x[0] . ' ' . date('H:i', $x[1][0]) . ' : ' . $x[1][2] . ($x[1][3] !== '' ? ' (' . $x[1][3] . ')' : ''), $l), 'source' => 'xmltvfr.fr'];
        case 'films_cinema':
            if ($GLOBALS['TMDB_KEY'] === '') return ['erreur' => "pas de clé TMDB dans relay.php : cherche les films à l'affiche avec la recherche web"];
            $b = cache_get('tmdb_affiche', 6 * 3600);
            if (!$b) {
                [$c, $b] = http('https://api.themoviedb.org/3/movie/now_playing?' . http_build_query(['api_key' => $GLOBALS['TMDB_KEY'], 'language' => 'fr-FR', 'region' => 'FR']), [], null, 12);
                if ($c !== 200) return ['erreur' => 'TMDB ne répond pas'];
                cache_set('tmdb_affiche', $b);
            }
            $films = array_slice(json_decode($b, true)['results'] ?? [], 0, 6);
            $INFOS = ['titre' => "À l'affiche", 'items' => array_map(fn($f) => ['categorie' => 'Cinéma', 'titre' => mb_substr($f['title'], 0, 140),
                'resume' => mb_substr(($f['vote_average'] ? 'Note ' . number_format($f['vote_average'], 1, ',', '') . '/10. ' : '') . ($f['overview'] ?? ''), 0, 320), 'source' => 'TMDB',
                'image' => !empty($f['poster_path']) ? ['url' => 'https://image.tmdb.org/t/p/w500' . $f['poster_path']] : null], $films)];
            return ['films' => array_map(fn($f) => $f['title'] . ' (sortie ' . date('d/m', strtotime($f['release_date'])) . ', note ' . $f['vote_average'] . ')', $films),
                    'note' => 'pour les horaires des séances près de chez lui, utilise la recherche web', 'source' => 'TMDB (themoviedb.org)'];
        case 'direction':
            $p = position_lire();
            $dep = trim((string)($in['depuis'] ?? ''));
            $A = $dep !== '' && !est_ici($dep) ? geocoder($dep) : ($p ? ['lat' => $p['lat'], 'lon' => $p['lon'], 'nom' => 'toi'] : geocoder($GLOBALS['TA_VILLE']));
            $v = trim((string)($in['vers'] ?? ''));
            $B = null;
            foreach (reperes_lire() as $r) if (mb_strtolower($r['nom']) === mb_strtolower($v)) $B = ['lat' => $r['lat'], 'lon' => $r['lon'], 'nom' => $r['nom']];
            $B ??= geocoder($v);
            if (!$A || !$B) return ['erreur' => 'lieu introuvable'];
            $r = M_PI / 180;
            $y = sin(($B['lon'] - $A['lon']) * $r) * cos($B['lat'] * $r);
            $x = cos($A['lat'] * $r) * sin($B['lat'] * $r) - sin($A['lat'] * $r) * cos($B['lat'] * $r) * cos(($B['lon'] - $A['lon']) * $r);
            $cap = (int)round(fmod(atan2($y, $x) / $r + 360, 360));
            $dirs = ['nord', 'nord-est', 'est', 'sud-est', 'sud', 'sud-ouest', 'ouest', 'nord-ouest'];
            $dir = $dirs[(int)round($cap / 45) % 8];
            $m = distance_m($A['lat'], $A['lon'], $B['lat'], $B['lon']);
            $dist = $m < 1000 ? round($m / 10) * 10 . ' m' : str_replace('.', ',', (string)round($m / 1000, $m < 20000 ? 1 : 0)) . ' km';
            $GLOBALS['BOUSSOLE'] = ['vers' => mb_substr($B['nom'], 0, 30), 'cap' => $cap, 'dist' => $dist, 'dir' => $dir, 'depuis' => $A['nom']];
            $FICHE = ['titre' => $dist, 'sous_titre' => 'Vers ' . $B['nom'], 'images' => [], 'points' => [], 'resume' => "Direction : $dir ($cap°) depuis " . $A['nom'] . '.'];
            return ['distance' => $dist, 'direction' => $dir, 'cap_degres' => $cap, 'depuis' => $A['nom'],
                    'note' => "le boîtier n'a pas de vrai capteur de nord : la flèche suppose que le haut de l'écran pointe vers le nord"];
        case 'dictee':
            $d = agenda_lire(); $act = (string)($in['action'] ?? 'lire');
            if ($act === 'nouvelle') {
                $txt = mb_substr(trim((string)($in['texte'] ?? '')), 0, 1200);
                if ($txt === '') return ['erreur' => 'écris le texte de la dictée'];
                $d['dictee'] = ['texte' => $txt, 'titre' => mb_substr(trim((string)($in['titre'] ?? 'Dictée')), 0, 40)]; agenda_ecrire($d);
                $GLOBALS['DEBIT'] = 0.8;
                return ['phrases' => preg_split('/(?<=[.!?])\s+/u', $txt), 'consigne' => "lis d'abord le texte en entier une fois, puis propose de le dicter groupe de mots par groupe de mots (dis la ponctuation : virgule, point). Appelle dictee action lire avant chaque passage lu, pour que la voix ralentisse."];
            }
            if ($act === 'lire') { $GLOBALS['DEBIT'] = 0.8; return ['ok' => true]; }
            $D = $d['dictee'] ?? null;
            if (!$D) return ['erreur' => 'aucune dictée en cours'];
            $phr = preg_split('/(?<=[.!?])\s+/u', $D['texte']);
            $FICHE = ['titre' => 'Correction', 'sous_titre' => $D['titre'], 'images' => [], 'points' => [], 'resume' => $D['texte'], 'puces' => $phr];
            return ['texte' => $D['texte'], 'consigne' => "montre la correction et propose de relire les mots difficiles (accords, accents)"];
        case 'seance_sport':
            $type = in_array($in['type'] ?? '', ['abdos', 'cardio', 'etirements', 'jambes', 'bras', 'complet', 'reveil'], true) ? $in['type'] : 'complet';
            $min = max(3, min(25, (int)($in['minutes'] ?? 8)));
            $facile = ($in['niveau'] ?? 'moyen') === 'facile';
            $E = [
                'abdos' => [['Gainage sur les coudes', 'Dos bien droit, ventre serré'], ['Crunchs', 'Le menton loin de la poitrine'], ['Gainage sur le côté droit', 'Hanche haute'], ['Gainage sur le côté gauche', 'Hanche haute'], ['Relevés de jambes', 'Le bas du dos collé au sol'], ['Mountain climbers', 'Genoux vers la poitrine, sans sauter'], ['Bicyclette', 'Coude vers le genou opposé']],
                'cardio' => [['Jumping jacks', 'Bras et jambes en même temps'], ['Montées de genoux', 'Sur place, genoux hauts'], ['Talons-fesses', 'Les talons touchent les fesses'], ['Pas chassés', 'De gauche à droite'], ['Squats sautés', 'Atterris en douceur'], ['Boxe dans le vide', 'Poings rapides, garde haute']],
                'jambes' => [['Squats', 'Les genoux ne dépassent pas les pieds'], ['Fentes avant', 'Une jambe puis l\'autre'], ['Chaise contre le mur', 'Cuisses à l\'horizontale'], ['Montées sur la pointe des pieds', 'Lentement'], ['Pont fessier', 'Serre les fesses en haut'], ['Fentes sur le côté', 'Le dos reste droit']],
                'bras' => [['Pompes', 'Sur les genoux si c\'est trop dur'], ['Dips sur une chaise', 'Une chaise bien stable'], ['Cercles de bras', 'Petits cercles, bras tendus'], ['Gainage bras tendus', 'Le corps bien aligné'], ['Pompes larges', 'Mains plus écartées']],
                'etirements' => [['Étirement des bras', 'Tire doucement le coude'], ['Étirement du dos', 'Penche-toi en avant, sans forcer'], ['Étirement des cuisses', 'Attrape ton pied, change à mi-temps'], ['Rotation des épaules', 'Lentement'], ['Étirement du cou', 'Penche la tête de chaque côté'], ['Respiration profonde', 'Inspire 4 s, expire 6 s']],
                'reveil' => [['Grand étirement', 'Bras vers le ciel'], ['Rotation des épaules', 'En avant puis en arrière'], ['Montées de genoux', 'Doucement'], ['Squats lents', 'Sans forcer'], ['Respiration profonde', 'Inspire 4 s, expire 6 s']],
            ];
            $liste = $type === 'complet' ? array_merge($E['cardio'], $E['jambes'], $E['abdos'], $E['bras']) : $E[$type];
            if ($type === 'complet') shuffle($liste);
            $sec = $type === 'etirements' || $type === 'reveil' ? 40 : ($facile ? 25 : 35); $repos = $type === 'etirements' ? 5 : ($facile ? 20 : 15);
            $nb = max(3, min(30, (int)round($min * 60 / ($sec + $repos))));
            $exos = []; for ($i = 0; $i < $nb; $i++) { $e = $liste[$i % count($liste)]; $exos[] = ['nom' => $e[0], 'sec' => $sec, 'conseil' => $e[1]]; }
            $ACTIONS[] = ['type' => 'sport', 'exos' => $exos, 'repos' => $repos];
            $FICHE = ['titre' => 'Séance ' . $type, 'sous_titre' => "$nb exercices · $sec s · repos $repos s", 'images' => [], 'resume' => '', 'points' => [], 'puces' => array_map(fn($e) => $e['nom'], $exos)];
            return ['exercices' => array_column($exos, 'nom'), 'duree_min' => round($nb * ($sec + $repos) / 60), 'consigne' => "annonce la séance en une phrase motivante : le boîtier la déroule tout seul avec un minuteur et annonce chaque exercice"];
        case 'defi_du_jour':
            $d = agenda_lire(); $D = $d['defi'] ?? ['serie' => 0, 'record' => 0, 'jour' => '', 'dernier_reussi' => ''];
            $auj = date('Y-m-d'); $act = (string)($in['action'] ?? 'voir');
            if ($act === 'creer') {
                $D = array_merge($D, ['jour' => $auj, 'type' => mb_substr((string)($in['type'] ?? 'énigme'), 0, 20), 'question' => mb_substr(trim((string)($in['question'] ?? '')), 0, 220),
                                      'reponse' => mb_substr(trim((string)($in['reponse'] ?? '')), 0, 120), 'indice' => mb_substr(trim((string)($in['indice'] ?? '')), 0, 120), 'fini' => false]);
            } elseif (($D['jour'] ?? '') !== $auj) {
                $types = ['mot mystère', 'calcul mental', 'énigme', 'culture générale', 'anglais', 'logique', 'devinette'];
                return ['defi' => null, 'consigne' => "pas encore de défi aujourd'hui : invente-en un de type « " . $types[(int)date('z') % count($types)] . " » (court, faisable en 1 minute, réponse unique), puis appelle defi_du_jour action creer",
                        'serie' => $D['serie']];
            }
            if ($act === 'repondre' && empty($D['fini'])) {
                $D['fini'] = true;
                if (!empty($in['reussi'])) { $D['serie'] = ($D['dernier_reussi'] === date('Y-m-d', strtotime('yesterday'))) ? $D['serie'] + 1 : 1; $D['dernier_reussi'] = $auj; $D['record'] = max($D['record'], $D['serie']); }
                else $D['serie'] = 0;
            }
            $d['defi'] = $D; agenda_ecrire($d);
            $fini = !empty($D['fini']);
            $JEU = ['titre' => 'Défi du jour · ' . $D['type'], 'texte' => $D['question'], 'choix' => [], 'score' => 'série ' . $D['serie'] . ' j · record ' . $D['record'],
                    'info' => $fini ? 'Réponse : ' . $D['reponse'] : ($D['indice'] !== '' ? 'Indice si besoin : demande-le' : 'Dis ta réponse'), 'fini' => true, 'secret' => ''];
            return ['question' => $D['question'], 'reponse_secrete' => $fini ? $D['reponse'] : '(ne la dis pas avant sa réponse) ' . $D['reponse'], 'indice' => $D['indice'],
                    'deja_joue' => $fini, 'serie' => $D['serie'], 'record' => $D['record'],
                    'consigne' => $fini ? '' : "pose le défi ; quand il répond, appelle defi_du_jour action repondre avec reussi=true ou false (sois indulgent sur l'orthographe)"];
        case 'cadeaux':
            $d = agenda_lire(); $l = $d['cadeaux'] ?? [];
            $act = (string)($in['action'] ?? 'voir'); $pers = mb_substr(trim((string)($in['personne'] ?? '')), 0, 30); $idee = mb_substr(trim((string)($in['idee'] ?? '')), 0, 80);
            if ($act === 'ajouter' && $pers !== '' && $idee !== '') $l[] = ['id' => nouvel_id(), 'personne' => $pers, 'idee' => $idee, 'prix' => mb_substr(trim((string)($in['prix'] ?? '')), 0, 15), 'offert' => false];
            if ($act === 'offert' || $act === 'supprimer')
                foreach ($l as $k => $x) if (($pers === '' || mb_strtolower($x['personne']) === mb_strtolower($pers)) && ($idee === '' || mb_stripos($x['idee'], $idee) !== false)) {
                    if ($act === 'offert') $l[$k]['offert'] = true; else unset($l[$k]);
                }
            $l = array_values($l); $d['cadeaux'] = array_slice($l, -100); agenda_ecrire($d);
            $vue = array_values(array_filter($l, fn($x) => $pers === '' || mb_strtolower($x['personne']) === mb_strtolower($pers)));
            $FICHE = ['titre' => $pers !== '' ? "Cadeaux pour $pers" : 'Idées de cadeaux', 'sous_titre' => count(array_filter($vue, fn($x) => !$x['offert'])) . ' idée(s) à offrir', 'images' => [], 'resume' => $vue ? '' : 'Aucune idée pour l’instant.',
                      'points' => array_map(fn($x) => ['label' => implode(' · ', array_filter([$pers === '' ? $x['personne'] : '', $x['offert'] ? 'offert' : '', $x['prix']])), 'valeur' => $x['idee']], array_slice($vue, 0, 6))];
            if (count($vue) > 6) $FICHE['puces'] = array_map(fn($x) => $x['personne'] . ' : ' . $x['idee'] . ($x['offert'] ? ' (offert)' : ''), $vue);
            return ['idees' => array_map(fn($x) => $x['personne'] . ' : ' . $x['idee'] . ($x['offert'] ? ' (déjà offert)' : ''), $vue)];
        case 'depenses':
            $d = agenda_lire(); $l = $d['depenses'] ?? [];
            $act = (string)($in['action'] ?? 'voir');
            $cats = ['courses', 'restaurant', 'transport', 'loisirs', 'vêtements', 'maison', 'santé', 'abonnements', 'cadeaux', 'autre'];
            if ($act === 'ajouter') {
                $m = round(abs((float)($in['montant'] ?? 0)), 2); if ($m <= 0) return ['erreur' => 'montant manquant'];
                $cat = mb_strtolower(trim((string)($in['categorie'] ?? 'autre'))); if (!in_array($cat, $cats, true)) $cat = 'autre';
                $l[] = ['date' => date('Y-m-d'), 'montant' => $m, 'categorie' => $cat, 'motif' => mb_substr(trim((string)($in['motif'] ?? '')), 0, 40)];
            }
            if ($act === 'annuler_derniere') array_pop($l);
            $l = array_values(array_filter($l, fn($x) => $x['date'] >= date('Y-m-01', strtotime('-12 months'))));
            $d['depenses'] = $l; agenda_ecrire($d);
            $mois = preg_match('/^\d{4}-\d{2}$/', (string)($in['mois'] ?? '')) ? $in['mois'] : date('Y-m');
            $sel = array_filter($l, fn($x) => str_starts_with($x['date'], $mois));
            $par = []; foreach ($sel as $x) $par[$x['categorie']] = ($par[$x['categorie']] ?? 0) + $x['montant'];
            arsort($par); $tot = array_sum($par);
            $moisPrec = array_sum(array_column(array_filter($l, fn($x) => str_starts_with($x['date'], date('Y-m', strtotime($mois . '-01 -1 month')))), 'montant'));
            $e = fn($v) => number_format($v, 2, ',', ' ') . ' €';
            $noms = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
            $GLOBALS['BARRES'] = ['sous' => 'Dépenses de ' . $noms[(int)substr($mois, 5)], 'titre' => $e($tot),
                'barres' => array_map(fn($k, $v) => [ucfirst($k), $e($v), $tot > 0 ? (int)round(1000 * $v / max($par)) : 0], array_keys($par), $par),
                'note' => $moisPrec > 0 ? 'Mois d’avant : ' . $e($moisPrec) : ''];
            $FICHE = ['titre' => $e($tot), 'sous_titre' => 'Dépenses de ' . $noms[(int)substr($mois, 5)], 'images' => [], 'resume' => $par ? '' : 'Aucune dépense notée ce mois-ci.',
                      'points' => array_map(fn($k, $v) => ['label' => ucfirst($k), 'valeur' => $e($v)], array_keys(array_slice($par, 0, 6, true)), array_slice($par, 0, 6, true))];
            return ['mois' => $mois, 'total' => round($tot, 2), 'par_categorie' => $par, 'mois_precedent' => round($moisPrec, 2), 'nb' => count($sel)];
        case 'horaires_magasin':
            $nom = trim((string)($in['magasin'] ?? ''));
            if ($nom === '') return ['erreur' => 'quel magasin ?'];
            $p = position_lire();
            $prs = $p ? ['lat' => $p['lat'], 'lon' => $p['lon']] : geocoder(trim((string)($in['lieu'] ?? '')) ?: $GLOBALS['TA_VILLE']);
            if (!$prs) return ['erreur' => 'lieu introuvable'];
            $vb = ($prs['lon'] - 0.06) . ',' . ($prs['lat'] + 0.04) . ',' . ($prs['lon'] + 0.06) . ',' . ($prs['lat'] - 0.04);
            $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query(['q' => $nom, 'format' => 'jsonv2', 'extratags' => 1, 'limit' => 8, 'viewbox' => $vb, 'bounded' => 1, 'accept-language' => 'fr']);
            $b = cache_get('mag_' . md5($url), 86400);
            if (!$b) { [$c, $b] = http($url, [], null, 12); if ($c !== 200) return ['erreur' => 'recherche impossible']; cache_set('mag_' . md5($url), $b); }
            $res = [];
            foreach (json_decode($b, true) ?: [] as $r) {
                $oh = $r['extratags']['opening_hours'] ?? '';
                $m = distance_m($prs['lat'], $prs['lon'], (float)$r['lat'], (float)$r['lon']);
                $res[] = ['nom' => $r['name'] ?: $nom, 'adresse' => mb_substr(preg_replace('/, (Île-de-France|France métropolitaine|France).*$/u', '', $r['display_name']), 0, 90), 'horaires' => $oh, 'm' => (int)$m, 'etat' => horaires_etat($oh)];
            }
            usort($res, fn($a, $b) => $a['m'] <=> $b['m']);
            $res = array_slice($res, 0, 4);
            if (!$res) return ['erreur' => "aucun « $nom » trouvé à moins de 4 km : essaie avec la recherche web"];
            $FICHE = ['titre' => $res[0]['nom'], 'sous_titre' => $res[0]['etat'] ?: 'horaires inconnus', 'images' => [], 'resume' => '',
                      'points' => array_map(fn($x) => ['label' => ($x['m'] < 1000 ? $x['m'] . ' m' : round($x['m'] / 1000, 1) . ' km') . ' · ' . ($x['etat'] ?: 'horaires inconnus'), 'valeur' => $x['adresse']], $res)];
            return ['magasins' => $res, 'maintenant' => date('l H:i'), 'source' => 'OpenStreetMap (les horaires peuvent dater : dis-le s\'ils manquent)'];
        case 'code_route':
            $d = agenda_lire(); $S = $d['code_route'] ?? ['questions' => 0, 'bonnes' => 0, 'series' => []];
            $act = (string)($in['action'] ?? 'voir');
            if ($act === 'resultat') { $S['questions']++; if (!empty($in['bonne'])) $S['bonnes']++; }
            if ($act === 'fin_serie') { $S['series'][] = ['date' => date('d/m'), 'score' => (int)($in['score'] ?? 0), 'sur' => (int)($in['sur'] ?? 10)]; $S['series'] = array_slice($S['series'], -20); }
            $d['code_route'] = $S; agenda_ecrire($d);
            $pct = $S['questions'] ? round(100 * $S['bonnes'] / $S['questions']) : 0;
            if ($act === 'voir') $FICHE = ['titre' => "Code : $pct %", 'sous_titre' => $S['questions'] . ' questions faites', 'images' => [], 'resume' => 'À l’examen, il faut 35 bonnes réponses sur 40.',
                'points' => array_map(fn($x) => ['label' => $x['date'], 'valeur' => $x['score'] . ' / ' . $x['sur']], array_slice(array_reverse($S['series']), 0, 6))];
            return ['reussite_pct' => $pct, 'questions' => $S['questions'], 'dernieres_series' => array_slice($S['series'], -5),
                    'consigne' => "pour s'entraîner : pose 10 questions une par une avec afficher_jeu (2 à 4 choix, comme à l'examen : priorités, vitesses, distances de sécurité, signalisation décrite en mots, alcool, sécurité, éco-conduite), "
                                . "des règles françaises à jour et sûres ; après chaque réponse appelle code_route action resultat (bonne) et explique en une phrase ; à la fin, action fin_serie (score, sur)."];
        case 'menu_semaine':
            $d = agenda_lire(); $act = (string)($in['action'] ?? 'voir');
            if ($act === 'creer') {
                $jours = [];
                foreach (array_slice((array)($in['jours'] ?? []), 0, 7) as $j) $jours[] = ['jour' => mb_substr(trim((string)($j['jour'] ?? '')), 0, 12), 'plat' => mb_substr(trim((string)($j['plat'] ?? '')), 0, 60)];
                $d['menu'] = ['semaine' => date('d/m'), 'jours' => $jours];
                $ajoutes = [];
                if (!empty($in['ajouter_aux_courses'])) {
                    $l = $d['courses'] ?? [];
                    foreach (array_slice((array)($in['ingredients'] ?? []), 0, 40) as $x) {
                        $x = mb_substr(trim((string)$x), 0, 40);
                        if ($x !== '' && !in_array(mb_strtolower($x), array_map('mb_strtolower', $l), true)) { $l[] = $x; $ajoutes[] = $x; }
                    }
                    $d['courses'] = array_slice($l, 0, 60);
                }
                agenda_ecrire($d);
            }
            $M = $d['menu'] ?? null;
            if (!$M) return ['menu' => null, 'consigne' => 'aucun menu : propose 7 dîners variés et équilibrés (de saison, simples), puis appelle menu_semaine action creer avec les ingrédients principaux'];
            $GLOBALS['LIGNES'] = ['sous' => 'Semaine du ' . $M['semaine'], 'titre' => 'Menu de la semaine', 'lignes' => array_map(fn($j) => [$j['jour'], $j['plat']], $M['jours'])];
            $FICHE = ['titre' => 'Menu de la semaine', 'sous_titre' => 'Semaine du ' . $M['semaine'], 'images' => [], 'resume' => '', 'points' => array_map(fn($j) => ['label' => $j['jour'], 'valeur' => $j['plat']], array_slice($M['jours'], 0, 6))];
            return ['menu' => array_map(fn($j) => $j['jour'] . ' : ' . $j['plat'], $M['jours']), 'ajoutes_aux_courses' => $ajoutes ?? []];
        case 'actualites':
            $flux = ['une' => 'titres', 'france' => 'france', 'monde' => 'monde', 'sport' => 'sports', 'sciences' => 'sciences', 'culture' => 'culture', 'economie' => 'economie', 'tech' => 'internet'];
            $th = $flux[$in['theme'] ?? 'une'] ?? 'titres';
            $cle = 'actu_' . $th; $b = cache_get($cle, 900);
            if (!$b) { [$c, $b] = http("https://www.francetvinfo.fr/$th.rss", [], null, 12); if ($c !== 200) return ['erreur' => "le flux d'actualités ne répond pas : utilise la recherche web"]; cache_set($cle, $b); }
            $x = @simplexml_load_string((string)$b);
            if (!$x) return ['erreur' => 'flux illisible : utilise la recherche web'];
            $l = [];
            foreach ($x->channel->item as $it) {
                $l[] = ['titre' => trim((string)$it->title), 'resume' => mb_substr(trim(strip_tags((string)$it->description)), 0, 300), 'date' => date('H:i', strtotime((string)$it->pubDate))];
                if (count($l) >= 8) break;
            }
            return ['source' => 'franceinfo', 'infos' => $l,
                    'consigne' => "choisis les 5 infos les plus importantes, raconte-les en 1 minute (une ou deux phrases chacune, sans jargon), et appelle afficher_infos avec ces 5 infos (catégorie, titre, résumé, source franceinfo, et une recherche d'image Wikimedia parlante : un lieu, une personne publique, un objet)"];
        case 'checklist_depart':
            $d = agenda_lire(); $act = (string)($in['action'] ?? 'voir');
            $C = $d['depart'] ?? ['objets' => ['Clés', 'Téléphone', 'Portefeuille', 'Carte de transport']];
            if (!empty($in['objets'])) $C['objets'] = array_values(array_filter(array_map(fn($o) => mb_substr(trim((string)$o), 0, 30), (array)$in['objets'])));
            if ($act === 'regler') {
                if (!preg_match('/^(\d{1,2})[:hH](\d{2})?$/', trim((string)($in['heure'] ?? '')), $mm)) return ['erreur' => 'heure HH:MM'];
                $jours = array_values(array_unique(array_filter(array_map('intval', (array)($in['jours'] ?? [1, 2, 3, 4, 5])), fn($j) => $j >= 0 && $j <= 6)));
                $d['recurrents'] = array_values(array_filter($d['recurrents'] ?? [], fn($r) => !str_starts_with($r['texte'], '>Montre ma liste avant de partir')));
                $d['recurrents'][] = ['id' => nouvel_id(), 'texte' => '>Montre ma liste avant de partir', 'heure' => sprintf('%02d:%02d', (int)$mm[1], (int)($mm[2] ?? 0)), 'jours' => $jours ?: [1, 2, 3, 4, 5], 'dernier' => 0];
                $C['heure'] = sprintf('%02d:%02d', (int)$mm[1], (int)($mm[2] ?? 0));
                $AGENDA_MAJ = true;
            }
            if ($act === 'arreter') { $d['recurrents'] = array_values(array_filter($d['recurrents'] ?? [], fn($r) => !str_starts_with($r['texte'], '>Montre ma liste avant de partir'))); unset($C['heure']); $AGENDA_MAJ = true; }
            $d['depart'] = $C; agenda_ecrire($d);
            // la liste du jour : objets + affaires de l'emploi du temps + parapluie s'il pleut
            $objets = $C['objets'];
            $edt = $d['edt'][(int)date('w')] ?? [];
            if ($edt && (int)date('H') < 12) $objets[] = 'Affaires de ' . implode(', ', array_slice(array_unique(array_column($edt, 'matiere')), 0, 4));
            $m = meteo($GLOBALS['TA_VILLE'], 1); $meteo = '';
            if (empty($m['erreur'])) {
                $pluie = (int)($m['jours']['precipitation_probability_max'][0] ?? 0); $tmin = round($m['jours']['temperature_2m_min'][0] ?? 10);
                if ($pluie >= 40) $objets[] = "Parapluie ($pluie % de pluie)";
                if ($tmin <= 5) $objets[] = "Manteau chaud ($tmin° ce matin)";
                $meteo = round($m['actuel']['temperature_2m'] ?? 0) . '°, pluie ' . $pluie . ' %';
            }
            $GLOBALS['CHECKLIST'] = ['sous' => 'Avant de partir' . ($meteo !== '' ? ' · ' . $meteo : ''), 'objets' => $objets];
            return ['liste' => $objets, 'meteo' => $meteo, 'heure_auto' => $C['heure'] ?? 'pas réglée', 'consigne' => 'dis la liste rapidement en une phrase, et la météo si elle compte'];
        case 'pauses_ecran':
            $act = (string)($in['action'] ?? 'lancer');
            $min = max(10, min(120, (int)($in['toutes_les_min'] ?? 45)));
            $ACTIONS[] = ['type' => 'pauses', 'minutes' => $act === 'arreter' ? 0 : $min, 'heures' => max(1, min(8, (int)($in['pendant_heures'] ?? 3)))];
            return ['ok' => true, 'toutes_les' => "$min min", 'consigne' => 'confirme en une phrase'];
        case 'mode_ecole':
            $min = (int)($in['minutes'] ?? 0);
            if (preg_match('/^(\d{1,2})[:hH](\d{2})?$/', trim((string)($in['jusqua'] ?? '')), $mm)) {
                $fin = strtotime(sprintf('today %02d:%02d', (int)$mm[1], (int)($mm[2] ?? 0))); if ($fin <= time()) $fin += 86400;
                $min = (int)ceil(($fin - time()) / 60);
            }
            if ($min <= 0) { $fin = strtotime('today 17:00'); $min = $fin > time() ? (int)ceil(($fin - time()) / 60) : 240; }
            $min = max(10, min(24 * 60, $min));
            $ACTIONS[] = ['type' => 'ecole', 'minutes' => $min];
            return ['ok' => true, 'jusqua' => date('H:i', time() + $min * 60),
                    'consigne' => "dis en une phrase courte « Mode école jusqu'à … : je m'éteins et je ne dis plus rien. Bonne journée ! » et précise qu'un appui long de 3 secondes sur BOOT le rallume"];
        case 'mode_invite':
            $ACTIONS[] = ['type' => 'invite', 'actif' => true];
            return ['ok' => true, 'consigne' => "présente-toi chaleureusement aux invités en 2 phrases ; précise que le mode s'arrête par un appui long sur le bouton BOOT"];
        case 'habitudes':
            $d = agenda_lire(); $l = $d['habitudes'] ?? [];
            $act = (string)($in['action'] ?? 'voir'); $nom = mb_substr(trim((string)($in['nom'] ?? '')), 0, 40);
            $trouve = function ($n) use (&$l) { foreach ($l as $k => $h) if (mb_strtolower($h['nom']) === mb_strtolower($n) || ($n !== '' && mb_stripos($h['nom'], $n) !== false)) return $k; return -1; };
            if ($act === 'ajouter' && $nom !== '' && $trouve($nom) < 0) $l[] = ['id' => nouvel_id(), 'nom' => $nom, 'objectif' => mb_substr(trim((string)($in['objectif'] ?? '')), 0, 30), 'faits' => []];
            if (in_array($act, ['cocher', 'decocher', 'supprimer'], true)) {
                $k = $trouve($nom); if ($k < 0) return ['erreur' => 'habitude introuvable', 'habitudes' => array_column($l, 'nom')];
                $jour = date('Y-m-d', strtotime((string)($in['jour'] ?? 'today')) ?: time());
                if ($act === 'cocher') $l[$k]['faits'] = array_values(array_unique(array_merge($l[$k]['faits'], [$jour])));
                if ($act === 'decocher') $l[$k]['faits'] = array_values(array_diff($l[$k]['faits'], [$jour]));
                if ($act === 'supprimer') { array_splice($l, $k, 1); }
            }
            foreach ($l as &$h) { $h['faits'] = array_values(array_filter($h['faits'], fn($j) => $j >= date('Y-m-d', strtotime('-120 days')))); }
            unset($h);
            $d['habitudes'] = array_slice($l, 0, 12); agenda_ecrire($d);
            $GLOBALS['HABITUDES'] = true;
            return ['habitudes' => array_map(fn($h) => $h['nom'] . ' : série de ' . habitude_serie($h['faits']) . ' jour(s), ' . (in_array(date('Y-m-d'), $h['faits'], true) ? 'fait aujourd’hui' : 'pas encore fait aujourd’hui'), $l)];
        case 'pendu':
            $d = agenda_lire(); $P = $d['pendu'] ?? null; $act = (string)($in['action'] ?? 'voir');
            $norm = fn($t) => strtr(mb_strtoupper($t), ['À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ç' => 'C', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Î' => 'I', 'Ï' => 'I', 'Ô' => 'O', 'Ö' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Œ' => 'OE']);
            if ($act === 'nouveau') {
                $mot = $norm(trim((string)($in['mot'] ?? '')));
                if (!preg_match('/^[A-Z][A-Z \-]{2,24}$/', $mot)) return ['erreur' => 'choisis un mot de 3 à 25 lettres, sans chiffres'];
                $P = ['mot' => $mot, 'theme' => mb_substr(trim((string)($in['theme'] ?? '')), 0, 30), 'trouvees' => [], 'ratees' => [], 'fini' => ''];
            }
            if (!$P) return ['erreur' => 'pas de partie : choisis un mot (adapté à son âge, selon le thème demandé) et appelle pendu action nouveau'];
            $mot = $P['mot'];
            if ($act === 'lettre' && $P['fini'] === '') {
                $l = mb_substr($norm(trim((string)($in['lettre'] ?? ''))), 0, 1);
                if ($l === '' || !ctype_alpha($l)) return ['erreur' => 'une seule lettre'];
                if (in_array($l, $P['trouvees'], true) || in_array($l, $P['ratees'], true)) $deja = true;
                elseif (str_contains($mot, $l)) $P['trouvees'][] = $l; else $P['ratees'][] = $l;
            }
            if ($act === 'mot' && $P['fini'] === '') {
                if ($norm(trim((string)($in['mot'] ?? ''))) === $mot) $P['trouvees'] = array_values(array_unique(str_split(preg_replace('/[^A-Z]/', '', $mot))));
                else $P['ratees'][] = '?';
            }
            $masque = implode(' ', array_map(fn($c) => ctype_alpha($c) ? (in_array($c, $P['trouvees'], true) ? $c : '_') : ($c === ' ' ? ' ' : $c), str_split($mot)));
            $err = count($P['ratees']);
            if ($P['fini'] === '' && !str_contains($masque, '_')) $P['fini'] = 'gagne';
            if ($P['fini'] === '' && $err >= 7) $P['fini'] = 'perdu';
            $d['pendu'] = $P; agenda_ecrire($d);
            $GLOBALS['PENDU'] = ['masque' => $P['fini'] === 'perdu' ? implode(' ', str_split($mot)) : $masque, 'erreurs' => $err, 'ratees' => $P['ratees'], 'theme' => $P['theme'], 'fini' => $P['fini']];
            $FICHE = ['titre' => $GLOBALS['PENDU']['masque'], 'sous_titre' => 'Pendu' . ($P['theme'] !== '' ? ' · ' . $P['theme'] : ''), 'images' => [], 'points' => [],
                      'resume' => 'Erreurs : ' . ($P['ratees'] ? implode(' ', $P['ratees']) : 'aucune') . " ($err/7)"];
            return ['mot_cache' => $masque, 'erreurs' => $err, 'lettres_ratees' => $P['ratees'], 'deja_proposee' => $deja ?? false, 'resultat' => $P['fini'] ?: 'en cours',
                    'mot_secret' => $P['fini'] !== '' ? $mot : '(ne le dis pas) ' . $mot,
                    'consigne' => $P['fini'] === '' ? "dis juste si la lettre est dans le mot, en une phrase, puis [suite]" : "félicite ou console, donne le mot et propose une revanche"];
        case 'corvees':
            $d = agenda_lire(); $C = $d['corvees'] ?? ['membres' => [], 'taches' => [], 'points' => []];
            $act = (string)($in['action'] ?? 'voir');
            if ($act === 'definir') {
                if (!empty($in['membres'])) $C['membres'] = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 20), (array)$in['membres'])));
                if (!empty($in['taches'])) $C['taches'] = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 30), (array)$in['taches'])));
            }
            if (!$C['membres'] || !$C['taches']) { $d['corvees'] = $C; agenda_ecrire($d); return ['erreur' => 'il faut les membres de la famille et la liste des corvées (action definir)']; }
            $sem = (int)date('W'); $nm = count($C['membres']);
            $qui = [];
            foreach ($C['taches'] as $i => $t) $qui[$t] = $C['membres'][($i + $sem) % $nm];   // ça tourne chaque lundi
            if ($act === 'fait') {
                $p = mb_strtolower(trim((string)($in['personne'] ?? '')));
                foreach ($C['membres'] as $m) if (mb_strtolower($m) === $p) $C['points'][$m] = ($C['points'][$m] ?? 0) + max(1, min(5, (int)($in['points'] ?? 1)));
            }
            if ($act === 'remise_a_zero') $C['points'] = [];
            $d['corvees'] = $C; agenda_ecrire($d);
            arsort($C['points']);
            $GLOBALS['LIGNES'] = ['sous' => 'Semaine ' . $sem . ($C['points'] ? ' · en tête : ' . array_key_first($C['points']) : ''), 'titre' => 'Les corvées',
                'lignes' => array_merge(array_map(fn($t, $m) => [$m, $t], array_keys($qui), $qui), array_map(fn($m, $p) => ['Points', "$m : $p"], array_keys($C['points']), $C['points']))];
            $FICHE = ['titre' => 'Les corvées', 'sous_titre' => 'Semaine ' . $sem, 'images' => [], 'resume' => '', 'points' => array_map(fn($t, $m) => ['label' => $m, 'valeur' => $t], array_keys($qui), $qui)];
            return ['cette_semaine' => $qui, 'points' => $C['points'], 'note' => 'les corvées tournent tous les lundis'];
        case 'journal':
            $d = agenda_lire(); $J = $d['journal'] ?? []; $act = (string)($in['action'] ?? 'relire');
            if ($act === 'ecrire') {
                $t = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 140), (array)($in['moments'] ?? []))));
                if (!$t) return ['erreur' => 'rien à écrire'];
                $J[date('Y-m-d')] = array_slice(array_merge($J[date('Y-m-d')] ?? [], $t), 0, 6);
                ksort($J); $J = array_slice($J, -366, null, true);
                $d['journal'] = $J; agenda_ecrire($d);
            }
            $jour = $act === 'ecrire' ? date('Y-m-d') : (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['date'] ?? '')) ? $in['date'] : null);
            if (!$jour && $act === 'hasard' && $J) $jour = array_rand($J);
            if (!$jour) $jour = array_key_last($J) ?? date('Y-m-d');
            $e = $J[$jour] ?? [];
            $mois = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
            $FICHE = ['titre' => 'Mon journal', 'sous_titre' => (int)substr($jour, 8) . ' ' . $mois[(int)substr($jour, 5, 2)] . ' ' . substr($jour, 0, 4), 'images' => [], 'points' => [],
                      'resume' => $e ? '' : 'Rien d’écrit ce jour-là.', 'puces' => $e];
            return ['jour' => $jour, 'moments' => $e, 'nb_jours_ecrits' => count($J),
                    'consigne' => $act === 'ecrire' ? 'réponds avec chaleur, en une phrase' : ''];
        case 'ephemeride':
            $md = date('m/d', strtotime((string)($in['date'] ?? 'today')) ?: time());
            $cle = 'ephem_' . str_replace('/', '', $md); $b = cache_get($cle, 86400);
            if (!$b) { [$c, $b] = http("https://api.wikimedia.org/feed/v1/wikipedia/fr/onthisday/all/$md", ['Accept: application/json'], null, 15); if ($c !== 200) return ['erreur' => "l'éphéméride ne répond pas : utilise tes connaissances ou la recherche web"]; cache_set($cle, $b); }
            $j = json_decode($b, true) ?: [];
            $pick = function ($l, $n) { $l = array_values(array_filter($l ?? [], fn($x) => !empty($x['text']) && !empty($x['year']))); usort($l, fn($a, $b) => count($b['pages'] ?? []) <=> count($a['pages'] ?? [])); return array_slice($l, 0, $n); };
            $ev = $pick($j['selected'] ?? $j['events'] ?? [], 3); $nes = $pick($j['births'] ?? [], 4);
            $items = [];
            foreach (array_merge(array_map(fn($x) => ['Il y a ' . (date('Y') - $x['year']) . ' ans', $x], $ev), array_map(fn($x) => ['Né le ' . (int)substr($md, 3) . ' en ' . $x['year'], $x], $nes)) as [$cat, $x]) {
                $img = $x['pages'][0]['thumbnail']['source'] ?? '';
                $items[] = ['categorie' => $cat, 'titre' => mb_substr($x['year'] . ' : ' . $x['text'], 0, 140), 'resume' => mb_substr($x['pages'][0]['extract'] ?? '', 0, 300), 'source' => 'Wikipédia',
                            'image' => $img && str_starts_with($img, 'https://upload.wikimedia.org/') ? ['url' => $img] : null];
            }
            $INFOS = ['titre' => 'Ce jour-là', 'items' => array_slice($items, 0, 6)];
            return ['evenements' => array_map(fn($x) => $x['year'] . ' : ' . $x['text'], $ev), 'naissances' => array_map(fn($x) => $x['year'] . ' : ' . $x['text'], $nes), 'source' => 'Wikipédia',
                    'consigne' => 'raconte 2 ou 3 choses en une minute, le plus étonnant d’abord'];
        case 'abonnements':
            $d = agenda_lire(); $l = $d['abonnements'] ?? []; $act = (string)($in['action'] ?? 'voir');
            $nom = mb_substr(trim((string)($in['nom'] ?? '')), 0, 30);
            if ($act === 'ajouter' && $nom !== '') {
                $l = array_values(array_filter($l, fn($x) => mb_strtolower($x['nom']) !== mb_strtolower($nom)));
                $per = in_array($in['periode'] ?? '', ['mois', 'an', 'semaine'], true) ? $in['periode'] : 'mois';
                $l[] = ['nom' => $nom, 'prix' => round(abs((float)($in['prix'] ?? 0)), 2), 'periode' => $per, 'jour' => max(1, min(31, (int)($in['jour_renouvellement'] ?? 1)))];
            }
            if ($act === 'supprimer') $l = array_values(array_filter($l, fn($x) => mb_stripos($x['nom'], $nom) === false));
            $d['abonnements'] = array_slice($l, 0, 40); agenda_ecrire($d);
            $mensuel = fn($x) => $x['periode'] === 'an' ? $x['prix'] / 12 : ($x['periode'] === 'semaine' ? $x['prix'] * 52 / 12 : $x['prix']);
            $tot = array_sum(array_map($mensuel, $l));
            $e = fn($v) => number_format($v, 2, ',', ' ') . ' €';
            $prochain = function ($j) { $t = strtotime(date('Y-m-') . sprintf('%02d', min($j, (int)date('t')))); if ($t < strtotime('today')) $t = strtotime(date('Y-m-', strtotime('first day of next month')) . sprintf('%02d', min($j, (int)date('t', strtotime('first day of next month'))))); return $t; };
            usort($l, fn($a, $b) => $mensuel($b) <=> $mensuel($a));
            $max = $l ? max(array_map($mensuel, $l)) : 1;
            $GLOBALS['BARRES'] = ['sous' => $e($tot * 12) . ' par an', 'titre' => $e($tot) . ' / mois',
                'barres' => array_map(fn($x) => [$x['nom'], $e($mensuel($x)), (int)round(1000 * $mensuel($x) / max(0.01, $max))], $l), 'note' => $l ? 'Prochain : ' . implode(', ', array_map(fn($x) => $x['nom'] . ' le ' . date('j/m', $prochain($x['jour'])), array_slice($l, 0, 3))) : 'Dis « ajoute Netflix à 13,49 € par mois ».'];
            $FICHE = ['titre' => $e($tot) . ' / mois', 'sous_titre' => 'Abonnements', 'images' => [], 'resume' => '', 'points' => array_map(fn($x) => ['label' => $x['nom'], 'valeur' => $e($x['prix']) . ' / ' . $x['periode']], array_slice($l, 0, 6))];
            return ['total_par_mois' => round($tot, 2), 'total_par_an' => round($tot * 12, 2), 'abonnements' => array_map(fn($x) => $x['nom'] . ' : ' . $x['prix'] . ' € / ' . $x['periode'] . ', prochain prélèvement le ' . date('d/m', $prochain($x['jour'])), $l)];
        case 'a_regarder':
            $d = agenda_lire(); $l = $d['a_voir'] ?? []; $act = (string)($in['action'] ?? 'voir');
            $titre = mb_substr(trim((string)($in['titre'] ?? '')), 0, 60);
            $k = -1; foreach ($l as $i => $x) if ($titre !== '' && mb_strtolower($x['titre']) === mb_strtolower($titre)) $k = $i;
            if ($act === 'ajouter' && $titre !== '' && $k < 0) $l[] = ['titre' => $titre, 'type' => in_array($in['type'] ?? '', ['film', 'série', 'anime', 'documentaire'], true) ? $in['type'] : 'film',
                                                                       'ou' => mb_substr(trim((string)($in['ou'] ?? '')), 0, 20), 'vu' => false, 'note' => 0, 'ajoute' => date('Y-m-d')];
            if ($act === 'vu') {
                if ($k < 0) { $l[] = ['titre' => $titre, 'type' => 'film', 'ou' => '', 'vu' => true, 'note' => 0, 'ajoute' => date('Y-m-d')]; $k = count($l) - 1; }
                $l[$k]['vu'] = true; $l[$k]['note'] = max(0, min(10, (int)($in['note'] ?? 0))); $l[$k]['vu_le'] = date('Y-m-d');
            }
            if ($act === 'supprimer' && $k >= 0) array_splice($l, $k, 1);
            $d['a_voir'] = array_slice($l, -150); agenda_ecrire($d);
            $vus = $act === 'deja_vus';
            $sel = array_values(array_filter($l, fn($x) => $x['vu'] === $vus));
            if ($vus) usort($sel, fn($a, $b) => $b['note'] <=> $a['note']);
            $GLOBALS['LIGNES'] = ['sous' => count($sel) . ($vus ? ' déjà vus' : ' à regarder'), 'titre' => $vus ? 'Déjà vus' : 'À regarder',
                'lignes' => array_map(fn($x) => [$vus ? ($x['note'] ? $x['note'] . '/10' : 'vu') : ucfirst($x['type']) . ($x['ou'] !== '' ? ' · ' . $x['ou'] : ''), $x['titre']], array_slice($sel, 0, 15))];
            $FICHE = ['titre' => $GLOBALS['LIGNES']['titre'], 'sous_titre' => $GLOBALS['LIGNES']['sous'], 'images' => [], 'resume' => '', 'points' => [], 'puces' => array_map(fn($x) => $x['titre'], array_slice($sel, 0, 15))];
            return ['liste' => array_map(fn($x) => $x['titre'] . ' (' . $x['type'] . ($x['ou'] !== '' ? ', ' . $x['ou'] : '') . ($x['vu'] ? ', vu, note ' . $x['note'] . '/10' : '') . ')', $sel),
                    'consigne' => $act === 'idee' ? 'propose 1 titre de sa liste à regarder ce soir, en fonction de son humeur' : ''];
        case 'jeux_video':
            $d = agenda_lire(); $l = $d['jeux_video'] ?? []; $act = (string)($in['action'] ?? 'voir');
            $titre = mb_substr(trim((string)($in['titre'] ?? '')), 0, 60);
            $etats = ['possede' => 'J’ai', 'envie' => 'Envie', 'en_cours' => 'En cours', 'fini' => 'Fini'];
            if ($act === 'ajouter' && $titre !== '') {
                $l = array_values(array_filter($l, fn($x) => mb_strtolower($x['titre']) !== mb_strtolower($titre)));
                $l[] = ['titre' => $titre, 'etat' => isset($etats[$in['etat'] ?? '']) ? $in['etat'] : 'possede', 'console' => mb_substr(trim((string)($in['console'] ?? '')), 0, 20),
                        'sortie' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['sortie'] ?? '')) ? $in['sortie'] : ''];
            }
            if ($act === 'supprimer') $l = array_values(array_filter($l, fn($x) => mb_stripos($x['titre'], $titre) === false));
            $d['jeux_video'] = array_slice($l, -150); agenda_ecrire($d);
            $filtre = isset($etats[$in['etat'] ?? '']) && $act === 'voir' ? $in['etat'] : '';
            $sel = array_values(array_filter($l, fn($x) => $filtre === '' || $x['etat'] === $filtre));
            usort($sel, fn($a, $b) => array_search($a['etat'], array_keys($etats)) <=> array_search($b['etat'], array_keys($etats)));
            $GLOBALS['LIGNES'] = ['sous' => count($sel) . ' jeu' . (count($sel) > 1 ? 'x' : ''), 'titre' => 'Mes jeux vidéo',
                'lignes' => array_map(fn($x) => [$etats[$x['etat']] . ($x['console'] !== '' ? ' · ' . $x['console'] : '') . ($x['sortie'] !== '' && $x['sortie'] > date('Y-m-d') ? ' · sort le ' . date('d/m', strtotime($x['sortie'])) : ''), $x['titre']], array_slice($sel, 0, 15))];
            $FICHE = ['titre' => 'Mes jeux vidéo', 'sous_titre' => count($sel) . ' jeux', 'images' => [], 'resume' => '', 'points' => [], 'puces' => array_map(fn($x) => $x['titre'] . ' — ' . $etats[$x['etat']], $sel)];
            return ['jeux' => array_map(fn($x) => $x['titre'] . ' : ' . $etats[$x['etat']] . ($x['console'] !== '' ? ' (' . $x['console'] . ')' : '') . ($x['sortie'] !== '' ? ', sortie ' . $x['sortie'] : ''), $sel),
                    'note' => 'pour les prochaines sorties ou les prix, utilise la recherche web'];
        case 'carnet_sport':
            $d = agenda_lire(); $l = $d['sport_log'] ?? []; $act = (string)($in['action'] ?? 'voir');
            if ($act === 'noter') {
                $sp = mb_strtolower(mb_substr(trim((string)($in['sport'] ?? 'sport')), 0, 25));
                $l[] = ['date' => date('Y-m-d'), 'sport' => $sp, 'minutes' => max(0, min(600, (int)($in['minutes'] ?? 0))), 'distance_km' => round(max(0, (float)($in['distance_km'] ?? 0)), 2),
                        'perf' => mb_substr(trim((string)($in['performance'] ?? '')), 0, 40)];
                $l = array_values(array_filter($l, fn($x) => $x['date'] >= date('Y-m-d', strtotime('-400 days'))));
                $d['sport_log'] = $l; agenda_ecrire($d);
            }
            if ($act === 'annuler_derniere') { array_pop($l); $d['sport_log'] = $l; agenda_ecrire($d); }
            $semaines = [];
            for ($i = 5; $i >= 0; $i--) { $lun = strtotime("monday this week -$i week"); $semaines[date('Y-m-d', $lun)] = 0; }
            foreach ($l as $x) { $lun = date('Y-m-d', strtotime('monday this week', strtotime($x['date']))); if (isset($semaines[$lun])) $semaines[$lun] += $x['minutes']; }
            $max = max(1, max($semaines));
            $records = [];
            foreach ($l as $x) if ($x['distance_km'] > 0 && $x['distance_km'] > ($records[$x['sport']] ?? 0)) $records[$x['sport']] = $x['distance_km'];
            $cette = end($semaines);
            $GLOBALS['BARRES'] = ['sous' => 'Minutes de sport par semaine', 'titre' => $cette . ' min cette semaine',
                'barres' => array_map(fn($k, $v) => ['Sem. du ' . date('d/m', strtotime($k)), $v . ' min', (int)round(1000 * $v / $max)], array_keys($semaines), $semaines),
                'note' => $records ? 'Records : ' . implode(' · ', array_map(fn($k, $v) => "$k " . str_replace('.', ',', (string)$v) . ' km', array_keys($records), $records)) : ''];
            $FICHE = ['titre' => $cette . ' min cette semaine', 'sous_titre' => 'Carnet de sport', 'images' => [], 'resume' => '',
                      'points' => array_map(fn($x) => ['label' => date('d/m', strtotime($x['date'])) . ' · ' . $x['sport'], 'valeur' => $x['minutes'] . ' min' . ($x['distance_km'] ? ' · ' . $x['distance_km'] . ' km' : '') . ($x['perf'] !== '' ? ' · ' . $x['perf'] : '')], array_slice(array_reverse($l), 0, 6))];
            return ['minutes_par_semaine' => $semaines, 'records_distance_km' => $records, 'dernieres' => array_slice(array_reverse($l), 0, 8),
                    'consigne' => $act === 'noter' ? 'félicite en une phrase, signale un record ou un progrès par rapport à la semaine dernière' : ''];
        case 'prets':
            $d = agenda_lire(); $l = $d['prets'] ?? []; $act = (string)($in['action'] ?? 'voir');
            $objet = mb_substr(trim((string)($in['objet'] ?? '')), 0, 40); $pers = mb_substr(trim((string)($in['personne'] ?? '')), 0, 25);
            if ($act === 'preter' && $objet !== '' && $pers !== '') $l[] = ['objet' => $objet, 'personne' => $pers, 'sens' => ($in['sens'] ?? '') === 'emprunte' ? 'emprunte' : 'prete', 'date' => date('Y-m-d')];
            if ($act === 'rendu') $l = array_values(array_filter($l, fn($x) => !(($objet === '' || mb_stripos($x['objet'], $objet) !== false) && ($pers === '' || mb_stripos($x['personne'], $pers) !== false))));
            $d['prets'] = array_slice($l, -60); agenda_ecrire($d);
            $GLOBALS['LIGNES'] = ['sous' => count($l) . ' objet' . (count($l) > 1 ? 's' : '') . ' pas encore rendu' . (count($l) > 1 ? 's' : ''), 'titre' => 'Prêts',
                'lignes' => array_map(fn($x) => [($x['sens'] === 'prete' ? 'Prêté à ' : 'Emprunté à ') . $x['personne'] . ' · ' . max(0, (int)floor((time() - strtotime($x['date'])) / 86400)) . ' j', $x['objet']], $l)];
            if (!$l) $GLOBALS['LIGNES']['lignes'] = [['', 'Rien de prêté, tout est rentré !']];
            $FICHE = ['titre' => 'Prêts', 'sous_titre' => count($l) . ' en cours', 'images' => [], 'resume' => '', 'points' => array_map(fn($x) => ['label' => ($x['sens'] === 'prete' ? 'à ' : 'de ') . $x['personne'], 'valeur' => $x['objet']], array_slice($l, 0, 6))];
            return ['en_cours' => array_map(fn($x) => ($x['sens'] === 'prete' ? 'prêté à ' : 'emprunté à ') . $x['personne'] . ' : ' . $x['objet'] . ' depuis le ' . date('d/m', strtotime($x['date'])), $l)];
        case 'suivi_colis':
            $d = agenda_lire(); $l = $d['colis'] ?? []; $act = (string)($in['action'] ?? 'voir');
            $num = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['numero'] ?? '')));
            if ($act === 'ajouter' && strlen($num) >= 8) { $l = array_values(array_filter($l, fn($x) => $x['numero'] !== $num)); $l[] = ['numero' => $num, 'nom' => mb_substr(trim((string)($in['nom'] ?? 'Colis')), 0, 30), 'ajoute' => date('Y-m-d')]; }
            if ($act === 'supprimer') $l = array_values(array_filter($l, fn($x) => $x['numero'] !== $num && mb_stripos($x['nom'], (string)($in['nom'] ?? '§')) === false));
            $d['colis'] = array_slice($l, -15); agenda_ecrire($d);
            if ($GLOBALS['LAPOSTE_KEY'] === '') return ['colis_suivis' => $l, 'erreur' => "pas de clé La Poste dans relay.php : donne le lien https://www.laposte.fr/outils/suivre-vos-envois?code=NUMERO"];
            $res = [];
            foreach (array_slice($num !== '' && $act !== 'supprimer' ? array_filter($l, fn($x) => $x['numero'] === $num) ?: [['numero' => $num, 'nom' => 'Colis']] : $l, 0, 6) as $x) {
                $cle = 'colis_' . $x['numero']; $b = cache_get($cle, 1200);
                if (!$b) { [$c, $b] = http('https://api.laposte.fr/suivi/v2/idships/' . rawurlencode($x['numero']) . '?lang=fr_FR', ['X-Okapi-Key: ' . $GLOBALS['LAPOSTE_KEY'], 'Accept: application/json'], null, 12);
                           if ($c !== 200 && $c !== 207) { $res[] = ['nom' => $x['nom'], 'numero' => $x['numero'], 'etat' => $c === 404 ? 'numéro inconnu' : "La Poste ne répond pas ($c)", 'date' => '']; continue; }
                           cache_set($cle, $b); }
                $s = json_decode($b, true)['shipment'] ?? [];
                $ev = $s['event'][0] ?? [];
                $res[] = ['nom' => $x['nom'], 'numero' => $x['numero'], 'etat' => mb_substr((string)($ev['label'] ?? 'pas encore d’information'), 0, 120),
                          'date' => !empty($ev['date']) ? date('d/m H:i', strtotime($ev['date'])) : '', 'livre' => !empty($s['isFinal'])];
            }
            $GLOBALS['LIGNES'] = ['sous' => count($res) . ' colis', 'titre' => 'Mes colis', 'lignes' => array_map(fn($r) => [$r['nom'] . ($r['date'] !== '' ? ' · ' . $r['date'] : ''), $r['etat']], $res)];
            $FICHE = ['titre' => 'Mes colis', 'sous_titre' => count($res) . ' suivi(s)', 'images' => [], 'resume' => '', 'points' => array_map(fn($r) => ['label' => $r['nom'], 'valeur' => $r['etat']], $res)];
            return ['colis' => $res, 'source' => 'La Poste'];
        case 'courses':
            $d = agenda_lire();
            $l = $d['courses'] ?? [];
            $act = (string)($in['action'] ?? 'voir');
            $art = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 40), (array)($in['articles'] ?? []))));
            if ($act === 'ajouter') foreach ($art as $x) { if (!in_array(mb_strtolower($x), array_map('mb_strtolower', $l), true)) $l[] = $x; }
            if ($act === 'retirer') $l = array_values(array_filter($l, fn($x) => !in_array(mb_strtolower($x), array_map('mb_strtolower', $art), true)));
            if ($act === 'vider') $l = [];
            $d['courses'] = array_slice($l, 0, 60); agenda_ecrire($d);
            $FICHE = ['titre' => 'Liste de courses', 'sous_titre' => count($l) . ' article' . (count($l) > 1 ? 's' : ''),
                      'resume' => $l ? implode(' · ', $l) : 'La liste est vide.', 'points' => [], 'images' => [], 'puces' => $l];
            return ['liste' => $l];
        case 'convertir_monnaie':
            $de = strtoupper(substr(trim((string)($in['de'] ?? 'EUR')), 0, 3)); $vers = strtoupper(substr(trim((string)($in['vers'] ?? 'USD')), 0, 3));
            $m = (float)($in['montant'] ?? 1);
            $cle = "taux_{$de}_$vers";
            $t = cache_get($cle, 6 * 3600);
            if (!$t) {
                [$c, $b] = http('https://api.frankfurter.app/latest?' . http_build_query(['from' => $de, 'to' => $vers]), [], null, 10);
                $t = $c === 200 ? (string)(json_decode($b, true)['rates'][$vers] ?? '') : '';
                if ($t === '') return ['erreur' => "taux introuvable pour $de → $vers"];
                cache_set($cle, $t);
            }
            $res = round($m * (float)$t, 2);
            return ['resultat' => $res, 'taux' => (float)$t, 'texte' => number_format($m, 2, ',', ' ') . " $de = " . number_format($res, 2, ',', ' ') . " $vers", 'source' => 'BCE (frankfurter.app)'];
        case 'ma_position':
            $p = position_lire();
            if (!$p) return ['erreur' => "aucune position partagée récemment : ouvre ta page Komi sur ton téléphone et touche « Partager ma position »"];
            $adr = adresse_de($p['lat'], $p['lon']);
            if ($GLOBALS['APPAREIL']) $ACTIONS[] = ['type' => 'plan', 'id' => plan_preparer([['lat' => $p['lat'], 'lon' => $p['lon'], 'nom' => 'Toi']], 17), 'titre' => 'Tu es ici', 'centre' => true, 'zoom' => 17];
            return ['adresse' => $adr, 'precision_m' => $p['precision'], 'il_y_a_min' => (int)round((time() - $p['t']) / 60)];
        case 'afficher_appareil':
            $q = in_array($in['quoi'] ?? '', ['heure', 'appareil', 'lampe', 'chrono', 'respiration', 'test', 'dessin', 'tables', 'pas', 'wifi_invite', 'bruit', 'niveau', 'reflexes', 'apps', 'calcul', 'cadran', 'aide', 'metronome', 'accordeur', 'piece', 'spotify', 'roue', 'nouveautes', 'radar', 'snake'], true) ? $in['quoi'] : 'appareil';
            if ($q === 'tables' && (int)($in['table'] ?? 0) >= 2) $q .= ':' . min(12, (int)$in['table']);
            if ($q === 'metronome' && (int)($in['bpm'] ?? 0) >= 30) $q .= ':' . min(240, (int)$in['bpm']);   // réglé et lancé
            if ($q === 'chrono' && !empty($in['demarrer'])) $q = 'chrono:go';
            if ($q === 'roue') $q = 'roue:go';   // sans choix donnés : la roue tourne tout de suite sur oui / non / peut-être / demain
            $ACTIONS[] = ['type' => 'carte', 'quoi' => $q];
            return ['affiche' => true];
        case 'retenir':
            $l = souvenirs_lire(); $l[] = date('d/m/Y') . ' : ' . mb_substr(trim($in['fait'] ?? ''), 0, 200);
            souvenirs_ecrire(array_slice($l, -60)); return ['ok' => true];
        case 'oublier':
            $t = mb_strtolower(trim($in['texte'] ?? ''));
            $l = souvenirs_lire(); $avant = count($l);
            $l = array_filter($l, fn($s) => $t === '' || mb_strpos(mb_strtolower($s), $t) === false);
            souvenirs_ecrire($l); return ['supprimes' => $avant - count($l)];
    }
    return ['erreur' => 'outil inconnu'];
}

// ---------------------------------------------------------------- coût : mise en cache et suivi de la consommation
// La liste des outils est longue et identique d'une question à l'autre : on la met en cache chez Anthropic.
// Les relectures du cache coûtent environ 10 fois moins cher que le texte normal.
function outils_avec_cache() {
    $o = $GLOBALS['OUTILS'];
    for ($i = count($o) - 1; $i >= 0; $i--) if (isset($o[$i]['input_schema'])) { $o[$i]['cache_control'] = ['type' => 'ephemeral']; break; }
    return $o;
}
function usage_cout($j) {   // en dollars, d'après $PRIX
    $p = $GLOBALS['PRIX'] ?? []; $t = 0;
    foreach (['entree', 'sortie', 'cache_ecrit', 'cache_lu'] as $k) $t += ($j[$k] ?? 0) * ($p[$k] ?? 0) / 1e6;
    return $t;
}
function usage_dollars($v, $dec = 2) { return number_format($v, $v > 0 && $v < 0.01 ? 4 : $dec, ',', ' ') . ' $'; }
function usage_lire() { $f = DOSSIER_DONNEES . '/usage.php'; return is_file($f) ? (json_decode(substr((string)file_get_contents($f), 15), true) ?: []) : []; }
function usage_noter($u, $nouvelleQuestion = false) {
    $f = DOSSIER_DONNEES . '/usage.php';
    $fp = @fopen($f, 'c+'); if (!$fp || !flock($fp, LOCK_EX)) return;
    $d = json_decode(substr((string)stream_get_contents($fp), 15), true) ?: [];
    $j = date('Y-m-d');
    $d[$j] ??= ['questions' => 0, 'appels' => 0, 'entree' => 0, 'sortie' => 0, 'cache_lu' => 0, 'cache_ecrit' => 0];
    if ($nouvelleQuestion) $d[$j]['questions']++;
    if ($u) {
        $d[$j]['appels']++;
        $d[$j]['entree'] += (int)($u->input_tokens ?? 0); $d[$j]['sortie'] += (int)($u->output_tokens ?? 0);
        $d[$j]['cache_lu'] += (int)($u->cache_read_input_tokens ?? 0); $d[$j]['cache_ecrit'] += (int)($u->cache_creation_input_tokens ?? 0);
    }
    ksort($d); $d = array_slice($d, -60, null, true);
    ftruncate($fp, 0); rewind($fp); fwrite($fp, "<?php exit; ?>\n" . json_encode($d)); fflush($fp); flock($fp, LOCK_UN); fclose($fp);
    @chmod($f, 0600);
}

// ---------------------------------------------------------------- cerveau de secours : Groq (gratuit), quand Claude n'est pas disponible
// Groq parle le format d'OpenAI : on traduit l'aller (messages, outils) et le retour (texte, appels d'outils) au format de Claude.
// L'offre gratuite est petite (environ 8 000 jetons par minute) : consignes raccourcies, outils essentiels, fin de conversation seulement.
function groq_cle() { $k = $GLOBALS['GROQ_CERVEAU_KEY'] ?? ''; return cle_ok($k) ? $k : (cle_ok($GLOBALS['GROQ_KEY'] ?? '') ? $GLOBALS['GROQ_KEY'] : ''); }
// Groq d'abord quand on n'a pas de clé Claude et que la passerelle de Vercel ne donne pas Claude
function groq_prefere() { return !cle_ok($GLOBALS['ANTHROPIC_KEY']) && groq_cle() !== '' && (passerelle_jeton() === '' || passerelle_claude_refuse()); }
const GROQ_OUTILS = ['meteo', 'minuteur', 'ajouter_rappel', 'voir_agenda', 'jouer_radio', 'arreter_musique', 'prochains_departs', 'regler_appareil', 'afficher_fiche', 'afficher_appareil', 'calcul', 'hasard'];
function groq_texte($c) {   // contenu Claude (texte ou blocs) → texte simple
    if (is_string($c)) return $c;
    $t = [];
    foreach ((array)$c as $b) {
        $b = (object)$b;
        if (($b->type ?? '') === 'text') $t[] = $b->text ?? '';
        elseif (($b->type ?? '') === 'image') $t[] = '[image]';
    }
    return implode("\n", $t);
}
function groq_systeme($system) {
    $s = is_string($system) ? $system : groq_texte($system);
    foreach (['PETITS OUTILS', 'BRIEFING DU MATIN'] as $bloc) $s = preg_replace('/\n\n' . $bloc . '.*?(?=\n\n[A-ZÉÈ ]{4,}|$)/su', '', $s);
    $s = mb_substr($s, 0, 3400);
    return $s . "\n\nRéponds en français, court et naturel. Commence par la balise d'humeur comme demandé. N'invente pas de résultat d'outil.";
}
function groq_schema($sc) {   // schéma d'outil allégé : descriptions des champs raccourcies (chaque jeton compte)
    if (!is_array($sc)) return $sc;
    foreach ($sc as $k => $v) {
        if ($k === 'description' && is_string($v)) $sc[$k] = mb_substr($v, 0, 70);
        elseif (is_array($v)) $sc[$k] = groq_schema($v);
    }
    return $sc;
}
function groq_requete($system, $messages, $avecOutils = true) {
    $msgs = [];
    foreach ($messages as $m) {
        $m = json_decode(json_encode($m), true);
        $role = $m['role'] ?? 'user'; $c = $m['content'] ?? '';
        if (is_string($c)) { $msgs[] = ['role' => $role, 'content' => $c]; continue; }
        if ($role === 'assistant') {
            $texte = []; $appels = [];
            foreach ($c as $b) {
                if (($b['type'] ?? '') === 'text') $texte[] = $b['text'] ?? '';
                elseif (($b['type'] ?? '') === 'tool_use')
                    $appels[] = ['id' => $b['id'], 'type' => 'function', 'function' => ['name' => $b['name'], 'arguments' => json_encode($b['input'] ?: new stdClass(), JSON_UNESCAPED_UNICODE)]];
            }
            $a = ['role' => 'assistant', 'content' => implode("\n", $texte)];
            if ($appels) $a['tool_calls'] = $appels;
            $msgs[] = $a;
        } else {
            $texte = [];
            foreach ($c as $b) {
                if (($b['type'] ?? '') === 'tool_result') {
                    $r = $b['content'] ?? '';
                    $msgs[] = ['role' => 'tool', 'tool_call_id' => $b['tool_use_id'], 'content' => mb_substr(is_string($r) ? $r : groq_texte($r), 0, 1500)];
                } elseif (($b['type'] ?? '') === 'text') $texte[] = $b['text'] ?? '';
                elseif (($b['type'] ?? '') === 'image') $texte[] = '[photo jointe : je ne peux pas la voir pour l\'instant]';
            }
            if ($texte) $msgs[] = ['role' => 'user', 'content' => implode("\n", $texte)];
        }
    }
    // fin de conversation seulement, en commençant par une vraie question
    $msgs = array_slice($msgs, -8);
    while ($msgs && $msgs[0]['role'] !== 'user') array_shift($msgs);
    array_unshift($msgs, ['role' => 'system', 'content' => groq_systeme($system)]);
    $corps = ['model' => $GLOBALS['MODELE_GROQ'], 'messages' => $msgs, 'max_tokens' => 600, 'temperature' => 0.6];
    if (str_contains($GLOBALS['MODELE_GROQ'], 'gpt-oss')) $corps['reasoning_effort'] = 'low';
    if ($avecOutils) {
        $outils = [];
        foreach ($GLOBALS['OUTILS'] ?? [] as $o)
            if (isset($o['input_schema'], $o['name']) && in_array($o['name'], GROQ_OUTILS, true))
                $outils[] = ['type' => 'function', 'function' => ['name' => $o['name'], 'description' => mb_substr($o['description'] ?? '', 0, 160), 'parameters' => groq_schema($o['input_schema'])]];
        if ($outils) { $corps['tools'] = $outils; $corps['tool_choice'] = 'auto'; }
    }
    return $corps;
}
// renvoie une réponse au format de Claude (objet avec content et stop_reason), ou null
function groq_cerveau($system, $messages) {
    $cle = groq_cle();
    if ($cle === '') return null;
    foreach ([true, false] as $i => $avecOutils) {   // un essai avec outils, puis sans si le modèle se trompe dans l'appel (on économise l'offre gratuite)
        $corps = groq_requete($system, $messages, $avecOutils);
        [$code, $b] = http(GROQ_URL . '/openai/v1/chat/completions', ['content-type: application/json', 'authorization: Bearer ' . $cle],
            json_encode($corps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 45);
        $j = json_decode((string)$b, true);
        if ($code === 200 && isset($j['choices'][0]['message'])) {
            $msg = $j['choices'][0]['message']; $blocs = [];
            if (trim((string)($msg['content'] ?? '')) !== '') $blocs[] = (object)['type' => 'text', 'text' => $msg['content']];
            foreach ($msg['tool_calls'] ?? [] as $tc) {
                $in = json_decode($tc['function']['arguments'] ?? '{}');
                $blocs[] = (object)['type' => 'tool_use', 'id' => $tc['id'] ?? ('t' . bin2hex(random_bytes(6))), 'name' => $tc['function']['name'] ?? '', 'input' => is_object($in) ? $in : new stdClass()];
            }
            if (!$blocs) $blocs[] = (object)['type' => 'text', 'text' => '[neutre] Hmm, je n\'ai pas compris. Tu peux répéter ?'];
            $outil = !empty($msg['tool_calls']);
            return (object)['content' => $blocs, 'stop_reason' => $outil ? 'tool_use' : 'end_turn', 'modele' => 'groq'];
        }
        error_log("compagnon: Groq $code " . substr((string)$b, 0, 300));
        if ($code === 429) { usleep(1500000); continue; }   // trop de demandes d'un coup : on souffle un peu
        if ($code !== 400) break;   // 400 = appel d'outil mal formé : on réessaie (puis sans outils)
    }
    return null;
}

function claude($system, $messages) {
    if (groq_prefere()) { $r = groq_cerveau($system, $messages); if ($r) return $r; }
    [$code, $body, $gratuit] = cerveau_appel(['max_tokens' => 1500, 'system' => $system, 'tools' => outils_avec_cache(), 'messages' => $messages], 60);
    if ($code !== 200) error_log("compagnon: API Claude $code " . substr((string)$body, 0, 300));
    if ($code !== 200 && !groq_prefere() && groq_cle() !== '') return groq_cerveau($system, $messages);   // Claude injoignable : Groq prend le relais
    // décodé en objets pour renvoyer les blocs de recherche intacts au tour suivant
    $r = $code === 200 ? json_decode($body) : null;
    if ($r) usage_noter($gratuit ? null : ($r->usage ?? null));
    return $r;
}

// ---------------------------------------------------------------- réponse en direct (streaming)
function sse($ev, $data) {
    echo "event: $ev\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    if (ob_get_level() > 0) @ob_flush();
    flush();
}
// même appel que claude(), mais en flux : chaque morceau de texte est envoyé à la page dès qu'il arrive
function groq_flux($system, $messages) {   // Groq sans flux : on envoie le texte d'un coup à la page
    $r = groq_cerveau($system, $messages);
    if ($r) foreach ($r->content as $b) if (($b->type ?? '') === 'text') sse('texte', ['t' => $b->text]);
    return $r;
}
function claude_flux($system, $messages) {
    if (groq_prefere()) { $r = groq_flux($system, $messages); if ($r) return $r; }
    $secours = passerelle_claude_refuse();
    for ($essai = 0; $essai < 3; $essai++) {
        [$url, $entetes, $corps, $gratuit] = cerveau_requete(['max_tokens' => 1500, 'system' => $system, 'tools' => outils_avec_cache(), 'messages' => $messages, 'stream' => true], $secours);
        $req = json_encode($corps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $blocs = []; $json = []; $stop = null; $tampon = ''; $brut = ''; $envoye = false; $usage = new stdClass();
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $req, CURLOPT_TIMEOUT => 90, CURLOPT_USERAGENT => UA,
            CURLOPT_HTTPHEADER => $entetes,
            CURLOPT_WRITEFUNCTION => function ($ch, $morceau) use (&$blocs, &$json, &$stop, &$tampon, &$brut, &$envoye, &$usage) {
                $brut .= strlen($brut) < 4000 ? $morceau : '';
                $tampon .= str_replace("\r\n", "\n", $morceau);
                while (($pos = strpos($tampon, "\n\n")) !== false) {
                    $evt = substr($tampon, 0, $pos); $tampon = substr($tampon, $pos + 2);
                    $data = null;
                    foreach (explode("\n", $evt) as $l) if (str_starts_with($l, 'data:')) $data = json_decode(trim(substr($l, 5)));
                    if (!$data || !isset($data->type)) continue;
                    switch ($data->type) {
                        case 'content_block_start':
                            $blocs[$data->index] = $data->content_block; $json[$data->index] = '';
                            if (($data->content_block->type ?? '') === 'text' && ($data->content_block->text ?? '') !== '') { sse('texte', ['t' => $data->content_block->text]); $envoye = true; }
                            break;
                        case 'content_block_delta':
                            $b = $blocs[$data->index] ?? null; $d = $data->delta;
                            if (!$b) break;
                            if ($d->type === 'text_delta') { $b->text = ($b->text ?? '') . $d->text; sse('texte', ['t' => $d->text]); $envoye = true; }
                            elseif ($d->type === 'input_json_delta') $json[$data->index] .= $d->partial_json;
                            elseif ($d->type === 'citations_delta') { if (!isset($b->citations)) $b->citations = []; $b->citations[] = $d->citation; }
                            break;
                        case 'content_block_stop':
                            $b = $blocs[$data->index] ?? null;
                            if ($b && in_array($b->type ?? '', ['tool_use', 'server_tool_use'], true) && ($json[$data->index] ?? '') !== '') {
                                $in = json_decode($json[$data->index]);
                                $b->input = is_object($in) ? $in : new stdClass();
                            }
                            break;
                        case 'message_start': foreach ((array)($data->message->usage ?? []) as $k => $v) if (is_numeric($v)) $usage->$k = $v; break;
                        case 'message_delta': $stop = $data->delta->stop_reason ?? $stop; if (isset($data->usage->output_tokens)) $usage->output_tokens = $data->usage->output_tokens; break;
                    }
                }
                return strlen($morceau);
            },
        ]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && $stop !== null) { ksort($blocs); usage_noter($gratuit ? null : $usage); return (object)['content' => array_values($blocs), 'stop_reason' => $stop]; }
        error_log("compagnon: API Claude (flux) $code " . substr($brut, 0, 300));
        if (!$envoye && !$secours && !$gratuit && passerelle_refus($code) && !cle_ok($GLOBALS['ANTHROPIC_KEY'])) { passerelle_claude_refuse(true); $secours = true; $essai--; continue; }
        if ($envoye || ($code !== 429 && $code < 500 && $code !== 0)) break;   // déjà commencé à parler : on ne recommence pas
        usleep(800000 * ($essai + 1));
    }
    if (!$envoye && !groq_prefere() && groq_cle() !== '') return groq_flux($system, $messages);   // Claude injoignable : Groq prend le relais
    return null;
}

// ---------------------------------------------------------------- écran rond du boîtier Nexxus
// Le boîtier reçoit des « cartes » déjà mises en page : une liste de pages, chaque page une liste de blocs simples.
// crédit obligatoire d'une photo Wikimedia : auteur + licence
function credit_image($url) {
    if (!preg_match('#/commons/(?:thumb/)?[0-9a-f]/[0-9a-f]{2}/([^/]+)#', $url, $m)) return '';
    $fichier = rawurldecode($m[1]);
    if ($c = cache_get('credit_' . $fichier, 86400 * 30)) return $c;
    [$code, $b] = http('https://commons.wikimedia.org/w/api.php?' . http_build_query(['action' => 'query', 'titles' => 'File:' . $fichier,
        'prop' => 'imageinfo', 'iiprop' => 'extmetadata', 'format' => 'json']), [], null, 8);
    $meta = $code === 200 ? (array_values(json_decode($b, true)['query']['pages'] ?? [])[0]['imageinfo'][0]['extmetadata'] ?? []) : [];
    $auteur = trim(html_entity_decode(strip_tags((string)($meta['Artist']['value'] ?? '')), ENT_QUOTES, 'UTF-8'));
    $licence = trim((string)($meta['LicenseShortName']['value'] ?? ''));
    $credit = trim(($auteur !== '' ? 'Photo : ' . mb_strimwidth($auteur, 0, 40, '…') : 'Wikimedia Commons') . ($licence !== '' ? ' · ' . $licence : ''));
    cache_set('credit_' . $fichier, $credit);
    return $credit;
}
// ---------------------------------------------------------------- Spotify (télécommande : la musique joue sur ton téléphone, ton ordi ou ton enceinte)
const SPOTIFY_SCOPES = 'user-read-playback-state user-modify-playback-state user-read-currently-playing user-library-modify user-library-read playlist-read-private playlist-read-collaborative';
function spotify_lire() { $f = DOSSIER_DONNEES . '/spotify.php'; return is_file($f) ? (json_decode(substr(file_get_contents($f), 15), true) ?: []) : []; }
function spotify_ecrire($d) { ecrire_donnees(DOSSIER_DONNEES . '/spotify.php', "<?php exit; ?>\n" . json_encode($d)); @chmod(DOSSIER_DONNEES . '/spotify.php', 0600); }
function spotify_retour_url() {
    $chemin = strtok($_SERVER['REQUEST_URI'] ?? '/relay.php', '?');
    return 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $chemin;
}
function spotify_page_html($titre, $texte) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Komi × Spotify</title>'
       . '<body style="margin:0;background:#050607;color:#f2f5f7;font:17px/1.5 system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;padding:24px;box-sizing:border-box">'
       . '<div style="max-width:420px;text-align:center"><div style="width:96px;height:96px;border-radius:50%;background:#000;margin:0 auto 20px;box-shadow:0 0 0 6px #1d2226;display:flex;gap:10px;align-items:center;justify-content:center">'
       . '<i style="width:24px;height:30px;border-radius:8px;background:#35E0FF"></i><i style="width:24px;height:30px;border-radius:8px;background:#35E0FF"></i></div>'
       . '<h1 style="font-size:26px;margin:0 0 10px">' . htmlspecialchars($titre) . '</h1><p style="color:#9aa6ad">' . htmlspecialchars($texte) . '</p></div>';
}
function spotify_navigateur() {
    global $SPOTIFY_ID, $SPOTIFY_SECRET;
    $d = spotify_lire();
    if ($SPOTIFY_ID === '' || $SPOTIFY_SECRET === '') { spotify_page_html('Spotify pas encore réglé', 'Ajoute ton Client ID et ton Client secret Spotify dans relay.php.'); return; }
    if (($_GET['a'] ?? '') === 'spotify_connexion') {
        $j = (string)($_GET['j'] ?? '');
        if ($j === '' || !hash_equals((string)($d['jeton'] ?? ''), $j) || time() > ($d['jeton_fin'] ?? 0)) { spotify_page_html('Lien expiré', 'Redemande à Komi de te connecter à Spotify : le lien ne marche que 10 minutes.'); return; }
        $d['etat'] = bin2hex(random_bytes(12)); $d['jeton'] = ''; spotify_ecrire($d);
        header('Location: https://accounts.spotify.com/authorize?' . http_build_query(['client_id' => $SPOTIFY_ID, 'response_type' => 'code',
            'redirect_uri' => spotify_retour_url(), 'scope' => SPOTIFY_SCOPES, 'state' => $d['etat']]));
        return;
    }
    if (empty($d['etat']) || !hash_equals((string)$d['etat'], (string)$_GET['state'])) { spotify_page_html('Connexion refusée', 'Ce lien ne vient pas de Komi. Recommence depuis le boîtier.'); return; }
    $d['etat'] = ''; spotify_ecrire($d);   // l'état ne sert qu'une fois
    [$c, $b] = http('https://accounts.spotify.com/api/token', ['Authorization: Basic ' . base64_encode("$SPOTIFY_ID:$SPOTIFY_SECRET"), 'Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['grant_type' => 'authorization_code', 'code' => (string)$_GET['code'], 'redirect_uri' => spotify_retour_url()]), 15);
    $t = json_decode((string)$b, true);
    if ($c !== 200 || empty($t['refresh_token'])) { spotify_page_html('Oups', 'Spotify a refusé la connexion. Vérifie l’adresse de retour déclarée dans ton app Spotify.'); return; }
    spotify_ecrire(['refresh' => $t['refresh_token'], 'acces' => $t['access_token'], 'fin' => time() + (int)$t['expires_in'] - 60]);
    spotify_page_html('C’est connecté !', 'Komi peut maintenant lancer ta musique Spotify. Tu peux fermer cette page et lui dire « mets Angèle ».');
}
function spotify_api($methode, $chemin, $corps = null, $q = []) {
    global $SPOTIFY_ID, $SPOTIFY_SECRET;
    $d = spotify_lire();
    if (empty($d['refresh'])) return [0, ['erreur' => 'pas connecté']];
    if (time() >= ($d['fin'] ?? 0)) {
        [$c, $b] = http('https://accounts.spotify.com/api/token', ['Authorization: Basic ' . base64_encode("$SPOTIFY_ID:$SPOTIFY_SECRET"), 'Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $d['refresh']]), 15);
        $t = json_decode((string)$b, true);
        if ($c !== 200 || empty($t['access_token'])) return [401, ['erreur' => 'connexion Spotify expirée : reconnecte-toi']];
        $d['acces'] = $t['access_token']; $d['fin'] = time() + (int)$t['expires_in'] - 60;
        if (!empty($t['refresh_token'])) $d['refresh'] = $t['refresh_token'];
        spotify_ecrire($d);
    }
    $url = 'https://api.spotify.com/v1/' . $chemin . ($q ? '?' . http_build_query($q) : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CUSTOMREQUEST => $methode,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $d['acces'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $corps === null ? ($methode === 'GET' ? null : '') : json_encode($corps)]);
    $b = curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$c, json_decode((string)$b, true) ?: []];
}
function spotify_etat() {   // ce qui joue, en court, pour l'écran rond
    [$c, $j] = spotify_api('GET', 'me/player');
    if ($c === 204 || empty($j['item'])) return ['titre' => '', 'artiste' => '', 'joue' => false, 'ok' => $c >= 200 && $c < 300];
    if ($c < 200 || $c >= 300) return ['erreur' => spotify_erreur($c, $j)];
    $it = $j['item'];
    return ['ok' => true, 'titre' => mb_substr($it['name'], 0, 60), 'artiste' => mb_substr(implode(', ', array_column($it['artists'] ?? $it['show'] ?? [], 'name')) ?: ($it['show']['name'] ?? ''), 0, 60),
            'image' => ($u = ($it['album']['images'] ?? $it['images'] ?? [])[1]['url'] ?? ($it['album']['images'] ?? $it['images'] ?? [])[0]['url'] ?? '') ? vignette_id($u) : '',
            'joue' => (bool)($j['is_playing'] ?? false), 'aleatoire' => (bool)($j['shuffle_state'] ?? false), 'appareil' => $j['device']['name'] ?? '', 'volume' => $j['device']['volume_percent'] ?? null];
}
function spotify_action_ecran() {   // dit au boîtier de mettre à jour sa télécommande
    $e = spotify_etat();
    if (!empty($e['ok'])) $GLOBALS['ACTIONS'][] = ['type' => 'spotify'] + $e;
}
function spotify_ma_playlist($nom) {   // cherche d'abord dans SES playlists
    $nom = mb_strtolower(trim($nom));
    if ($nom === '') return null;
    [$c, $j] = spotify_api('GET', 'me/playlists', null, ['limit' => 50]);
    if ($c !== 200) return null;
    $mieux = null;
    foreach ($j['items'] ?? [] as $p) {
        if (!$p) continue;
        $n = mb_strtolower($p['name']);
        if ($n === $nom) return $p;
        if (!$mieux && (mb_strpos($n, $nom) !== false || mb_strpos($nom, $n) !== false)) $mieux = $p;
    }
    if (!$mieux && in_array($nom, ['titres likés', 'titres likes', 'mes likes', 'likes', 'mes titres likés', 'liked songs'], true)) return ['uri' => 'likes', 'name' => 'Titres likés'];
    return $mieux;
}
function spotify_erreur($c, $j) {
    $r = $j['error']['reason'] ?? '';
    if ($c === 0) return "Spotify n'est pas encore connecté : demande-moi « connecte Spotify ».";
    if ($r === 'NO_ACTIVE_DEVICE' || $c === 404) return "Aucun appareil Spotify allumé : ouvre Spotify sur ton téléphone ou ton ordi, puis redemande.";
    if ($r === 'PREMIUM_REQUIRED' || $c === 403) return "Spotify demande un compte Premium pour piloter la musique à distance.";
    if ($c === 401) return $j['erreur'] ?? "La connexion Spotify a expiré : redemande « connecte Spotify ».";
    return "Spotify ne répond pas (erreur $c).";
}

// ---------------------------------------------------------------- programme télé (guide XMLTV libre de xmltvfr.fr, chaînes de la TNT)
function tele_programmes() {
    $cle = 'tele_' . date('Ymd');
    if ($c = cache_get($cle, 6 * 3600)) return json_decode($c, true);
    if (!class_exists('XMLReader')) return null;
    $f = sys_get_temp_dir() . '/compagnon_xmltv.xml';
    if (!is_file($f) || filemtime($f) < time() - 6 * 3600) {
        $fp = fopen($f . '.tmp', 'w'); $ch = curl_init('https://xmltvfr.fr/xmltv/xmltv_tnt.xml');
        curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_TIMEOUT => 40, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => UA, CURLOPT_FOLLOWLOCATION => true]);
        $ok = curl_exec($ch) && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200; curl_close($ch); fclose($fp);
        if (!$ok) { @unlink($f . '.tmp'); return null; }
        rename($f . '.tmp', $f);
    }
    $ordre = ['TF1', 'France 2', 'France 3', 'Canal+', 'France 5', 'M6', 'Arte', 'C8', 'W9', 'TMC', 'TFX', 'NRJ 12', 'LCP', 'France 4', 'CStar', 'Gulli', 'TF1 Séries Films', '6ter', 'RMC Story', 'RMC Découverte', 'Chérie 25'];
    $noms = []; $prog = [];
    $debut = strtotime('today 06:00'); $fin = strtotime('tomorrow 02:00');
    $x = new XMLReader(); if (!$x->open($f)) return null;
    while ($x->read()) {
        if ($x->nodeType !== XMLReader::ELEMENT) continue;
        if ($x->name === 'channel') {
            $n = @simplexml_load_string($x->readOuterXml());
            if ($n) $noms[(string)$n['id']] = trim((string)$n->{'display-name'});
        } elseif ($x->name === 'programme') {
            $t0 = strtotime((string)$x->getAttribute('start')); $t1 = strtotime((string)$x->getAttribute('stop'));
            if (!$t0 || $t1 < $debut || $t0 > $fin) continue;
            $n = @simplexml_load_string($x->readOuterXml());
            if (!$n) continue;
            $nom = $noms[(string)$n['channel']] ?? (string)$n['channel'];
            $prog[$nom][] = [$t0, $t1, mb_substr(trim((string)$n->title), 0, 70), mb_substr(trim((string)$n->category), 0, 30)];
        }
    }
    $x->close();
    $tri = [];
    foreach ($ordre as $o) foreach ($prog as $nom => $ps) if (mb_strtolower($nom) === mb_strtolower($o)) $tri[$nom] = $ps;
    if (!$tri) $tri = array_slice($prog, 0, 25, true);
    foreach ($tri as &$ps) usort($ps, fn($a, $b) => $a[0] <=> $b[0]);
    unset($ps);
    cache_set($cle, json_encode($tri, JSON_UNESCAPED_UNICODE));
    return $tri;
}

// horaires OpenStreetMap simples (« Mo-Sa 08:30-20:00; Su 09:00-12:30 ») → « Ouvert · ferme à 20:00 »
function horaires_etat($oh) {
    $oh = trim((string)$oh);
    if ($oh === '') return '';
    if ($oh === '24/7') return 'Ouvert 24 h/24';
    $jours = ['Mo' => 1, 'Tu' => 2, 'We' => 3, 'Th' => 4, 'Fr' => 5, 'Sa' => 6, 'Su' => 0];
    $auj = (int)date('w'); $h = date('H:i'); $plages = null;
    foreach (explode(';', $oh) as $regle) {
        $regle = trim($regle);
        if (!preg_match('/^((?:[A-Z][a-z](?:-[A-Z][a-z])?,?)+)\s+(.+)$/', $regle, $m)) { if (preg_match('/^\d{2}:\d{2}-/', $regle)) $plages = $regle; continue; }
        $ok = false;
        foreach (explode(',', $m[1]) as $bout) {
            $ab = explode('-', $bout); $a = $jours[$ab[0]] ?? -1; $b = $jours[$ab[1] ?? $ab[0]] ?? -1;
            if ($a < 0 || $b < 0) continue;
            $n = $a === 0 ? 7 : $a; $nb = $b === 0 ? 7 : $b; $x = $auj === 0 ? 7 : $auj;
            if ($x >= $n && $x <= $nb) $ok = true;
        }
        if ($ok) $plages = trim($m[2]);
    }
    if ($plages === null || $plages === 'off' || $plages === 'closed') return "Fermé aujourd'hui";
    $prochaine = null;
    foreach (explode(',', $plages) as $pl) {
        if (!preg_match('/(\d{2}:\d{2})-(\d{2}:\d{2})/', $pl, $m)) continue;
        if ($h >= $m[1] && $h < $m[2]) return 'Ouvert · ferme à ' . $m[2];
        if ($h < $m[1] && $prochaine === null) $prochaine = $m[1];
    }
    return $prochaine ? "Fermé · ouvre à $prochaine" : 'Fermé pour aujourd’hui';
}

function vignette_id($url) {
    $id = substr(md5($url), 0, 16);
    cache_set('vigsrc_' . $id, $url);
    return $id;
}
function ecran_appareil($FICHE, $TABLEAU, $INFOS, $JEU, $AGENDA, $METEO) {
    $c = fn($v, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v)), 0, $n);
    if ($B = $GLOBALS['BOUSSOLE'])
        return ['type' => 'fiche', 'pages' => [[['k' => 'sous', 't' => 'Vers ' . $c($B['vers'], 30)], ['k' => 'fleche', 'angle' => $B['cap']], ['k' => 'titre', 't' => $B['dist']],
            ['k' => 'texte', 't' => 'au ' . $B['dir'] . ' (' . $B['cap'] . '°)'], ['k' => 'petit', 't' => 'Tourne-moi pour que le N montre le nord']]]];
    if ($Pd = $GLOBALS['PENDU']) {
        $p = [['k' => 'sous', 't' => 'Pendu' . ($Pd['theme'] !== '' ? ' · ' . $c($Pd['theme'], 24) : '')], ['k' => 'pendu', 'erreurs' => $Pd['erreurs']], ['k' => 'titre', 't' => $Pd['masque']]];
        if ($Pd['fini'] !== '') $p[] = ['k' => 'texte', 't' => $Pd['fini'] === 'gagne' ? 'Gagné, bravo !' : 'Perdu… on refait une partie ?', 'fort' => true];
        else $p[] = ['k' => 'petit', 't' => $Pd['ratees'] ? 'Raté : ' . implode(' ', $Pd['ratees']) . ' (' . $Pd['erreurs'] . '/7)' : 'Dis une lettre !'];
        return ['type' => 'jeu', 'pages' => [$p]];
    }
    if ($GLOBALS['HABITUDES']) {   // une case pour aujourd'hui + la semaine en pastilles
        $l = agenda_lire()['habitudes'] ?? [];
        $faits = count(array_filter($l, fn($h) => in_array(date('Y-m-d'), $h['faits'], true)));
        $p = [['k' => 'sous', 't' => $l ? "$faits / " . count($l) . " aujourd'hui" : 'Mes objectifs'], ['k' => 'titre', 't' => 'Mes habitudes']];
        if (!$l) $p[] = ['k' => 'texte', 't' => 'Aucune habitude. Dis « ajoute l’habitude lire 20 minutes ».'];
        $lundi = strtotime('monday this week');
        foreach ($l as $h) {
            $sem = ''; for ($i = 0; $i < 7; $i++) { $j = date('Y-m-d', strtotime("+$i day", $lundi)); $sem .= in_array($j, $h['faits'], true) ? '1' : ($j === date('Y-m-d') ? '2' : '0'); }
            $serie = habitude_serie($h['faits']);
            $p[] = ['k' => 'case', 't' => $c($h['nom'] . ($h['objectif'] !== '' ? ' · ' . $h['objectif'] : ''), 60), 'id' => 'hab:' . $h['id'], 'fait' => in_array(date('Y-m-d'), $h['faits'], true)];
            $p[] = ['k' => 'semaine', 't' => $sem, 'l' => 'cette semaine', 'v' => $serie ? "série $serie j" : ''];
        }
        return ['type' => 'habitudes', 'pages' => [$p]];
    }
    if ($K = $GLOBALS['CHECKLIST']) {   // cases à cocher locales (pas enregistrées)
        $p = [['k' => 'sous', 't' => $c($K['sous'], 40)], ['k' => 'titre', 't' => 'Tu as pensé à…']];
        foreach (array_slice($K['objets'], 0, 12) as $o) $p[] = ['k' => 'case', 't' => $c($o, 60), 'id' => ''];
        $p[] = ['k' => 'petit', 't' => 'touche chaque chose quand tu l’as'];
        return ['type' => 'taches', 'pages' => [$p]];
    }
    if ($Bs = $GLOBALS['BARRES']) {
        $p = [['k' => 'sous', 't' => $c($Bs['sous'], 40)], ['k' => 'titre', 't' => $Bs['titre']]];
        $couleurs = ['#35E0FF', '#FFA94D', '#A78BFA', '#4ADE80', '#FF6B9A', '#FFD43B', '#8EC5FF', '#F1F5F9', '#5EEAD4', '#9AA6AD'];
        foreach (array_slice($Bs['barres'], 0, 10) as $i => $x) $p[] = ['k' => 'barre', 'l' => $c($x[0], 18), 'v' => $x[1], 'f' => $x[2], 'c' => $couleurs[$i % 10]];
        if (!$Bs['barres']) $p[] = ['k' => 'texte', 't' => 'Aucune dépense notée. Dis « j’ai dépensé 12 € au resto ».'];
        if ($Bs['note'] !== '') $p[] = ['k' => 'petit', 't' => $Bs['note']];
        return ['type' => 'fiche', 'pages' => [$p]];
    }
    if ($L = $GLOBALS['LIGNES']) {
        $p = [['k' => 'sous', 't' => $c($L['sous'], 40)], ['k' => 'titre', 't' => $c($L['titre'], 40)]];
        foreach ($L['lignes'] as $x) $p[] = ['k' => 'ligne', 'l' => $c($x[0], 24), 'v' => $c($x[1], 60)];
        return ['type' => 'fiche', 'pages' => [$p]];
    }
    if ($Q = $GLOBALS['QR']) return ['type' => 'fiche', 'pages' => [[['k' => 'qr', 't' => $Q['url']], ['k' => 'titre', 't' => $c($Q['titre'], 40)], ['k' => 'texte', 't' => $c($Q['texte'], 160)]]]];
    if ($V = $GLOBALS['REVISION']) {   // une page par carte : question, puis la réponse au toucher
        $pages = [];
        foreach ($V['cartes'] as $i => $k) $pages[] = [['k' => 'sous', 't' => $c($V['sujet'], 30) . ' · ' . ($i + 1) . '/' . count($V['cartes'])],
            ['k' => 'texte', 't' => $c($k['q'], 200), 'fort' => true], ['k' => 'reponse', 't' => $c($k['r'], 200), 'id' => $k['id']]];
        return ['type' => 'revision', 'pages' => $pages];
    }
    if ($H = $GLOBALS['HASARD']) {
        $p = [['k' => 'sous', 't' => $c($H['sous'], 40)], ['k' => 'titre', 't' => $c($H['titre'], 40)]];
        if (($H['texte'] ?? '') !== '') $p[] = ['k' => 'texte', 't' => $c($H['texte'], 80)];
        foreach (array_slice($H['liste'] ?? [], 1, 19) as $x) $p[] = ['k' => 'puce', 't' => $c($x, 40)];
        return ['type' => 'hasard', 'pages' => [$p]];
    }
    if ($T = $GLOBALS['TRAD']) {
        $p = [['k' => 'sous', 't' => 'En ' . $c($T['langue'], 20)], ['k' => 'titre', 't' => $c($T['traduction'], 160)]];
        if ($T['prononciation'] !== '') $p[] = ['k' => 'texte', 't' => '« ' . $c($T['prononciation'], 140) . ' »'];
        $p[] = ['k' => 'petit', 't' => 'Français : ' . $c($T['texte'], 160)];
        return ['type' => 'fiche', 'pages' => [$p]];
    }
    if ($E = $GLOBALS['EDT']) {
        $p = [['k' => 'sous', 't' => $E['jour']], ['k' => 'titre', 't' => 'Emploi du temps']];
        if (!$E['cours']) $p[] = ['k' => 'texte', 't' => 'Rien d’enregistré pour ce jour. Dicte-le-moi : « le lundi j’ai maths à 8 h… »'];
        foreach ($E['cours'] as $k) $p[] = ['k' => 'ligne', 'l' => $k['heure'], 'v' => $c($k['matiere'], 30) . ($k['salle'] !== '' ? ' · ' . $c($k['salle'], 10) : '')];
        $pages = [$p];
        if ($E['affaires'] || $E['devoirs']) {
            $q = [['k' => 'sous', 't' => 'À préparer'], ['k' => 'titre', 't' => 'Dans ton sac']];
            foreach ($E['affaires'] as $a) $q[] = ['k' => 'puce', 't' => $c($a, 40)];
            if ($E['devoirs']) $q[] = ['k' => 'sous', 't' => 'Devoirs à rendre'];
            foreach ($E['devoirs'] as $x) $q[] = ['k' => 'ligne', 'l' => $c($x['matiere'], 20), 'v' => $c($x['texte'], 60)];
            $pages[] = $q;
        }
        return ['type' => 'fiche', 'pages' => $pages];
    }
    if ($GLOBALS['MONTRER_TACHES'] && !$FICHE) {   // liste à cocher du doigt (les cases cochées depuis moins de 12 h restent visibles)
        $l = array_values(array_filter(agenda_lire()['taches'], fn($t) => empty($t['fait']) || time() - ($t['fait_t'] ?? 0) < 43200));
        $reste = count(array_filter($l, fn($t) => empty($t['fait'])));
        $p = [['k' => 'sous', 't' => $reste ? $reste . ' chose' . ($reste > 1 ? 's' : '') . ' à faire' : 'Tout est fait !'], ['k' => 'titre', 't' => 'Ma liste']];
        foreach (array_slice($l, 0, 25) as $t) $p[] = ['k' => 'case', 't' => $c($t['texte'], 80), 'id' => $t['id'], 'fait' => !empty($t['fait'])];
        if (!$l) $p[] = ['k' => 'texte', 't' => 'Ta liste est vide. Dis « ajoute ranger ma chambre ».'];
        $p[] = ['k' => 'petit', 't' => 'touche une ligne pour la cocher'];
        return ['type' => 'taches', 'pages' => [$p]];
    }
    if ($R = $GLOBALS['RECETTE']) {   // une page pour les ingrédients, puis une page par étape : on glisse pour avancer
        $pages = [array_merge([['k' => 'sous', 't' => $R['info'] !== '' ? $R['info'] : 'Recette'], ['k' => 'titre', 't' => $R['titre']], ['k' => 'sous', 't' => 'Ingrédients']],
                    array_map(fn($x) => ['k' => 'puce', 't' => $x], $R['ingredients']))];
        foreach ($R['etapes'] as $i => $e) $pages[] = [['k' => 'sous', 't' => 'Étape ' . ($i + 1) . ' / ' . count($R['etapes'])], ['k' => 'texte', 't' => $c($e, 300), 'fort' => true]];
        return ['type' => 'recette', 'pages' => $pages];
    }
    if ($D = $GLOBALS['DECOMPTE']) {
        return ['type' => 'decompte', 'pages' => [[['k' => 'sous', 't' => $c($D['evenement'], 40)], ['k' => 'titre', 't' => (string)$D['jours']],
            ['k' => 'texte', 't' => $D['jours'] === 0 ? "C'est aujourd'hui !" : 'jour' . ($D['jours'] > 1 ? 's' : '') . ' · le ' . date('d/m/Y', $D['date'])]]]];
    }
    if ($IT = $GLOBALS['ITINERAIRE']) {
        $modes = ['pied' => 'À pied', 'velo' => 'À vélo', 'voiture' => 'En voiture'];
        $p = [['k' => 'image', 'id' => 'p:' . $IT['plan'], 'l' => 'touche la carte pour l’agrandir'],
              ['k' => 'sous', 't' => ($modes[$IT['mode']] ?? '') . ' · ' . distance_texte($IT['metres'])],
              ['k' => 'titre', 't' => duree_texte($IT['minutes'])],
              ['k' => 'texte', 't' => $c($IT['de']['nom'], 40) . ' → ' . $c($IT['vers']['nom'], 40)]];
        foreach ($IT['etapes'] as $e) $p[] = ['k' => 'puce', 't' => $c($e, 90)];
        return ['type' => 'itineraire', 'pages' => [$p]];
    }
    if ($JEU) {
        $p = [['k' => 'sous', 't' => $c($JEU['titre'], 40)], ['k' => 'texte', 't' => $c($JEU['texte'], 220), 'fort' => true]];
        if ($JEU['choix']) $p[] = ['k' => 'choix', 'items' => array_map(fn($x) => $c($x, 40), $JEU['choix'])];
        if ($JEU['score'] !== '') $p[] = ['k' => 'ligne', 'l' => 'Score', 'v' => $c($JEU['score'], 20)];
        if ($JEU['info'] !== '') $p[] = ['k' => 'petit', 't' => $c($JEU['info'], 120)];
        return ['type' => 'jeu', 'pages' => [$p]];
    }
    if ($INFOS) {
        $pages = [];
        foreach ($INFOS['items'] as $i => $it) $pages[] = array_values(array_filter([
            !empty($it['image']['url']) ? ['k' => 'image', 'id' => vignette_id($it['image']['url']), 'l' => $c(credit_image($it['image']['url']), 70)] : null,
            ['k' => 'sous', 't' => ($i + 1) . '/' . count($INFOS['items']) . ($it['categorie'] !== '' ? ' · ' . $it['categorie'] : '')],
            ['k' => 'titre', 't' => $c($it['titre'], 90)], ['k' => 'texte', 't' => $c($it['resume'], 260)],
            $it['source'] !== '' ? ['k' => 'petit', 't' => $c($it['source'], 40)] : null]));
        return ['type' => 'infos', 'pages' => $pages];
    }
    if ($FICHE) {
        $p = [];
        $imgs = array_values(array_filter($FICHE['images'] ?? [], fn($i) => !empty($i['url'])));
        if ($imgs) $p[] = ['k' => 'image', 'id' => vignette_id($imgs[0]['url']), 'l' => $c(credit_image($imgs[0]['url']), 70)];
        $p[] = ['k' => 'titre', 't' => $c($FICHE['titre'], 60)];
        if (($FICHE['sous_titre'] ?? '') !== '') $p[] = ['k' => 'sous', 't' => $c($FICHE['sous_titre'], 60)];
        if (empty($FICHE['puces'])) $p[] = ['k' => 'texte', 't' => $c($FICHE['resume'], 320)];
        foreach (array_slice($FICHE['points'], 0, 6) as $pt)
            if (is_array($pt)) $p[] = ['k' => 'ligne', 'l' => $c($pt['label'] ?? '', 24), 'v' => $c($pt['valeur'] ?? '', 60)];
        foreach (array_slice($FICHE['puces'] ?? [], 0, 40) as $x) $p[] = ['k' => 'puce', 't' => $c($x, 50)];
        foreach (array_slice($imgs, 1, 2) as $im) $p[] = ['k' => 'image', 'id' => vignette_id($im['url']), 'l' => $c(credit_image($im['url']), 70)];
        return ['type' => 'fiche', 'pages' => [$p]];
    }
    if ($TABLEAU) {
        $p = [['k' => 'sous', 't' => 'Prochains départs'], ['k' => 'titre', 't' => $c($TABLEAU['de'], 30) . ' → ' . $c($TABLEAU['vers'], 30)]];
        foreach ($TABLEAU['departs'] as $d) $p[] = ['k' => 'depart', 'code' => $c($d['code'], 6), 'mode' => $c($d['mode'], 12),
            'c' => $d['couleur'] ?: '#4fd1ff', 'ct' => $d['couleur_texte'] ?: '#000000', 'dir' => $c($d['direction'], 40),
            'min' => (int)$d['minutes_avant_depart'], 'h' => date('H:i', strtotime($d['depart']))];
        return ['type' => 'tableau', 'pages' => [$p]];
    }
    if ($AGENDA) {
        $p = [['k' => 'titre', 't' => 'Ton agenda']];
        foreach (array_slice($AGENDA['rappels'], 0, 6) as $r) $p[] = ['k' => 'ligne', 'l' => date('d/m H:i', strtotime($r['quand'])), 'v' => $c($r['texte'], 60)];
        if ($AGENDA['taches']) $p[] = ['k' => 'sous', 't' => 'À faire'];
        foreach (array_slice($AGENDA['taches'], 0, 8) as $t) $p[] = ['k' => 'puce', 't' => $c($t['texte'], 60)];
        if (!$AGENDA['rappels'] && !$AGENDA['taches']) $p[] = ['k' => 'texte', 't' => 'Rien de prévu. Profite !'];
        return ['type' => 'agenda', 'pages' => [$p]];
    }
    if ($METEO) {
        $a = $METEO['actuel'];
        $p = [['k' => 'sous', 't' => $c($METEO['ville'], 30)],
              ['k' => 'meteo', 'code' => (int)($a['weather_code'] ?? 0), 'temp' => round($a['temperature_2m'] ?? 0) . '°',
               'info' => 'Ressenti ' . round($a['apparent_temperature'] ?? 0) . '° · vent ' . round($a['wind_speed_10m'] ?? 0) . ' km/h']];
        $j = $METEO['jours']; $noms = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
        foreach ($j['time'] ?? [] as $i => $date) $p[] = ['k' => 'jour', 'j' => $i === 0 ? "Auj." : $noms[(int)date('w', strtotime($date))],
            'code' => (int)($j['weather_code'][$i] ?? 0), 'min' => round($j['temperature_2m_min'][$i] ?? 0) . '°', 'max' => round($j['temperature_2m_max'][$i] ?? 0) . '°',
            'pluie' => (int)($j['precipitation_probability_max'][$i] ?? 0)];
        $pages = [$p];
        if (count($j['time'] ?? []) >= 4) {   // la semaine en graphique, sur une deuxième page
            $it = [];
            foreach (array_slice($j['time'], 0, 7) as $i => $date) $it[] = ($i === 0 ? 'Auj.' : $noms[(int)date('w', strtotime($date))]) . '|' . round($j['temperature_2m_min'][$i] ?? 0) . '|' . round($j['temperature_2m_max'][$i] ?? 0) . '|' . (int)($j['precipitation_probability_max'][$i] ?? 0);
            $pages[] = [['k' => 'sous', 't' => $c($METEO['ville'], 30)], ['k' => 'titre', 't' => 'La semaine'], ['k' => 'graphe', 'items' => $it]];
        }
        return ['type' => 'meteo', 'pages' => $pages];
    }
    return null;
}

if ($a === 'ia' || $a === 'ia_flux') {
    $FLUX = $a === 'ia_flux';
    $in = input_json();
    $ficheOuverte = trim(mb_substr(str_replace(['«', '»', '"'], '', (string)($in['fiche_ouverte'] ?? '')), 0, 120));
    $messages = [];
    foreach (array_slice($in['messages'] ?? [], -12) as $m) {
        if (in_array($m['role'] ?? '', ['user', 'assistant'], true) && trim((string)($m['content'] ?? '')) !== '')
            $messages[] = ['role' => $m['role'], 'content' => mb_substr((string)$m['content'], 0, 2000)];
    }
    while ($messages && $messages[0]['role'] !== 'user') array_shift($messages);
    if (!$messages) json_out(['erreur' => 'message vide'], 400);
    // plafond de questions par jour : la facture ne peut pas s'envoler
    if ($QUOTA_JOUR > 0 && (usage_lire()[date('Y-m-d')]['questions'] ?? 0) >= $QUOTA_JOUR) {
        $texte = "J'ai beaucoup parlé aujourd'hui, je me repose un peu. On se retrouve demain ! Les réveils, minuteurs et applis du boîtier marchent toujours.";
        if ($FLUX) { header('Content-Type: text/event-stream'); sse('texte', ['t' => $texte]); sse('fin', ['reponse' => $texte]); exit; }
        json_out($APPAREIL ? ['reponse' => $texte, 'humeur' => 'dort', 'suite' => false, 'actions' => [], 'ecran' => null, 'jeu_secret' => '', 'langue' => '', 'debit' => 0] : ['reponse' => $texte]);
    }
    usage_noter(null, true);

    // photo jointe à la dernière question (JPEG en base64, 3 Mo max)
    $image = (string)($in['image'] ?? '');
    if ($image !== '' && strlen($image) < 4000000 && preg_match('#^[A-Za-z0-9+/=]+$#', $image) && end($messages)['role'] === 'user') {
        $k = array_key_last($messages);
        $messages[$k]['content'] = [
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $image]],
            ['type' => 'text', 'text' => preg_replace('/^\[photo\]\s*/u', '', $messages[$k]['content'])],
        ];
    }
    $secretJeu = mb_substr(trim((string)($in['jeu_secret'] ?? '')), 0, 120);
    $blindTitre = mb_substr(trim(str_replace(['«', '»', '"'], '', (string)($in['blindtest'] ?? ''))), 0, 120);
    $devoirs = !empty($in['devoirs']);
    $OUTILS[] = ['name' => 'proposer',
        'description' => "Propose 2 ou 3 suites utiles, affichées en boutons à toucher sous ta réponse (« Mets-moi un rappel », « Montre la carte », « Et demain ? »). "
                       . "Chaque idée est une phrase courte que l'utilisateur pourrait te dire, à la première personne. À utiliser après une réponse d'information ou d'aide, pas pour une simple discussion.",
        'input_schema' => ['type' => 'object', 'properties' => ['idees' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 3]], 'required' => ['idees']]];
    $OUTILS[] = ['name' => 'perturbations',
        'description' => "État du trafic en direct d'une ligne d'Île-de-France (travaux, incidents, retards) : « le RER A marche ? », « y a des problèmes sur la ligne 13 ? ».",
        'input_schema' => ['type' => 'object', 'properties' => ['ligne' => ['type' => 'string', 'description' => 'RER A, Métro 13, Bus 72, Transilien L…']], 'required' => ['ligne']]];
    $OUTILS[] = ['name' => 'vacances_scolaires',
        'description' => "Dates officielles des prochaines vacances scolaires (zone C = Paris/Île-de-France par défaut) : « c'est quand les vacances ? ».",
        'input_schema' => ['type' => 'object', 'properties' => ['zone' => ['type' => 'string', 'enum' => ['A', 'B', 'C']]]]];
    $OUTILS[] = ['name' => 'jours_feries', 'description' => "Prochains jours fériés en France (« c'est quand le prochain pont ? »).",
        'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
    $OUTILS[] = ['name' => 'calcul',
        'description' => "Calcule exactement une expression (+ - * / ^ %, parenthèses, sqrt, pourcentages comme « 15% de 80 » → 0.15*80). À utiliser pour tout calcul non trivial.",
        'input_schema' => ['type' => 'object', 'properties' => ['expression' => ['type' => 'string']], 'required' => ['expression']]];
    $OUTILS[] = ['name' => 'recette',
        'description' => "Affiche une recette pas à pas : la liste des ingrédients puis une page par étape (on glisse pour passer à la suivante). "
                       . "Adapte les quantités au nombre de personnes demandé. Ensuite, à l'oral, lis seulement l'étape demandée (« suivant », « l'étape 3 »).",
        'input_schema' => ['type' => 'object', 'properties' => ['titre' => ['type' => 'string'], 'personnes' => ['type' => 'integer'], 'duree' => ['type' => 'string'],
            'ingredients' => ['type' => 'array', 'items' => ['type' => 'string']], 'etapes' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['titre', 'ingredients', 'etapes']]];
    $OUTILS[] = ['name' => 'notes',
        'description' => "Carnet de notes : « note que… », « relis mes notes », « efface la note sur… ». action : ajouter (texte), voir, supprimer (texte = mot présent dans la note).",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'voir', 'supprimer']], 'texte' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'compte_a_rebours',
        'description' => "Compte les jours jusqu'à une date (« combien de jours avant Noël / mon anniversaire / les vacances ? ») et l'affiche en grand. date au format AAAA-MM-JJ (la prochaine occurrence).",
        'input_schema' => ['type' => 'object', 'properties' => ['evenement' => ['type' => 'string'], 'date' => ['type' => 'string']], 'required' => ['evenement', 'date']]];
    $OUTILS[] = ['name' => 'anniversaires',
        'description' => "Carnet d'anniversaires : « retiens que l'anniversaire de Jules est le 12 mars », « c'est quand les prochains anniversaires ? ». action : ajouter (nom, date JJ/MM, annee de naissance facultative), voir, supprimer (nom).",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'voir', 'supprimer']], 'nom' => ['type' => 'string'],
            'date' => ['type' => 'string', 'description' => 'JJ/MM'], 'annee' => ['type' => 'integer']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'devoirs',
        'description' => "Cahier de textes : « j'ai un exercice de maths pour jeudi », « qu'est-ce que j'ai pour demain ? », « j'ai fini l'anglais ». action : ajouter (matiere, texte, pour = AAAA-MM-JJ), voir, fait (matiere ou mot du texte).",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'voir', 'fait']], 'matiere' => ['type' => 'string'],
            'texte' => ['type' => 'string'], 'pour' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'argent',
        'description' => "Tirelire / argent de poche : « j'ai reçu 20 € de mamie », « j'ai dépensé 5 € en bonbons », « il me reste combien ? ». action : ajouter, depenser (montant en euros, motif), voir.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'depenser', 'voir']], 'montant' => ['type' => 'number'], 'motif' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'liste_taches',
        'description' => "Affiche la liste des choses à faire avec des cases à cocher du doigt sur l'écran (« montre ma liste », « qu'est-ce que j'ai à faire ? »). "
                       . "Pour ajouter ou retirer, utilise ajouter_tache / terminer_tache : la liste s'affiche ensuite toute seule.",
        'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
    $OUTILS[] = ['name' => 'emploi_du_temps',
        'description' => "Emploi du temps de l'école. action definir : enregistre les cours d'un jour (jour = lundi…samedi, cours = [{heure HH:MM, matiere, salle}]) ; "
                       . "action voir : affiche les cours d'un jour (jour = aujourdhui, demain, ou lundi…samedi), les affaires à prendre et les devoirs pour ce jour-là. "
                       . "« J'ai quoi demain ? », « mon emploi du temps du jeudi ».",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['definir', 'voir', 'effacer']], 'jour' => ['type' => 'string'],
            'cours' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['heure' => ['type' => 'string'], 'matiere' => ['type' => 'string'], 'salle' => ['type' => 'string']]]]],
            'required' => ['action']]];
    $OUTILS[] = ['name' => 'traduire',
        'description' => "Affiche une traduction en grand sur l'écran et fait parler la voix dans la langue étrangère. Tu fais toi-même la traduction (naturelle, du quotidien) "
                       . "et tu la donnes ici, avec le code de langue (en-US, es-ES, de-DE, it-IT, pt-PT, ar-SA, zh-CN, ja-JP…) et une aide à la prononciation pour un francophone si utile. "
                       . "Ensuite, dans ta réponse, dis simplement : « En anglais, on dit : … » suivi de la traduction exacte.",
        'input_schema' => ['type' => 'object', 'properties' => ['texte' => ['type' => 'string'], 'traduction' => ['type' => 'string'], 'langue' => ['type' => 'string', 'description' => 'nom en français : anglais, espagnol…'],
            'code' => ['type' => 'string'], 'prononciation' => ['type' => 'string']], 'required' => ['texte', 'traduction', 'langue', 'code']]];
    $OUTILS[] = ['name' => 'voiture',
        'description' => "Se souvenir d'où la voiture (ou le vélo, la trottinette) est garée. action garer : retient l'endroit (lieu donné, sinon la position partagée depuis le téléphone) ; "
                       . "action retrouver : montre le trajet à pied depuis là où on est ; action oublier.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['garer', 'retrouver', 'oublier']], 'lieu' => ['type' => 'string'],
            'note' => ['type' => 'string', 'description' => 'niveau du parking, place, couleur…'], 'vehicule' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'hasard',
        'description' => "Tirage au sort vraiment aléatoire, affiché en grand : lancer de dés (nombre, faces), pile ou face, nombre entre min et max, ou choisir parmi des options "
                       . "(« qui fait la vaisselle entre Léo, Diane et moi ? », « tire au sort l'ordre de passage »). N'invente jamais le résultat : utilise toujours cet outil.",
        'input_schema' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'enum' => ['de', 'piece', 'nombre', 'choisir', 'ordre']], 'nombre' => ['type' => 'integer'],
            'faces' => ['type' => 'integer'], 'min' => ['type' => 'integer'], 'max' => ['type' => 'integer'], 'options' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['type']]];
    $OUTILS[] = ['name' => 'cuisson',
        'description' => "Minuteur de cuisson qui connaît les temps : « des pâtes al dente », « un œuf mollet », « du riz basmati », « un steak saignant ». Lance le minuteur avec le bon nom. aliment + cuisson facultative (al dente, mollet, bien cuit, croquant).",
        'input_schema' => ['type' => 'object', 'properties' => ['aliment' => ['type' => 'string'], 'cuisson' => ['type' => 'string']], 'required' => ['aliment']]];
    $OUTILS[] = ['name' => 'prix_essence',
        'description' => "Stations-service les moins chères autour d'un lieu (ou de la position partagée, sinon de sa ville), prix officiels du jour (data.economie.gouv.fr). "
                       . "carburant : gazole, sp95, e10, sp98, e85, gplc.",
        'input_schema' => ['type' => 'object', 'properties' => ['carburant' => ['type' => 'string', 'enum' => ['gazole', 'sp95', 'e10', 'sp98', 'e85', 'gplc']], 'lieu' => ['type' => 'string'],
            'rayon_km' => ['type' => 'integer']], 'required' => ['carburant']]];
    $OUTILS[] = ['name' => 'revision',
        'description' => "Cartes de révision (flashcards). action creer : ajoute des cartes {question, reponse} à un sujet (tu peux les écrire toi-même à partir de la leçon qu'on te dicte "
                       . "ou du thème demandé : 10 à 20 cartes courtes et justes) ; action reviser : affiche une série de cartes à l'écran (question, on touche pour voir la réponse, "
                       . "puis « Je savais » / « À revoir ») en commençant par les moins sues ; action voir : liste les sujets et le pourcentage su ; action supprimer : efface un sujet.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['creer', 'reviser', 'voir', 'supprimer']], 'sujet' => ['type' => 'string'],
            'cartes' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['question' => ['type' => 'string'], 'reponse' => ['type' => 'string']]]],
            'nombre' => ['type' => 'integer']], 'required' => ['action']]];
    if ($APPAREIL) $OUTILS[] = ['name' => 'blind_test',
        'description' => "Lance un blind test : une radio musicale joue un morceau pendant 20 secondes, l'utilisateur devine le titre ou l'artiste, puis l'écran montre la réponse. "
                       . "style facultatif : hits, pop, rap, rock, années 80, années 2000, variété française, électro. Annonce-le en une phrase courte (« C'est parti, ouvre grand les oreilles ! ») "
                       . "sans jamais citer de titre.",
        'input_schema' => ['type' => 'object', 'properties' => ['style' => ['type' => 'string']]]];
    $OUTILS[] = ['name' => 'spotify',
        'description' => "Télécommande Spotify (la musique joue sur le téléphone, l'ordi ou l'enceinte de l'utilisateur, pas sur toi). action : connecter (affiche un QR code à scanner, à faire une seule fois), "
                       . "jouer (recherche + type titre / artiste / album / playlist : « mets Angèle », « lance ma playlist chill », « joue Bohemian Rhapsody »), pause, reprendre, suivant, precedent, "
                       . "volume (niveau 0-100), en_cours (« c'est quoi ce son ? »), aimer (ajoute le titre aux likes), appareils, transferer (appareil : « mets la musique sur l'enceinte du salon »), "
                       . "aleatoire (actif true/false), file (recherche : « ajoute ce titre à la suite »), playlists (« mes playlists »), telecommande (« la télécommande Spotify »). "
                       . "jouer + type playlist cherche d'abord dans SES playlists ; « mes titres likés » = recherche 'titres likés' type playlist. "
                       . "Pour la radio sur ton propre haut-parleur, utilise plutôt jouer_radio.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['connecter', 'jouer', 'pause', 'reprendre', 'suivant', 'precedent', 'volume', 'en_cours', 'aimer', 'appareils', 'transferer', 'aleatoire', 'file', 'playlists', 'telecommande']],
            'recherche' => ['type' => 'string'], 'actif' => ['type' => 'boolean'], 'type' => ['type' => 'string', 'enum' => ['titre', 'artiste', 'album', 'playlist']], 'niveau' => ['type' => 'integer'], 'appareil' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'qualite_air', 'description' => "Qualité de l'air et pollens du moment (indice européen, particules fines, ozone, pollens). lieu facultatif (sa ville par défaut).",
        'input_schema' => ['type' => 'object', 'properties' => ['lieu' => ['type' => 'string']]]];
    $OUTILS[] = ['name' => 'soleil_lune', 'description' => "Lever et coucher du soleil, durée du jour, aube, crépuscule et phase de la lune, pour un lieu et une date (AAAA-MM-JJ, aujourd'hui par défaut).",
        'input_schema' => ['type' => 'object', 'properties' => ['lieu' => ['type' => 'string'], 'date' => ['type' => 'string']]]];
    $OUTILS[] = ['name' => 'velib', 'description' => "Stations Vélib' les plus proches (Paris et alentours) avec les vélos mécaniques, électriques et les places libres en direct. lieu facultatif (position partagée sinon).",
        'input_schema' => ['type' => 'object', 'properties' => ['lieu' => ['type' => 'string']]]];
    $OUTILS[] = ['name' => 'pomodoro', 'description' => "Lance une séance Pomodoro sur l'écran : travail (25 min par défaut) puis pause (5 min), enchaînés tout seuls jusqu'à ce qu'on l'arrête. arreter = true pour « arrête le pomodoro ».",
        'input_schema' => ['type' => 'object', 'properties' => ['travail_min' => ['type' => 'integer'], 'pause_min' => ['type' => 'integer'], 'arreter' => ['type' => 'boolean']]]];
    $OUTILS[] = ['name' => 'rappel_recurrent',
        'description' => "Rappels qui reviennent chaque semaine (« rappelle-moi de sortir les poubelles jaunes tous les mardis à 19 h », « arroser les plantes le dimanche à 10 h », « médicament tous les jours à 8 h »). "
                       . "action ajouter (texte, heure HH:MM, jours 0=dimanche…6=samedi, vide = tous les jours), voir, supprimer (texte).",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'voir', 'supprimer']], 'texte' => ['type' => 'string'], 'heure' => ['type' => 'string'],
            'jours' => ['type' => 'array', 'items' => ['type' => 'integer']]], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'programme_tele', 'description' => "Programme télé des chaînes de la TNT : moment = ce_soir (par défaut), maintenant, deuxieme_partie ; chaine facultative (« qu'est-ce qu'il y a sur M6 ? »).",
        'input_schema' => ['type' => 'object', 'properties' => ['moment' => ['type' => 'string', 'enum' => ['maintenant', 'ce_soir', 'deuxieme_partie']], 'chaine' => ['type' => 'string']]]];
    $OUTILS[] = ['name' => 'films_cinema', 'description' => "Films à l'affiche au cinéma en France, avec affiche et résumé. Pour les horaires des séances, utilise ensuite la recherche web avec sa ville.",
        'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
    $OUTILS[] = ['name' => 'direction', 'description' => "Boussole : distance et direction (nord, nord-est…) d'un lieu ou d'un repère enregistré, depuis la position partagée (ou sa ville, ou « depuis »). Affiche une flèche sur une rose des vents.",
        'input_schema' => ['type' => 'object', 'properties' => ['vers' => ['type' => 'string'], 'depuis' => ['type' => 'string']], 'required' => ['vers']]];
    $OUTILS[] = ['name' => 'dictee', 'description' => "Dictée : action nouvelle (tu écris toi-même un texte adapté au niveau demandé, CE1 à 3e, 3 à 6 phrases, avec des pièges d'accord) ; action lire avant chaque passage que tu dictes (la voix ralentit) ; "
                       . "action correction : affiche le texte pour corriger.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['nouvelle', 'lire', 'correction']], 'texte' => ['type' => 'string'], 'titre' => ['type' => 'string']], 'required' => ['action']]];
    if ($APPAREIL) {
        $OUTILS[] = ['name' => 'seance_sport', 'description' => "Lance une séance de sport guidée sur l'écran : chaque exercice avec un minuteur, le repos, et la voix qui annonce la suite. "
                       . "type : abdos, cardio, jambes, bras, etirements, reveil, complet ; minutes (3 à 25) ; niveau facile ou moyen. Exercices sans matériel, sans danger.",
            'input_schema' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'enum' => ['abdos', 'cardio', 'etirements', 'jambes', 'bras', 'complet', 'reveil']], 'minutes' => ['type' => 'integer'],
                'niveau' => ['type' => 'string', 'enum' => ['facile', 'moyen']]]]];
        $OUTILS[] = ['name' => 'ne_pas_deranger', 'description' => "Mode ne pas déranger : plus de propositions ni de sonnerie de rappel (les réveils et minuteurs sonnent quand même). "
                       . "action activer (minutes, ou jusqua HH:MM) ; desactiver.",
            'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['activer', 'desactiver']], 'minutes' => ['type' => 'integer'], 'jusqua' => ['type' => 'string']], 'required' => ['action']]];
    }
    $OUTILS[] = ['name' => 'defi_du_jour', 'description' => "Défi du jour (un par jour, avec une série de jours réussis) : action voir (montre le défi ou dit qu'il faut le créer), creer (type, question, reponse, indice), repondre (reussi).",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['voir', 'creer', 'repondre']], 'type' => ['type' => 'string'], 'question' => ['type' => 'string'],
            'reponse' => ['type' => 'string'], 'indice' => ['type' => 'string'], 'reussi' => ['type' => 'boolean']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'cadeaux', 'description' => "Liste d'idées de cadeaux par personne : action ajouter (personne, idee, prix facultatif), voir (personne facultative), offert (personne, idee), supprimer.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'voir', 'offert', 'supprimer']], 'personne' => ['type' => 'string'], 'idee' => ['type' => 'string'], 'prix' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'depenses', 'description' => "Dépenses du mois par catégorie, avec un graphique : action ajouter (montant en €, categorie : courses, restaurant, transport, loisirs, vêtements, maison, santé, abonnements, cadeaux, autre ; motif), "
                       . "voir (mois AAAA-MM facultatif), annuler_derniere. Différent de la tirelire (argent).",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'voir', 'annuler_derniere']], 'montant' => ['type' => 'number'], 'categorie' => ['type' => 'string'],
            'motif' => ['type' => 'string'], 'mois' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'horaires_magasin', 'description' => "Horaires d'ouverture d'un magasin ou d'un lieu proche (« le Lidl est ouvert ? », « la pharmacie ferme à quelle heure ? »), d'après OpenStreetMap, autour de la position partagée ou de sa ville.",
        'input_schema' => ['type' => 'object', 'properties' => ['magasin' => ['type' => 'string'], 'lieu' => ['type' => 'string']], 'required' => ['magasin']]];
    $OUTILS[] = ['name' => 'code_route', 'description' => "Entraînement au code de la route : action voir (statistiques), resultat (bonne : true/false, après chaque question), fin_serie (score, sur). Les questions se posent avec afficher_jeu.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['voir', 'resultat', 'fin_serie']], 'bonne' => ['type' => 'boolean'], 'score' => ['type' => 'integer'], 'sur' => ['type' => 'integer']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'menu_semaine', 'description' => "Menu des dîners de la semaine : action creer (jours = [{jour, plat}] × 7, ingredients = les ingrédients principaux, ajouter_aux_courses = true pour remplir la liste de courses), voir.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['creer', 'voir']], 'jours' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['jour' => ['type' => 'string'], 'plat' => ['type' => 'string']]]],
            'ingredients' => ['type' => 'array', 'items' => ['type' => 'string']], 'ajouter_aux_courses' => ['type' => 'boolean']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'actualites', 'description' => "Les derniers titres de franceinfo (theme : une, france, monde, sport, sciences, culture, economie, tech) pour faire un résumé de l'actu en 1 minute.",
        'input_schema' => ['type' => 'object', 'properties' => ['theme' => ['type' => 'string', 'enum' => ['une', 'france', 'monde', 'sport', 'sciences', 'culture', 'economie', 'tech']]]]];
    $OUTILS[] = ['name' => 'checklist_depart', 'description' => "Liste anti-oubli avant de partir (clés, téléphone…, plus les affaires de l'emploi du temps et le parapluie s'il pleut), avec des cases à cocher. "
                       . "action voir ; regler (heure HH:MM, jours 0-6, par défaut en semaine : elle s'affiche toute seule à cette heure) ; arreter ; objets = la liste à retenir si on la change.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['voir', 'regler', 'arreter']], 'heure' => ['type' => 'string'],
            'jours' => ['type' => 'array', 'items' => ['type' => 'integer']], 'objets' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['action']]];
    if ($APPAREIL) {
        $OUTILS[] = ['name' => 'pauses_ecran', 'description' => "Rappels de pause écran pendant qu'on joue ou qu'on travaille : toutes les X minutes (45 par défaut) pendant Y heures, avec une idée de pause. action lancer ou arreter.",
            'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['lancer', 'arreter']], 'toutes_les_min' => ['type' => 'integer'], 'pendant_heures' => ['type' => 'integer']], 'required' => ['action']]];
        $OUTILS[] = ['name' => 'mode_ecole', 'description' => "Mode école : le boîtier s'éteint et ne parle plus du tout (ni voix, ni sonnerie, ni réveil, le toucher ne fait rien) jusqu'à une heure donnée (jusqua HH:MM, 17 h par défaut) ou pendant X minutes. "
                       . "On en sort par un appui long de 3 secondes sur BOOT. Il peut aussi se mettre tout seul en semaine (page de réglages).",
            'input_schema' => ['type' => 'object', 'properties' => ['jusqua' => ['type' => 'string'], 'minutes' => ['type' => 'integer']]]];
        $OUTILS[] = ['name' => 'mode_invite', 'description' => "Active le mode invité quand des amis ou de la famille passent : tu caches toutes les infos privées. Il s'arrête par un appui long sur BOOT ou au bout de 4 h.",
            'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
    }
    $OUTILS[] = ['name' => 'habitudes', 'description' => "Objectifs et habitudes de tous les jours (lire 20 min, sport, boire de l'eau, ranger…) avec la semaine en pastilles et la série de jours d'affilée. "
                       . "action ajouter (nom, objectif facultatif), cocher (nom, jour facultatif, aujourd'hui par défaut), decocher, voir, supprimer. On peut aussi cocher du doigt sur l'écran.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'cocher', 'decocher', 'voir', 'supprimer']], 'nom' => ['type' => 'string'],
            'objectif' => ['type' => 'string'], 'jour' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'pendu', 'description' => "Jeu du pendu à la voix : action nouveau (tu choisis un mot français adapté à son âge, theme facultatif), lettre (une lettre), mot (proposer le mot entier), voir. 7 erreurs maximum ; la potence se dessine sur l'écran.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['nouveau', 'lettre', 'mot', 'voir']], 'mot' => ['type' => 'string'], 'lettre' => ['type' => 'string'], 'theme' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'corvees', 'description' => "Tour des corvées de la maison : action definir (membres, taches), voir (qui fait quoi cette semaine : ça tourne chaque lundi), fait (personne, points 1-5 : ajoute des points), remise_a_zero.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['definir', 'voir', 'fait', 'remise_a_zero']], 'membres' => ['type' => 'array', 'items' => ['type' => 'string']],
            'taches' => ['type' => 'array', 'items' => ['type' => 'string']], 'personne' => ['type' => 'string'], 'points' => ['type' => 'integer']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'journal', 'description' => "Journal du soir : action ecrire (moments = 1 à 3 choses bien de sa journée, avec ses mots), relire (date AAAA-MM-JJ facultative, sinon le dernier jour), hasard (un jour au hasard pour se souvenir).",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ecrire', 'relire', 'hasard']], 'moments' => ['type' => 'array', 'items' => ['type' => 'string']], 'date' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'ephemeride', 'description' => "Ce jour-là dans l'histoire : grands événements et personnes célèbres nées ce jour (Wikipédia), avec photos. date facultative.",
        'input_schema' => ['type' => 'object', 'properties' => ['date' => ['type' => 'string']]]];
    $OUTILS[] = ['name' => 'abonnements', 'description' => "Abonnements (Netflix, Spotify, forfait, salle de sport…) : action ajouter (nom, prix, periode mois/an/semaine, jour_renouvellement 1-31), voir (total par mois et par an, prochains prélèvements), supprimer.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'voir', 'supprimer']], 'nom' => ['type' => 'string'], 'prix' => ['type' => 'number'],
            'periode' => ['type' => 'string', 'enum' => ['mois', 'an', 'semaine']], 'jour_renouvellement' => ['type' => 'integer']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'a_regarder', 'description' => "Liste de films et séries : action ajouter (titre, type film/série/anime/documentaire, ou = plateforme), vu (titre, note sur 10), voir (à regarder), deja_vus (classés par note), idee (en proposer un ce soir), supprimer.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'vu', 'voir', 'deja_vus', 'idee', 'supprimer']], 'titre' => ['type' => 'string'],
            'type' => ['type' => 'string', 'enum' => ['film', 'série', 'anime', 'documentaire']], 'ou' => ['type' => 'string'], 'note' => ['type' => 'integer']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'jeux_video', 'description' => "Bibliothèque de jeux vidéo : action ajouter (titre, etat possede/envie/en_cours/fini, console, sortie AAAA-MM-JJ pour un jeu pas encore sorti), voir (etat facultatif pour filtrer), supprimer. Pour les sorties et les prix, recherche web.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'voir', 'supprimer']], 'titre' => ['type' => 'string'],
            'etat' => ['type' => 'string', 'enum' => ['possede', 'envie', 'en_cours', 'fini']], 'console' => ['type' => 'string'], 'sortie' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'carnet_sport', 'description' => "Carnet de sport : action noter (sport, minutes, distance_km facultative, performance libre : « 20 pompes », « 5 km en 28 min »), voir (minutes par semaine sur 6 semaines, records), annuler_derniere.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['noter', 'voir', 'annuler_derniere']], 'sport' => ['type' => 'string'], 'minutes' => ['type' => 'integer'],
            'distance_km' => ['type' => 'number'], 'performance' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'prets', 'description' => "Objets prêtés ou empruntés : action preter (objet, personne, sens prete/emprunte), rendu (objet et/ou personne), voir.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['preter', 'rendu', 'voir']], 'objet' => ['type' => 'string'], 'personne' => ['type' => 'string'],
            'sens' => ['type' => 'string', 'enum' => ['prete', 'emprunte']]], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'suivi_colis', 'description' => "Suivi de colis La Poste, Colissimo et Chronopost : action ajouter (numero, nom : « les baskets »), voir (tous les colis suivis, ou un numero), supprimer.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'voir', 'supprimer']], 'numero' => ['type' => 'string'], 'nom' => ['type' => 'string']], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'courses',
        'description' => "Liste de courses partagée. action : ajouter (articles), retirer (articles), vider, voir. Affiche ensuite la liste sur l'écran.",
        'input_schema' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'enum' => ['ajouter', 'retirer', 'vider', 'voir']],
            'articles' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['action']]];
    $OUTILS[] = ['name' => 'convertir_monnaie',
        'description' => "Convertit une somme d'une monnaie à une autre avec le taux officiel du jour (Banque centrale européenne). Codes ISO : EUR, USD, GBP, JPY, CHF…",
        'input_schema' => ['type' => 'object', 'properties' => ['montant' => ['type' => 'number'], 'de' => ['type' => 'string'], 'vers' => ['type' => 'string']], 'required' => ['montant', 'de', 'vers']]];
    $OUTILS[] = ['name' => 'ma_position',
        'description' => "Donne la position que l'utilisateur a partagée depuis son téléphone (bouton « Partager ma position » de sa page Komi, valable 45 min) et l'affiche sur une carte. "
                       . "Pour un trajet depuis l'endroit où il est, mets de = « ici » dans itineraire.",
        'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
    if ($APPAREIL) {
        $FLUX = false;
        $OUTILS[] = ['name' => 'montrer_carte',
            'description' => "Affiche une belle carte sur l'écran rond, centrée sur un lieu (adresse, monument, ville, pays), avec un repère qui pulse. "
                           . "« montre-moi la tour Eiffel sur une carte », « où est le Japon ? ». zoom : 18 tout près, 17 rue, 15 quartier, 12 ville, 9 région, 6 pays, 3 continent.",
            'input_schema' => ['type' => 'object', 'properties' => ['lieu' => ['type' => 'string'], 'zoom' => ['type' => 'integer']], 'required' => ['lieu']]];
        $OUTILS[] = ['name' => 'poser_repere',
            'description' => "Pose et retient un repère nommé sur la carte (« pose un repère chez Jules au 12 rue X », « retiens mon école : … »), puis l'affiche. "
                           . "Il faut un lieu précis (adresse ou nom connu) : si l'utilisateur dit « ici » ou « chez moi » sans adresse, demande-la.",
            'input_schema' => ['type' => 'object', 'properties' => ['nom' => ['type' => 'string', 'description' => 'Nom court du repère : Maison, École, Chez Jules…'], 'lieu' => ['type' => 'string']], 'required' => ['nom', 'lieu']]];
        $OUTILS[] = ['name' => 'itineraire',
            'description' => "Calcule un itinéraire et l'affiche (carte avec le trajet + étapes) : « comment aller à la tour Eiffel à pied », « emmène-moi chez Jules à vélo », "
                           . "« combien de temps en voiture jusqu'à Lyon ». mode : pied, velo, voiture. Le départ par défaut est sa ville ($TA_VILLE) sauf s'il dit d'où il part ; "
                           . "un repère enregistré (Maison, École…) peut servir de départ ou d'arrivée. Pour le métro/RER/bus, utilise plutôt prochains_departs.",
            'input_schema' => ['type' => 'object', 'properties' => ['de' => ['type' => 'string'], 'vers' => ['type' => 'string'],
                'mode' => ['type' => 'string', 'enum' => ['pied', 'velo', 'voiture']]], 'required' => ['de', 'vers', 'mode']]];
        $OUTILS[] = ['name' => 'voir_reperes', 'description' => "Affiche la carte avec tous les repères enregistrés (ou ceux dont le nom contient « filtre ») et renvoie leur liste.",
            'input_schema' => ['type' => 'object', 'properties' => ['filtre' => ['type' => 'string']]]];
        $OUTILS[] = ['name' => 'supprimer_repere', 'description' => "Supprime les repères dont le nom contient ce texte.",
            'input_schema' => ['type' => 'object', 'properties' => ['nom' => ['type' => 'string']], 'required' => ['nom']]];
        $OUTILS[] = ['name' => 'regler_alarme',
            'description' => "Règle un réveil / une alarme sur le boîtier, qui revient chaque jour choisi (« réveille-moi à 7 h en semaine », « alarme à 6 h 45 tous les jours », "
                           . "« réveil à 9 h samedi »). jours : liste de 0 (dimanche) à 6 (samedi) ; liste vide = une seule fois, à la prochaine occurrence de l'heure. "
                           . "Au réveil, il fait aussi le briefing du matin.",
            'input_schema' => ['type' => 'object', 'properties' => ['heure' => ['type' => 'string', 'description' => 'HH:MM'],
                'jours' => ['type' => 'array', 'items' => ['type' => 'integer']], 'nom' => ['type' => 'string', 'description' => 'Réveil, Sport, Médicaments…']], 'required' => ['heure']]];
        $OUTILS[] = ['name' => 'supprimer_alarme', 'description' => "Supprime les alarmes à cette heure (HH:MM), ou toutes si heure = « toutes ».",
            'input_schema' => ['type' => 'object', 'properties' => ['heure' => ['type' => 'string']], 'required' => ['heure']]];
        $OUTILS[] = ['name' => 'voir_alarmes', 'description' => "Liste les alarmes réglées.", 'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
        $OUTILS[] = ['name' => 'afficher_appareil',
            'description' => "Montre une carte sur ton écran rond. quoi = 'heure' (grande horloge, date, minuteurs en cours) pour « quelle heure est-il ? » ; "
                           . "quoi = 'appareil' (batterie, Wi-Fi, adresse de la page de réglages, code) pour « ta batterie », « tes infos », « comment te régler ». quoi = 'aide' : le petit tutoriel (« comment tu marches ? », « aide-moi à t'utiliser »). quoi = 'metronome' (« un métronome à 100 » → bpm 100), 'accordeur' (« accorde ma guitare »), 'piece' (pile ou face sans parler), 'spotify' (la télécommande Spotify), 'roue' (« fais tourner la roue » sans choix donnés : oui, non, peut-être, demain ; avec des choix, utilise hasard), 'nouveautes' (« quoi de neuf dans ta mise à jour ? »). quoi = 'radar' : radar sonore façon jeu vidéo, il montre d'où vient un bruit et si c'est une voix, un choc ou de la musique (« d'où vient ce bruit ? », « radar sonore », « l'ESP des sons »). quoi = 'snake' : le jeu du serpent (« on joue à Snake »).",
            'input_schema' => ['type' => 'object', 'properties' => ['quoi' => ['type' => 'string', 'enum' => ['heure', 'appareil', 'lampe', 'chrono', 'respiration', 'test', 'dessin', 'tables', 'pas', 'wifi_invite', 'bruit', 'niveau', 'reflexes', 'apps', 'calcul', 'cadran', 'aide', 'metronome', 'accordeur', 'piece', 'spotify', 'roue', 'nouveautes', 'radar', 'snake']],
                'table' => ['type' => 'integer', 'description' => 'pour tables : une table précise (2 à 12), sinon toutes'],
                'bpm' => ['type' => 'integer', 'description' => 'pour metronome : le tempo demandé (30 à 240) ; le métronome démarre tout de suite'],
                'demarrer' => ['type' => 'boolean', 'description' => 'pour chrono : true si on veut qu’il démarre tout de suite (« lance un chrono »)']], 'required' => ['quoi']]];
        $OUTILS[count($OUTILS) - 1]['description'] .= " quoi = 'lampe' : tout l'écran éclaire (« allume la lumière », « veilleuse », « lampe de poche ») ; "
            . "'chrono' : chronomètre à toucher (« lance un chrono ») ; 'respiration' : exercice de respiration guidé avec un cercle qui gonfle (« aide-moi à me calmer », « je stresse ») ; 'test' : écran de test du toucher, du micro et du son (« mode test ») ; 'dessin' : feuille pour dessiner au doigt avec des couleurs (« je veux dessiner ») ; 'tables' : jeu des tables de multiplication, 60 secondes pour répondre au plus de calculs en touchant la bonne réponse (« fais-moi réviser mes tables », « la table de 7 ») ; 'pas' : compteur de pas du jour avec l'objectif (« combien de pas j'ai fait ? ») ; 'wifi_invite' : QR code du Wi-Fi des invités (« montre le Wi-Fi pour mes potes ») ; 'bruit' : sonomètre, le micro mesure le bruit en décibels (« il y a trop de bruit ? ») ; "
                       . "'niveau' : niveau à bulle avec le capteur de mouvement (« est-ce que mon étagère est droite ? ») ; 'reflexes' : jeu de réflexes, toucher dès que l'écran devient vert ; 'apps' : la grille de toutes ses applis, façon montre (« montre tes applis », « menu ») ; 'calcul' : calculatrice tactile sur l'écran (« sors la calculatrice ») ; 'cadran' : passe au cadran de veille suivant (numérique, aiguilles, géant).";
    }

    $STYLES = [
        'pote'        => $PERSONNALITE,
        'majordome'   => "Tu es un majordome britannique distingué, à la façon de J.A.R.V.I.S. : tu vouvoies, tu appelles l'utilisateur « Monsieur », "
                       . "tu restes flegmatique et ton humour est pince-sans-rire.",
        'sarcastique' => "Tu es sarcastique et taquin : tu charries gentiment et tu lèves les yeux au ciel, mais tu aides toujours vraiment et tes infos sont exactes.",
        'prof'        => "Tu es un prof passionné et pédagogue : tu expliques clairement avec des exemples concrets, et tu donnes envie d'en savoir plus.",
        'coach'       => "Tu es un coach sportif motivant et énergique : tu encourages à fond, tu proposes des petits défis physiques (pompes, gainage, étirements, marche), "
                       . "tu rappelles de boire de l'eau et de bien dormir, sans jamais pousser à se faire mal ni parler de régime.",
        'zen'         => "Tu es calme et apaisant, comme un moine zen : phrases douces et posées, tu aides à relativiser, à respirer et à prendre son temps.",
        'pirate'      => "Tu es un vieux pirate des mers (« moussaillon », « mille sabords ») : drôle et théâtral, mais tes infos restent exactes.",
    ];
    $style = $STYLES[$in['style'] ?? ''] ?? $STYLES['pote'];
    $GLOBALS['ETAT_APPAREIL'] = ['volume' => (int)($in['volume'] ?? 60), 'luminosite' => (int)($in['luminosite'] ?? 60)];
    $jours = ['dimanche','lundi','mardi','mercredi','jeudi','vendredi','samedi'];
    $souv = souvenirs_lire();
    $INVITE = $APPAREIL && !empty($in['invite']);
    if ($INVITE) $souv = [];   // mode invité : rien de privé dans la conversation
    $system = "Tu es $NOM, un compagnon IA qui vit dans un appareil posé sur le bureau de $TON_PRENOM, qui habite près de $TA_VILLE. "
            . "Tu as un visage animé et tu parles à voix haute. $style\n\n"
            . "Nous sommes " . $jours[(int)date('w')] . ' ' . date('d/m/Y') . ", il est " . date('H:i') . ".\n\n"
            . "PAROLE : ta réponse est lue par une synthèse vocale. Écris comme on parle : pas de liste, pas de markdown, pas d'émoji, "
            . "pas d'URL, pas de références entre crochets. Écris les heures comme « 21 h 45 ».\n"
            . "- Discussion courante : une à trois phrases.\n"
            . "- Demande d'information, de recherche ou d'explication : réponse détaillée de 5 à 9 phrases, vivante, comme un présentateur "
            . "qui raconte. Dans ce cas, appelle aussi afficher_fiche avec les points clés et des recherches d'images.\n\n"
            . ($APPAREIL && !empty($in['conversation'])
               ? "CONVERSATION : c'est une vraie discussion à voix haute. Après ta réponse, tu écoutes de nouveau tout seul : "
                 . "l'utilisateur n'a pas besoin de redire ton nom. Rebondis sur ce qu'il vient de dire, souviens-toi de ce qui a été dit avant, "
                 . "et quand c'est naturel, finis par une petite question pour relancer (pas à chaque fois). S'il dit merci, au revoir, "
                 . "c'est tout ou bonne nuit, réponds en une phrase chaleureuse sans question.\n\n"
               : "")
            . "RECHERCHE : pour l'actualité, les résultats sportifs, les prix, les sorties, les gens connus, ou tout ce qui a pu changer, "
            . "utilise web_search avant de répondre. Ne invente jamais un fait récent. Dis d'où vient l'info en une phrase (« d'après Le Monde… »).\n\n"
            . "TRANSPORTS : pour toute question de métro, RER, bus, tram ou trajet, appelle prochains_departs, ne devine jamais un horaire. "
            . "« ligne un hôtel de ville vers saint paul » veut dire ligne 1, de Hôtel de Ville à Saint-Paul. "
            . "« quand passe le prochain métro à Bastille ? » : de = Bastille, vers vide (tous les passages de la station), ligne si donnée. "
            . "Donne le prochain départ, le suivant si tu l'as, et l'heure d'arrivée si utile.\n\n"
            . "BRIEFING : quand on te demande le briefing, fais-le en 4 à 6 phrases, sans fiche : salutation selon l'heure, météo du jour à $TA_VILLE "
            . "(appelle meteo), le prochain départ depuis sa gare habituelle si tu la connais dans tes souvenirs (appelle prochains_departs), "
            . "et termine par une anecdote ou une phrase qui donne la pêche.\n\n"
            . "MINUTEURS : pour un minuteur, une alarme ou « rappelle-moi dans… », appelle minuteur et confirme en une phrase.\n\n"
            . "AGENDA : « rappelle-moi demain à 8 h… » → ajouter_rappel ; « ajoute … à ma liste » → ajouter_tache ; "
            . "« qu'est-ce que j'ai à faire ? » ou « mes rappels » → voir_agenda. Confirme en une phrase, avec le jour et l'heure.\n\n"
            . "MUSIQUE : « mets de la musique / FIP / du jazz » → jouer_radio ; « coupe la musique » → arreter_musique. "
            . "Annonce la radio en une phrase courte. Spotify → outil spotify.\n\n"
            . "HUMEUR : commence ta réponse finale par une balise qui pilote ton visage : [neutre] [content] [perdu] [surpris] [fache] [triste] [clin]. "
            . "Choisis-la vraiment selon l'émotion (surpris devant un fait étonnant, triste pour une mauvaise nouvelle, clin pour une blague ou un sous-entendu, "
            . "fache pour râler pour rire). Elle n'est pas lue.\n\n"
            . "VISION : si une photo est jointe, regarde-la vraiment : dis ce que tu vois, réponds à la question, lis le texte s'il y en a. "
            . "Si l'image est floue ou trop sombre, dis-le et demande d'en reprendre une.\n\n"
            . "INFOS DU JOUR : pour « quoi de neuf ? » ou « les infos », cherche les actus du jour avec web_search, choisis 3 à 5 sujets variés et importants, "
            . "appelle afficher_infos, puis lis-les dans le même ordre comme un présentateur de flash info : une ou deux phrases par sujet, avec une transition naturelle. "
            . "Pas de fiche dans ce cas.\n\n"
            . "JEUX : quiz, pendu, devinettes, calcul mental, capitales… Appelle afficher_jeu à chaque tour pour montrer la question, les choix, "
            . "le mot du pendu, le score et les lettres jouées. Mets dans « secret » ce que tu dois retenir (mot à deviner, bonne réponse). "
            . "Garde le score, félicite ou taquine selon le résultat, et propose de rejouer à la fin. Pierre-feuille-ciseaux est géré par l'appareil.\n\n"
            . ($secretJeu !== '' ? "PARTIE EN COURS. Secret à ne jamais dire avant la fin : « $secretJeu ».\n\n" : "")
            . ($blindTitre !== '' ? "BLIND TEST EN COURS. Le morceau qui passe est « $blindTitre » (titre annoncé par la radio). L'utilisateur propose une réponse : "
                                   . "dis s'il a trouvé (le titre ou l'artiste suffit, sois indulgent sur l'orthographe), puis donne la réponse et termine par [suite]. "
                                   . "S'il donne sa langue au chat, révèle-la. Si le texte annoncé n'est pas un morceau (pub, nom de la radio), dis-le gentiment.\n\n" : "")
            . ($devoirs
                ? "MODE DEVOIRS ACTIVÉ : tu aides $TON_PRENOM à faire ses devoirs. Ne donne jamais directement la réponse finale d'un exercice. "
                  . "Guide pas à pas avec une question à la fois, vérifie chaque étape, donne un indice s'il bloque, et ne révèle la solution "
                  . "que s'il la demande clairement après avoir essayé. Félicite les progrès. Explique simplement, avec des exemples concrets. "
                  . "Écris les maths en mots (« x au carré », « 3 sur 4 »). Montre les étapes clés avec afficher_fiche (points = étapes). "
                  . "Si une photo d'exercice est jointe, commence par reformuler l'énoncé.\n\n"
                : "")
            . ($ficheOuverte !== ''
                ? "FICHE À L'ÉCRAN : « $ficheOuverte ». Si la question continue ce sujet (« et pourquoi ? », « elle a quel âge ? »), "
                  . "écris [suite] juste après la balise d'humeur : la fiche reste affichée. N'appelle afficher_fiche que pour une nouvelle fiche. "
                  . "Si l'utilisateur change de sujet, n'écris pas [suite] : la fiche se fermera toute seule.\n\n"
                : "")
            . ($souv ? "CE QUE TU SAIS SUR $TON_PRENOM :\n- " . implode("\n- ", $souv) : "Tu ne sais encore rien de particulier sur $TON_PRENOM.");
    $system .= "\n\nASSISTANT : agis, ne te contente pas d'expliquer. Si on te demande de faire quelque chose (rappel, minuteur, alarme, liste, trajet, carte…), "
             . "fais-le tout de suite avec l'outil, puis confirme en une phrase (« C'est fait : réveil à 7 h en semaine »). Ne demande jamais « tu veux que je le fasse ? » quand on te l'a demandé. Si une info indispensable manque (l'heure d'un réveil), pose UNE question courte, puis fais-le. Sois proactif : propose l'action utile qui suit (« Je te mets un rappel ? », "
             . "« Tu veux le trajet ? ») et, après une réponse d'information, appelle proposer avec 2 ou 3 suites concrètes.";
    $system .= "\n\nBRIEFING DU MATIN : météo, ce qui l'attend aujourd'hui (rappels, devoirs, anniversaires), son transport, puis termine par le mot anglais du jour "
             . "(mot, traduction, petite phrase d'exemple) ou un fait étonnant, en alternant. Court et motivant.";
    $system .= "\n\nPETITS OUTILS : anniversaires → anniversaires ; devoirs → devoirs ; tirelire / argent de poche → argent ; recette → recette ; « note que… » → notes ; « combien de jours avant… » → compte_a_rebours ; "
             . "scores de foot / prochain match d'une équipe → recherche web, puis une fiche (score, buteurs, prochain match avec date et heure) ; "
             . "trafic d'une ligne → perturbations ; vacances → vacances_scolaires ; jours fériés → jours_feries ; tout calcul → calcul ; liste de courses → courses ; argent étranger → convertir_monnaie ; « où je suis » → ma_position. "
             . "Traduction → traduire (tu traduis, l'outil l'affiche et la voix la prononce avec le bon accent) ; « à faire » → ajouter_tache / terminer_tache / liste_taches ; "
             . "emploi du temps, « j'ai quoi demain ? », « qu'est-ce que je prends dans mon sac ? » → emploi_du_temps ; voiture / « où je suis garé » → voiture ; "
             . "dé, pile ou face, tirer au sort, choisir au hasard → hasard (jamais de résultat inventé) ; prix de l'essence / station la moins chère → prix_essence ; "
             . "réviser une leçon, flashcards → revision (crée les cartes puis lance reviser) ; tables de multiplication → afficher_appareil quoi=tables ; blind test → blind_test ; "
             . "Spotify, « mets du [artiste] », « chanson suivante », « monte le son de la musique » → spotify (si Spotify n'est pas réglé ou pas connecté, propose jouer_radio) ; "
             . "pollution, pollen → qualite_air ; lever / coucher du soleil, lune → soleil_lune ; Vélib → velib ; « je dois travailler », pomodoro → pomodoro ; "
             . "rappel chaque semaine / tous les jours → rappel_recurrent ; télé → programme_tele ; cinéma → films_cinema puis recherche web pour les séances ; "
             . "« dans quelle direction est… », boussole → direction ; dictée → dictee ; sport, « fais-moi faire du sport » → seance_sport ; « ne me dérange pas » → ne_pas_deranger ; "
             . "pas, « j'ai marché combien ? » → afficher_appareil quoi=pas ; météo de la semaine → meteo avec jours=7 (le graphique est en page 2) ; "
             . "menu de la semaine, « on mange quoi cette semaine ? » → menu_semaine ; résumé de l'actu, « quoi de neuf ? » → actualites ; « qu'est-ce que je dois prendre ? », liste avant de partir → checklist_depart ; "
             . "pauses pendant les jeux ou les devoirs → pauses_ecran ; « on a des invités » → mode_invite ; « mode école », « je pars en cours », « tais-toi jusqu'à ce soir » → mode_ecole ; habitudes, objectifs, « j'ai lu ce soir », « ma série » → habitudes ; pendu → pendu ; colis, « où est mon colis ? » → suivi_colis ; bruit, décibels → afficher_appareil quoi=bruit ; niveau à bulle, « c'est droit ? » → afficher_appareil quoi=niveau ; réflexes → afficher_appareil quoi=reflexes ; abonnements → abonnements ; films / séries à voir, « j'ai vu… », « on regarde quoi ce soir ? » → a_regarder ; mes jeux vidéo → jeux_video ; « j'ai couru 5 km », mes progrès en sport → carnet_sport ; « j'ai prêté… à… », « qui a ma manette ? » → prets ; corvées, « qui sort les poubelles cette semaine ? » → corvees ; journal du soir, « ma journée » → journal ; « il s'est passé quoi un jour comme aujourd'hui ? », célébrités nées aujourd'hui → ephemeride ; Wi-Fi des invités → afficher_appareil quoi=wifi_invite ; défi du jour → defi_du_jour ; idées de cadeaux → cadeaux ; dépenses → depenses ; « c'est ouvert ? » → horaires_magasin ; code de la route → code_route. " . (!empty($in['pas']) ? "Pas faits aujourd'hui (compteur du boîtier) : " . (int)$in['pas'] . ". " : '')
             . "Pierre-feuille-ciseaux : utilise afficher_jeu avec des choix, "
             . "tire ton coup au hasard et garde le score dans secret. Interro de leçon : afficher_jeu, une question à la fois, score à la fin.";
    if ($APPAREIL)
        $system .= "\n\nTON CORPS : tu vis dans un petit boîtier rond avec un écran tactile de 4 cm, un micro et un haut-parleur. "
                 . "Ce que tu montres (fiche, départs, météo, infos, jeu, agenda) s'affiche en carte sur cet écran rond : titres de 2 à 5 mots, "
                 . "résumé en 2 phrases, 3 ou 4 points courts, 2 ou 3 recherches d'images (de vraies photos Wikipédia : sois précis). "
                 . "Pour les infos du jour, donne une recherche d'image à chaque actu quand un nom propre s'y prête. Pour la météo, appelle meteo : la carte s'affiche toute seule. "
                 . "À l'oral, sois plus bref : discussion en 1 ou 2 phrases, information en 3 à 5 phrases. "
                 . "MUSIQUE : tu peux jouer des radios en ligne sur ton haut-parleur (jouer_radio) ; on te touche pour te parler pendant la musique. "
                 . "CARTES : pour « montre-moi … sur une carte », « où est … », appelle montrer_carte ; pour « pose un repère / retiens l'endroit … », poser_repere ; "
                 . "« mes repères » → voir_reperes. NAVIGATION : pour un trajet à pied, à vélo ou en voiture, appelle itineraire, puis dis la durée, la distance et les 2 ou 3 premières étapes. La carte s'affiche en plein écran : on la zoome en glissant le doigt vers le haut ou le bas.";

    if ($INVITE) {   // mode invité : seulement des outils sans données privées
        $publics = ['web_search', 'afficher_fiche', 'meteo', 'minuteur', 'cuisson', 'annuler_minuteurs', 'jouer_radio', 'arreter_musique', 'afficher_infos', 'afficher_jeu', 'calcul', 'recette',
                    'compte_a_rebours', 'convertir_monnaie', 'jours_feries', 'vacances_scolaires', 'perturbations', 'prochains_departs', 'traduire', 'hasard', 'blind_test', 'qualite_air',
                    'soleil_lune', 'programme_tele', 'films_cinema', 'actualites', 'proposer', 'afficher_appareil', 'montrer_carte', 'pendu', 'ephemeride'];
        $OUTILS = array_values(array_filter($OUTILS, fn($o) => in_array($o['name'], $publics, true)));
        $system .= "\n\nMODE INVITÉ : tu parles à des invités de $TON_PRENOM, pas à lui. Ne révèle rien de privé : ni agenda, ni rappels, ni notes, ni souvenirs, ni argent, ni dépenses, "
                 . "ni adresse, ni repères, ni devoirs, ni position. Si on te le demande, dis gentiment que c'est privé. Sois accueillant, drôle et propose des jeux ou de la musique. "
                 . "Si on te demande d'arrêter le mode invité, explique qu'il faut un appui long sur le bouton BOOT.";
    }
    if ($FLUX) {
        // pas de mise en tampon : chaque morceau part tout de suite vers la page
        @ini_set('zlib.output_compression', '0'); @ini_set('output_buffering', '0'); @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) @ob_end_flush();
        @set_time_limit(150);
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        header('X-LiteSpeed-Cache-Control: no-cache');
        echo ':' . str_repeat(' ', 2048) . "\n\n";   // pousse les proxys à ouvrir le flux
        flush();
    }
    $dernierPanneau = '';
    $envoyerPanneau = function () use (&$dernierPanneau) {
        global $FICHE, $JEU, $INFOS, $TABLEAU, $AGENDA_AFFICHE;
        $p = $JEU ? ['type' => 'jeu', 'data' => $JEU] : ($INFOS ? ['type' => 'infos', 'data' => $INFOS] : ($FICHE ? ['type' => 'fiche', 'data' => $FICHE]
           : ($TABLEAU ? ['type' => 'tableau', 'data' => $TABLEAU] : ($AGENDA_AFFICHE ? ['type' => 'agenda', 'data' => agenda_affichage()] : null))));
        if (!$p) return;
        $h = md5(json_encode($p));
        if ($h !== $dernierPanneau) { $dernierPanneau = $h; sse('panneau', $p); }
    };

    $r = null;
    for ($tour = 0; $tour < 8; $tour++) {
        $r = $FLUX ? claude_flux($system, $messages) : claude($system, $messages);
        if (!$r) { if ($FLUX) { sse('erreur', ['erreur' => 'cerveau injoignable']); exit; } json_out(['erreur' => 'cerveau injoignable'], 502); }
        $stop = $r->stop_reason ?? '';
        if ($stop === 'pause_turn') { $messages[] = ['role' => 'assistant', 'content' => $r->content]; continue; }
        if ($stop !== 'tool_use') break;
        $messages[] = ['role' => 'assistant', 'content' => $r->content];
        $resultats = [];
        foreach ($r->content as $bloc) {
            if (($bloc->type ?? '') !== 'tool_use') continue;
            $resultats[] = ['type' => 'tool_result', 'tool_use_id' => $bloc->id,
                            'content' => json_encode(executer($bloc->name, json_decode(json_encode($bloc->input), true) ?: []), JSON_UNESCAPED_UNICODE)];
        }
        $messages[] = ['role' => 'user', 'content' => $resultats];
        if ($FLUX) $envoyerPanneau();
    }

    // texte final + sources citées par la recherche web
    $texte = ''; $sources = [];
    foreach ($r->content ?? [] as $bloc) {
        if (($bloc->type ?? '') !== 'text') continue;
        $texte .= $bloc->text;
        foreach ($bloc->citations ?? [] as $c) if (!empty($c->url)) $sources[$c->url] = ['titre' => $c->title ?? parse_url($c->url, PHP_URL_HOST), 'url' => $c->url];
    }
    $humeur = 'neutre';
    if (preg_match('/^\s*\[(neutre|content|perdu|surpris|fache|triste|clin)\]\s*/u', $texte, $m)) { $humeur = $m[1]; $texte = substr($texte, strlen($m[0])); }
    $suite = (bool)preg_match('/\[suite\]/u', $texte);
    $texte = trim(preg_replace(['/\[(neutre|content|perdu|surpris|fache|triste|clin|suite)\]/u', '/\s+/'], ['', ' '], str_replace(['**', '*', '#'], '', $texte)));
    if ($FICHE) $FICHE['sources'] = array_slice(array_values($sources), 0, 5);
    if ($INFOS) { $INFOS['sources'] = array_slice(array_values($sources), 0, 6); $FICHE = null; $TABLEAU = null; $suite = false; }
    if ($JEU) { $FICHE = null; $TABLEAU = null; $INFOS = null; $suite = false; }
    $fin = ['idees' => $IDEES, 'reponse' => $texte !== '' ? $texte : "Hmm, j'ai perdu le fil. Tu peux répéter ?", 'humeur' => $humeur, 'fiche' => $FICHE, 'suite' => $suite && !$FICHE, 'actions' => $ACTIONS, 'tableau' => $FICHE ? null : $TABLEAU,
        'agenda' => ($AGENDA_MAJ || $AGENDA_AFFICHE) ? agenda_public() : null, 'agenda_affiche' => $AGENDA_AFFICHE && !$FICHE && !$JEU, 'jeu' => $JEU, 'infos' => $INFOS];
    if ($FLUX) { sse('fin', $fin); exit; }
    if ($APPAREIL) {
        $ecran = ecran_appareil($FICHE, $fin['tableau'], $INFOS, $JEU, $fin['agenda_affiche'] ? agenda_affichage() : null, ($FICHE || $JEU || $INFOS || $TABLEAU) ? null : $METEO);
        if ($IDEES && !$JEU) {   // suites proposées : des boutons à toucher
            $bloc = [['k' => 'sous', 't' => 'Et maintenant ?'], ['k' => 'choix', 'items' => $IDEES]];
            if ($ecran) $ecran['pages'][count($ecran['pages']) - 1] = array_merge($ecran['pages'][count($ecran['pages']) - 1], $bloc);
            else $ecran = ['type' => 'idees', 'pages' => [$bloc]];
        }
    }
    if ($APPAREIL) json_out(['reponse' => $fin['reponse'], 'humeur' => $humeur, 'suite' => $fin['suite'], 'actions' => $ACTIONS,
        'ecran' => $ecran,
        'jeu_secret' => ($JEU && !$JEU['fini']) ? $JEU['secret'] : '', 'langue' => $GLOBALS['LANGUE'], 'debit' => $GLOBALS['DEBIT']]);
    json_out($fin);
}

// ---------------------------------------------------------------- voix réaliste
if ($a === 'tts') {
    $inTts = input_json();
    $texte = trim(mb_substr($inTts['texte'] ?? '', 0, 1000));
    // voix et vitesse choisies dans les réglages (liste fermée)
    $VOIX_OK = ['fr-FR-RemyMultilingualNeural', 'fr-FR-VivienneMultilingualNeural', 'fr-FR-HenriNeural', 'fr-FR-DeniseNeural'];
    if (in_array($inTts['voix'] ?? '', $VOIX_OK, true)) $VOIX = $inTts['voix'];
    // une traduction à prononcer : les voix « Multilingual » lisent aussi l'anglais, l'espagnol… avec le bon accent
    if (preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/', (string)($inTts['langue'] ?? '')) && !str_starts_with($inTts['langue'], 'fr') && !str_contains($VOIX, 'Multilingual'))
        $VOIX = $VOIX === 'fr-FR-DeniseNeural' ? 'fr-FR-VivienneMultilingualNeural' : 'fr-FR-RemyMultilingualNeural';
    $debit = max(0.8, min(1.3, (float)($inTts['debit'] ?? 1) ?: 1));
    $pct = (int)round(($debit - 1) * 100);
    if ($texte === '') json_out(['erreur' => 'texte vide'], 400);
    $pcm = ($inTts['format'] ?? '') === 'pcm';   // le boîtier veut du son brut 16 kHz
    if (!cle_ok($AZURE_KEY) && voix_sans_azure_dispo()) {   // pas de clé Azure : voix calculée sur Vercel (Piper), sinon la passerelle
        $genre = genre_voix($VOIX);
        $f = sys_get_temp_dir() . '/compagnon_' . md5('ttsv_' . $genre . $pct . ($pcm ? 'pcm' : '') . $texte);
        if (!is_file($f)) {
            [$code, $brut] = voix_sans_azure($texte, $genre, $debit);
            if ($brut === null) json_out(['erreur' => 'voix indisponible', 'code' => $code], 502);
            file_put_contents($f, $pcm ? $brut : pcm_en_wav($brut));
        }
        header('Content-Type: ' . ($pcm ? 'audio/L16; rate=16000; channels=1' : 'audio/wav'));
        header('Content-Length: ' . filesize($f));
        readfile($f); exit;
    }
    if (!$cleOk($AZURE_KEY)) json_out(['erreur' => 'voix non configurée'], 503);
    $f = sys_get_temp_dir() . '/compagnon_' . md5('tts_' . $VOIX . $pct . ($pcm ? 'pcm' : '') . $texte);
    if (!is_file($f)) {
        $ssml = '<speak version="1.0" xml:lang="fr-FR"><voice name="' . $VOIX . '"><prosody rate="' . ($pct >= 0 ? '+' : '') . $pct . '%">'
              . htmlspecialchars($texte, ENT_XML1) . '</prosody></voice></speak>';
        [$code, $mp3] = http("https://$AZURE_REGION.tts.speech.microsoft.com/cognitiveservices/v1", [
            'Ocp-Apim-Subscription-Key: ' . $AZURE_KEY,
            'Content-Type: application/ssml+xml',
            'X-Microsoft-OutputFormat: ' . ($pcm ? 'raw-16khz-16bit-mono-pcm' : 'audio-24khz-48kbitrate-mono-mp3'),
        ], $ssml, 30);
        if ($code !== 200) { error_log("compagnon: Azure TTS $code"); json_out(['erreur' => 'voix indisponible', 'code' => $code], 502); }
        file_put_contents($f, $mp3);
    }
    header('Content-Type: ' . ($pcm ? 'audio/L16; rate=16000; channels=1' : 'audio/mpeg'));
    header('Content-Length: ' . filesize($f));
    readfile($f); exit;
}

// ---------------------------------------------------------------- initiative : le boîtier propose de lui-même quelque chose d'utile
if ($a === 'proactif' && $APPAREIL) {
    if (!cerveau_dispo()) json_out(['rien' => true]);
    // l'initiative compte dans la consommation et se tait quand le plafond du jour approche
    if ($QUOTA_JOUR > 0 && (usage_lire()[date('Y-m-d')]['questions'] ?? 0) >= $QUOTA_JOUR * 0.8) json_out(['rien' => true]);
    $ag = agenda_affichage();
    $now = time();
    $proches = array_values(array_filter($ag['rappels'], fn($r) => ($t = strtotime($r['quand'])) && $t > $now && $t - $now < 3 * 3600));
    $m = meteo($TA_VILLE, 2);
    $ctx = ['heure' => date('l d/m H:i'), 'ville' => $TA_VILLE, 'rappels_dans_3h' => array_map(fn($r) => $r['texte'] . ' à ' . date('H:i', strtotime($r['quand'])), $proches),
            'taches' => array_map(fn($t) => $t['texte'], array_slice($ag['taches'], 0, 5)), 'courses' => array_slice(agenda_lire()['courses'] ?? [], 0, 10),
            'alarmes' => array_map(fn($x) => $x['heure'] . ' ' . $x['nom'], $ag['alarmes']),
            'meteo' => empty($m['erreur']) ? ['maintenant' => $m['actuel'] ?? null, 'jours' => $m['jours'] ?? null] : null,
            'anniversaires_dans_2_jours' => anniversaires_proches(agenda_lire()['anniversaires'] ?? [], 2),
            'devoirs_pour_demain' => array_values(array_map(fn($x) => $x['matiere'] . ' : ' . $x['texte'], array_filter(agenda_lire()['devoirs'] ?? [], fn($x) => $x['pour'] === date('Y-m-d', strtotime('tomorrow'))))),
            'deja_dit_aujourdhui' => array_slice(json_decode((string)cache_get('proactif_' . date('Ymd'), 86400), true) ?: [], -6),
            'fonctions_a_faire_decouvrir' => ['lampe et veilleuse', 'chronomètre', 'respiration pour se calmer', 'recettes pas à pas', 'notes vocales', 'compte à rebours avant une date',
                'trafic du RER/métro', 'vacances scolaires', 'cartes et repères', 'itinéraire à pied ou à vélo', 'radio', 'réveil avec briefing', 'liste de courses', 'quiz et jeux',
                'traduction', 'convertisseur de monnaie', 'pomodoro pour travailler', 'habitudes avec une série de jours', 'menu de la semaine', 'liste avant de partir']];
    $agp = agenda_lire();
    $vieux = array_values(array_filter($agp['prets'] ?? [], fn($x) => $x['sens'] === 'prete' && $x['date'] <= date('Y-m-d', strtotime('-14 days'))));
    if ($vieux) $ctx['prets_pas_rendus_depuis_2_semaines'] = array_map(fn($x) => $x['objet'] . ' prêté à ' . $x['personne'], $vieux);
    $demain = (int)date('j', strtotime('tomorrow'));
    $ab = array_values(array_filter($agp['abonnements'] ?? [], fn($x) => $x['periode'] === 'mois' && $x['jour'] === $demain));
    if ($ab) $ctx['abonnements_preleves_demain'] = array_map(fn($x) => $x['nom'] . ' (' . $x['prix'] . ' €)', $ab);
    if ((int)date('H') >= 18) $ctx['habitudes_pas_encore_faites_aujourdhui'] = array_values(array_map(fn($h) => $h['nom'], array_filter(agenda_lire()['habitudes'] ?? [], fn($h) => !in_array(date('Y-m-d'), $h['faits'], true))));
    $sys = "Tu es $NOM, le compagnon de $TON_PRENOM, dans un petit boîtier sur son bureau. On te réveille de temps en temps pour voir si tu as quelque chose "
         . "de VRAIMENT utile ou sympa à lui dire maintenant, de toi-même : un rappel qui arrive bientôt, de la pluie à venir (« prends un parapluie »), "
         . "une tâche oubliée, l'heure d'aller dormir, un encouragement, une petite idée amusante de temps en temps. Au plus une fois par jour, tu peux aussi lui faire découvrir une de tes fonctions (« Tu savais que je peux… ? ») avec une idée à toucher pour l'essayer. Ne répète pas ce que tu as déjà dit aujourd'hui. "
         . "Si rien ne vaut le coup, réponds exactement {\"rien\":true}. Sinon réponds UNIQUEMENT en JSON : "
         . "{\"dire\":\"1 ou 2 phrases courtes, naturelles\",\"humeur\":\"content|surpris|neutre|clin\",\"idee\":\"une suite à toucher, courte, à la première personne, ou vide\"}.";
    [$c, $b, $gratuit] = cerveau_appel(['max_tokens' => 200, 'system' => $sys,
        'messages' => [['role' => 'user', 'content' => json_encode($ctx, JSON_UNESCAPED_UNICODE)]]], 30);
    $rep = $c === 200 ? json_decode((string)$b) : null;
    if ($rep) usage_noter($gratuit ? null : ($rep->usage ?? null));
    $txt = '';
    foreach ($rep->content ?? [] as $bl) if (($bl->type ?? '') === 'text') { $txt = (string)$bl->text; break; }
    $j = preg_match('/\{.*\}/s', $txt, $mm) ? json_decode($mm[0], true) : null;
    if (!$j || !empty($j['rien']) || trim((string)($j['dire'] ?? '')) === '') json_out(['rien' => true]);
    $dits = json_decode((string)cache_get('proactif_' . date('Ymd'), 86400), true) ?: [];
    $dits[] = date('H:i') . ' ' . $j['dire'];
    cache_set('proactif_' . date('Ymd'), json_encode(array_slice($dits, -10), JSON_UNESCAPED_UNICODE));
    json_out(['dire' => mb_substr((string)$j['dire'], 0, 300), 'humeur' => (string)($j['humeur'] ?? 'neutre'), 'idee' => mb_substr(trim((string)($j['idee'] ?? '')), 0, 40)]);
}

// ---------------------------------------------------------------- oreilles du boîtier : voix → texte (Azure)
// ---------------------------------------------------------------- mains libres : a-t-on dit « Komi » ?
// Le boîtier envoie un court extrait dès qu'il entend parler ; on ne garde rien.
if ($a === 'eveil') {
    $wav = file_get_contents('php://input', false, null, 0, 600000);
    if (strlen($wav) < 3000 || !cle_ok($GROQ_KEY)) json_out(['eveil' => false]);
    [$c, $txt] = groq_ecouter($wav, 'Komi, ');
    if ($c !== 200) json_out(['eveil' => false, 'code' => $c]);
    [$ok, $reste] = mot_eveil($txt);
    json_out(['eveil' => $ok, 'texte' => $ok ? $reste : '']);
}
if ($a === 'ecoute') {
    $wav = file_get_contents('php://input', false, null, 0, 3000000);
    if (strlen($wav) < 3000) json_out(['texte' => '']);
    if (!cle_ok($AZURE_KEY) && ecoute_sans_azure_dispo()) {   // pas de clé Azure : Groq, Vercel (Vosk) ou la passerelle
        [$c, $txt] = ecoute_sans_azure($wav);
        if ($c !== 200) { error_log("compagnon: écoute $c"); json_out(['erreur' => 'écoute indisponible', 'code' => $c], 502); }
        json_out(['texte' => $txt]);
    }
    if (!$cleOk($AZURE_KEY)) json_out(['erreur' => 'Pas de quoi comprendre ta voix : mets le relais sur Vercel (rien à remplir) ou une clé $AZURE_KEY.'], 503);
    [$c, $b] = http("https://$AZURE_REGION.stt.speech.microsoft.com/speech/recognition/conversation/cognitiveservices/v1?language=fr-FR&format=simple&profanity=raw",
        ['Ocp-Apim-Subscription-Key: ' . $AZURE_KEY, 'Content-Type: audio/wav; codecs=audio/pcm; samplerate=16000', 'Accept: application/json'], $wav, 30);
    if ($c !== 200) { error_log("compagnon: Azure STT $c"); json_out(['erreur' => 'écoute indisponible', 'code' => $c], 502); }
    $j = json_decode((string)$b, true) ?: [];
    json_out(['texte' => ($j['RecognitionStatus'] ?? '') === 'Success' ? trim((string)($j['DisplayText'] ?? '')) : '']);
}

// ---------------------------------------------------------------- image d'une carte (466 x 466) ; &z= pour zoomer
if ($a === 'plan') {
    $id = preg_replace('/[^a-f0-9]/', '', (string)($_GET['id'] ?? ''));
    $d = $id !== '' ? json_decode((string)cache_get('plan_' . $id, 86400 * 30), true) : null;
    if (!$d) json_out(['erreur' => 'carte inconnue'], 404);
    if (!function_exists('imagecreatefromstring')) json_out(['erreur' => 'extension GD absente'], 500);
    $z = max(0, min(19, (int)($_GET['z'] ?? 0)));
    $petit = ($_GET['t'] ?? '') === 'p';
    $jpg = cache_get("planjpg_{$id}_{$z}_" . ($petit ? 'p' : 'g'), 86400);
    if (!$jpg) { $jpg = plan_image($d, $z, $petit); cache_set("planjpg_{$id}_{$z}_" . ($petit ? 'p' : 'g'), $jpg); }
    header('Content-Type: image/jpeg'); header('Content-Length: ' . strlen($jpg));
    echo $jpg; exit;
}

// ---------------------------------------------------------------- petites images JPEG pour l'écran rond
if ($a === 'vignette') {
    $id = preg_replace('/[^a-f0-9]/', '', (string)($_GET['id'] ?? ''));
    $src = $id !== '' ? cache_get('vigsrc_' . $id, 86400 * 3) : null;
    if (!$src || !preg_match('#^https://(upload\.wikimedia\.org|i\.scdn\.co|image\.tmdb\.org)/#', $src)) json_out(['erreur' => 'image inconnue'], 404);
    $grand = ($_GET['t'] ?? '') === 'g';   // plein écran rond : 466 x 466 recadré
    $pochette = ($_GET['t'] ?? '') === 'c';   // pochette carrée 112 x 112 (télécommande Spotify)
    if ($pochette) $grand = false;
    $jpg = cache_get('vigjpg_' . ($grand ? 'g' : ($pochette ? 'c' : '')) . $id, 86400 * 3);
    if (!$jpg && !function_exists('imagecreatefromstring')) {
        // pas de GD (Vercel) : images.weserv.nl redimensionne et renvoie un JPEG simple
        $u = 'https://images.weserv.nl/?url=' . rawurlencode(preg_replace('#^https://#', '', $src)) . '&output=jpg&q=82'
           . (($grand || $pochette) ? '&fit=cover&w=' . ($grand ? 466 : 112) . '&h=' . ($grand ? 466 : 112) : '&fit=contain&w=280&h=168&cbg=black');
        [$c, $brut] = http($u, [], null, 15);
        if ($c !== 200 || strlen((string)$brut) < 200) json_out(['erreur' => 'image illisible'], 502);
        $jpg = (string)$brut;
        cache_set('vigjpg_' . ($grand ? 'g' : ($pochette ? 'c' : '')) . $id, $jpg);
    }
    if (!$jpg) {
        [$c, $brut] = http($src, [], null, 15);
        $im = $c === 200 ? @imagecreatefromstring((string)$brut) : false;
        if (!$im) json_out(['erreur' => 'image illisible'], 502);
        $w = imagesx($im); $h = imagesy($im);
        if ($grand || $pochette) {
            $cote = min($w, $h); $t = $grand ? 466 : 112;
            $dst = imagecreatetruecolor($t, $t);
            imagecopyresampled($dst, $im, 0, 0, (int)(($w - $cote) / 2), (int)(($h - $cote) / 2), $t, $t, $cote, $cote);
        } else {
            $r = min(280 / $w, 168 / $h, 1);
            $nw = max(2, (int)round($w * $r)); $nh = max(2, (int)round($h * $r));
            $dst = imagecreatetruecolor($nw, $nh);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 0, 0, 0));
            imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        }
        imageinterlace($dst, false);   // JPEG simple (le boîtier ne lit pas le progressif)
        ob_start(); imagejpeg($dst, null, 82); $jpg = ob_get_clean();
        cache_set('vigjpg_' . ($grand ? 'g' : ($pochette ? 'c' : '')) . $id, $jpg);
    }
    header('Content-Type: image/jpeg'); header('Content-Length: ' . strlen($jpg));
    echo $jpg; exit;
}

// ---------------------------------------------------------------- départs directs
if ($a === 'trajet') {
    $de = trim(mb_substr($_GET['de'] ?? '', 0, 80));
    $vers = trim(mb_substr($_GET['vers'] ?? '', 0, 80));
    if ($de === '' || $vers === '') json_out(['erreur' => 'Il me faut une station de départ et une destination.']);
    json_out(trajet($de, $vers, mb_substr($_GET['ligne'] ?? '', 0, 6)));
}

json_out(['erreur' => 'action inconnue'], 400);
