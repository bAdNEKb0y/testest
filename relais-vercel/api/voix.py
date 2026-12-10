# Voix (Piper) et oreilles (Vosk) de Komi, calculées sur Vercel même : aucune clé, aucun compte en plus.
# Appelé seulement par relay.php, qui envoie l'en-tête X-Komi-Jeton (dérivé de CODE_APPAREIL).
#   POST /api/voix?m=parler   corps JSON {"texte", "genre": "femme"|"homme", "debit"}  → son brut 16 kHz mono 16 bits
#   POST /api/voix?m=ecouter  corps = fichier WAV                                       → {"texte": "..."}
#   POST /api/voix?m=prim     corps JSON {"chemin": "places?q=…"}                         → réponse de PRIM (Navitia)
#        (le PHP de Vercel a un vieil OpenSSL que PRIM refuse ; Python, lui, parle le TLS récent)
#   GET  /api/voix?m=sante                                                              → modèles déjà chargés
# Les modèles sont téléchargés au premier appel puis gardés dans /tmp tant que l'instance vit.
import hashlib
import hmac
import io
import json
import os
import re
import threading
import urllib.parse
import urllib.request
import wave
import zipfile
from http.server import BaseHTTPRequestHandler

import numpy as np

DOSSIER = '/tmp/komi-modeles'
PIPER = 'https://huggingface.co/rhasspy/piper-voices/resolve/main/fr/fr_FR/'
# modèles « low » d'abord : 2 à 3 fois plus rapides (réponse plus vite) ; « medium » si le premier est introuvable
VOIX = {'femme': ['siwis/low/fr_FR-siwis-low', 'siwis/medium/fr_FR-siwis-medium'],
        'homme': ['gilles/low/fr_FR-gilles-low', 'tom/medium/fr_FR-tom-medium']}
VOSK_ZIP = 'https://alphacephei.com/vosk/models/vosk-model-small-fr-0.22.zip'
VOSK_NOM = 'vosk-model-small-fr-0.22'
TAUX = 16000
MAX_TEXTE = 1000
MAX_WAV = 3_000_000

_verrou = threading.Lock()
_voix = {}
_vosk = None


def jeton_attendu():
    code = os.environ.get('CODE_APPAREIL', '')
    return hashlib.sha256(('komi-voix:' + code).encode()).hexdigest() if len(code) >= 12 else None


def telecharger(url, dest):
    if os.path.exists(dest):
        return
    os.makedirs(os.path.dirname(dest), exist_ok=True)
    tmp = dest + '.part'
    req = urllib.request.Request(url, headers={'User-Agent': 'KomiCompagnon/1.0'})
    with urllib.request.urlopen(req, timeout=40) as r, open(tmp, 'wb') as f:
        while True:
            bloc = r.read(1 << 20)
            if not bloc:
                break
            f.write(bloc)
    os.replace(tmp, dest)


def voix(genre):
    with _verrou:
        if genre not in _voix:
            from piper import PiperVoice
            erreur = None
            for nom in VOIX[genre]:
                base = os.path.join(DOSSIER, os.path.basename(nom))
                try:
                    telecharger(PIPER + nom + '.onnx.json', base + '.onnx.json')
                    telecharger(PIPER + nom + '.onnx', base + '.onnx')
                    _voix[genre] = PiperVoice.load(base + '.onnx')
                    break
                except Exception as e:   # modèle introuvable : on essaie le suivant
                    erreur = e
            if genre not in _voix:
                raise erreur
        return _voix[genre]


def vosk():
    global _vosk
    with _verrou:
        if _vosk is None:
            import vosk as v
            v.SetLogLevel(-1)
            dossier = os.path.join(DOSSIER, VOSK_NOM)
            if not os.path.isdir(dossier):
                z = os.path.join(DOSSIER, VOSK_NOM + '.zip')
                telecharger(VOSK_ZIP, z)
                with zipfile.ZipFile(z) as f:
                    f.extractall(DOSSIER)
                os.remove(z)
            _vosk = v.Model(dossier)
        return _vosk


def reechantillonner(s, taux):
    """int16 mono à n'importe quel taux → int16 mono 16 kHz (interpolation linéaire). Fonction pure."""
    if taux == TAUX or len(s) < 2:
        return s.astype(np.int16)
    n = int((len(s) - 1) * TAUX / taux) + 1
    x = np.arange(n) * (taux / TAUX)
    return np.clip(np.round(np.interp(x, np.arange(len(s)), s.astype(np.float64))), -32768, 32767).astype(np.int16)


def wav_en_mono16k(octets):
    """WAV PCM 16 bits → tableau int16 mono 16 kHz, ou None. Fonction pure."""
    try:
        with wave.open(io.BytesIO(octets)) as w:
            if w.getsampwidth() != 2 or not 1 <= w.getnchannels() <= 8 or not 4000 <= w.getframerate() <= 192000:
                return None
            brut = np.frombuffer(w.readframes(w.getnframes()), dtype='<i2')
            c = w.getnchannels()
            brut = brut[: len(brut) // c * c].reshape(-1, c).mean(axis=1)
            return reechantillonner(brut, w.getframerate())
    except (wave.Error, EOFError, ValueError):
        return None


def parler(texte, genre, debit):
    from piper import SynthesisConfig
    v = voix(genre)
    cfg = SynthesisConfig(length_scale=1.0 / debit)
    morceaux, taux = [], TAUX
    for ch in v.synthesize(texte, syn_config=cfg):
        morceaux.append(np.frombuffer(ch.audio_int16_bytes, dtype='<i2'))
        taux = ch.sample_rate
    if not morceaux:
        return b''
    return reechantillonner(np.concatenate(morceaux), taux).astype('<i2').tobytes()


def ecouter(octets):
    from vosk import KaldiRecognizer
    s = wav_en_mono16k(octets)
    if s is None:
        raise ValueError('WAV illisible (il faut du PCM 16 bits)')
    rec = KaldiRecognizer(vosk(), TAUX)
    brut = s.astype('<i2').tobytes()
    for i in range(0, len(brut), 8000):
        rec.AcceptWaveform(brut[i:i + 8000])
    return json.loads(rec.FinalResult()).get('text', '').strip()


PRIM_NAV = 'https://prim.iledefrance-mobilites.fr/marketplace/v2/navitia/'
PRIM_CHEMINS = re.compile(r'^(places|journeys|pt_objects|stop_areas/[A-Za-z0-9:_.%-]+/departures|lines/[A-Za-z0-9:_.%-]+/line_reports)\?[^\s]*$')


def prim(chemin):
    """Relaie une requête Navitia vers PRIM avec le jeton PRIM_KEY de Vercel. Renvoie (code, corps, type)."""
    if not PRIM_CHEMINS.match(chemin or ''):
        return 400, {'erreur': 'chemin refusé'}, 'application/json; charset=utf-8'
    cle = (os.environ.get('PRIM_KEY') or '').strip()
    if not cle:
        return 503, {'erreur': 'PRIM_KEY absente'}, 'application/json; charset=utf-8'
    req = urllib.request.Request(PRIM_NAV + chemin, headers={'apikey': cle, 'Accept': 'application/json', 'User-Agent': 'Komi'})
    try:
        with urllib.request.urlopen(req, timeout=12) as r:
            return r.status, r.read(), 'application/json; charset=utf-8'
    except urllib.error.HTTPError as e:
        return e.code, e.read()[:2000], 'application/json; charset=utf-8'


class handler(BaseHTTPRequestHandler):
    def _repondre(self, code, corps, type_='application/json; charset=utf-8'):
        if isinstance(corps, (dict, list)):
            corps = json.dumps(corps, ensure_ascii=False).encode()
        self.send_response(code)
        self.send_header('Content-Type', type_)
        self.send_header('Content-Length', str(len(corps)))
        self.send_header('Cache-Control', 'no-store')
        self.end_headers()
        self.wfile.write(corps)

    def _autorise(self):
        attendu = jeton_attendu()
        recu = self.headers.get('X-Komi-Jeton', '')
        return attendu is not None and hmac.compare_digest(attendu, recu)

    def _mode(self):
        return urllib.parse.parse_qs(urllib.parse.urlparse(self.path).query).get('m', [''])[0]

    def do_GET(self):
        if self._mode() != 'sante':
            return self._repondre(404, {'erreur': 'inconnu'})
        if not self._autorise():
            return self._repondre(401, {'erreur': 'jeton'})
        self._repondre(200, {'voix_chargees': sorted(_voix), 'oreilles_chargees': _vosk is not None})

    def do_POST(self):
        if not self._autorise():
            return self._repondre(401, {'erreur': 'jeton'})
        n = int(self.headers.get('Content-Length') or 0)
        if n <= 0 or n > MAX_WAV:
            return self._repondre(413 if n > MAX_WAV else 400, {'erreur': 'taille'})
        corps = self.rfile.read(n)
        m = self._mode()
        try:
            if m == 'parler':
                d = json.loads(corps)
                texte = str(d.get('texte', '')).strip()[:MAX_TEXTE]
                if not texte:
                    return self._repondre(400, {'erreur': 'texte vide'})
                genre = d.get('genre') if d.get('genre') in VOIX else 'femme'
                debit = min(1.3, max(0.8, float(d.get('debit') or 1)))
                pcm = parler(texte, genre, debit)
                if not pcm:
                    return self._repondre(502, {'erreur': 'rien de synthétisé'})
                return self._repondre(200, pcm, 'audio/L16; rate=16000; channels=1')
            if m == 'ecouter':
                return self._repondre(200, {'texte': ecouter(corps)})
            if m == 'prim':
                return self._repondre(*prim(json.loads(corps).get('chemin', '')))
            return self._repondre(404, {'erreur': 'inconnu'})
        except ValueError as e:
            return self._repondre(400, {'erreur': str(e)})
        except Exception as e:  # téléchargement raté, modèle absent…
            return self._repondre(502, {'erreur': type(e).__name__ + ': ' + str(e)[:200]})
