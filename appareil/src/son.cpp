#include "taches.h"
#include "son.h"
#include "config.h"
#include "ui.h"
#include <Wire.h>
#include <ESP_I2S.h>
#include <es8311.h>
#include <math.h>
#include <Audio.h>   // bibliothèque ESP32-audioI2S (radio)

static I2SClass i2s;
static es8311_handle_t es8311 = nullptr;
static SemaphoreHandle_t verrouI2S = nullptr;
static int gainDb = 30;

// ------------------------------------------------------------------ ES7210 (les deux micros), d'après le pilote Espressif esp_codec_dev
static void ecrire7210(uint8_t reg, uint8_t val) {
  Wire.beginTransmission(ES7210_ADRESSE);
  Wire.write(reg);
  Wire.write(val);
  Wire.endTransmission();
}
static uint8_t lire7210(uint8_t reg) {
  Wire.beginTransmission(ES7210_ADRESSE);
  Wire.write(reg);
  Wire.endTransmission(false);
  Wire.requestFrom((int)ES7210_ADRESSE, 1);
  return Wire.available() ? Wire.read() : 0;
}
static void bits7210(uint8_t reg, uint8_t masque, uint8_t val) { ecrire7210(reg, (lire7210(reg) & ~masque) | (val & masque)); }

static uint8_t gainIndex(int db) {
  if (db >= 37) return 14;
  if (db >= 36) return 13;
  if (db >= 34) return 12;
  if (db < 0) db = 0;
  return db / 3;  // 0 dB .. 33 dB par pas de 3
}
static void micros7210() {
  for (int i = 0; i < 4; i++) bits7210(0x43 + i, 0x10, 0x00);
  ecrire7210(0x4B, 0xFF);
  ecrire7210(0x4C, 0xFF);
  // MIC1 et MIC2
  bits7210(0x01, 0x0B, 0x00);
  ecrire7210(0x4B, 0x00);
  bits7210(0x43, 0x10, 0x10);
  bits7210(0x43, 0x0F, gainIndex(gainDb));
  bits7210(0x44, 0x10, 0x10);
  bits7210(0x44, 0x0F, gainIndex(gainDb));
  ecrire7210(0x12, 0x00);  // pas de TDM
}
static bool init7210() {
  Wire.beginTransmission(ES7210_ADRESSE);
  if (Wire.endTransmission() != 0) return false;
  ecrire7210(0x00, 0xFF);
  ecrire7210(0x00, 0x41);
  ecrire7210(0x01, 0x3F);
  ecrire7210(0x09, 0x30);
  ecrire7210(0x0A, 0x30);
  ecrire7210(0x23, 0x2A);
  ecrire7210(0x22, 0x0A);
  ecrire7210(0x20, 0x0A);
  ecrire7210(0x21, 0x2A);
  bits7210(0x08, 0x01, 0x00);  // esclave : l'ESP32 fournit les horloges
  ecrire7210(0x40, 0x43);
  ecrire7210(0x41, 0x70);
  ecrire7210(0x42, 0x70);
  ecrire7210(0x07, 0x20);
  ecrire7210(0x02, 0xC1);
  micros7210();
  uint8_t horloges = lire7210(0x01);
  uint8_t r11 = lire7210(0x11);
  ecrire7210(0x11, ((r11 & 0x1F) | 0x60) & 0xFC);  // 16 bits, format I2S
  // mise en route
  ecrire7210(0x01, horloges);
  ecrire7210(0x06, 0x00);
  ecrire7210(0x40, 0x43);
  ecrire7210(0x47, 0x08);
  ecrire7210(0x48, 0x08);
  ecrire7210(0x49, 0x08);
  ecrire7210(0x4A, 0x08);
  micros7210();
  ecrire7210(0x40, 0x43);
  ecrire7210(0x00, 0x71);
  ecrire7210(0x00, 0x41);
  bits7210(0x14, 0x03, 0x00);
  bits7210(0x15, 0x03, 0x00);
  return true;
}

// ------------------------------------------------------------------ démarrage
static bool demarrerI2S() {
  i2s.setPins(I2S_BCLK, I2S_WS, I2S_DOUT, I2S_DIN, I2S_MCLK);
  return i2s.begin(I2S_MODE_STD, TAUX, I2S_DATA_BIT_WIDTH_16BIT, I2S_SLOT_MODE_STEREO, I2S_STD_SLOT_BOTH);
}

// ------------------------------------------------------------------ radio : le lecteur prend les broches I2S le temps de la musique
static Audio *lecteur = nullptr;
static volatile bool radioOn = false;
static char titreFlux[160] = "";
static portMUX_TYPE verrouTitre = portMUX_INITIALIZER_UNLOCKED;
String audio::titreRadio() {
  char t[160];
  portENTER_CRITICAL(&verrouTitre); memcpy(t, titreFlux, sizeof t); portEXIT_CRITICAL(&verrouTitre);
  t[sizeof t - 1] = 0;
  return String(t);
}
static void tacheRadio(void *) {
  while (true) {
    if (radioOn && lecteur) {
      // pris le temps d'un tour : radioStop() attend la fin du tour au lieu de couper le lecteur en plein travail
      xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
      if (radioOn) lecteur->loop();
      xSemaphoreGiveRecursive(verrouI2S);
      vTaskDelay(1);
    }
    else vTaskDelay(pdMS_TO_TICKS(50));
  }
}
bool audio::radio(const String &url) {
  if (!url.startsWith("http")) return false;
  xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
  if (!lecteur) {
    lecteur = new Audio(I2S_NUM_1);
    Audio::audio_info_callback = [](Audio::msg_t m) {   // titre du morceau annoncé par la radio
      if (m.e != Audio::evt_streamtitle || !m.msg) return;
      portENTER_CRITICAL(&verrouTitre); strlcpy(titreFlux, m.msg, sizeof titreFlux); portEXIT_CRITICAL(&verrouTitre);
    };
    tachePsram(tacheRadio, "radio", 8192, nullptr, 4, 0);
  }
  if (radioOn) lecteur->stopSong();
  portENTER_CRITICAL(&verrouTitre); titreFlux[0] = 0; portEXIT_CRITICAL(&verrouTitre);
  i2s.end();
  lecteur->setPinout(I2S_BCLK, I2S_WS, I2S_DOUT, I2S_MCLK);
  lecteur->setVolume(21);
  digitalWrite(PIN_AMPLI, HIGH);
  bool ok = lecteur->connecttohost(url.c_str());
  radioOn = ok;
  if (!ok) demarrerI2S();
  xSemaphoreGiveRecursive(verrouI2S);
  return ok;
}
void audio::radioStop() {
  if (!radioOn) return;
  xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
  radioOn = false;
  lecteur->stopSong();
  demarrerI2S();  // nos micros et notre voix reprennent les broches (l'ampli reste allumé)
  xSemaphoreGiveRecursive(verrouI2S);
}
bool audio::radioActive() { return radioOn; }
float audio::mesurerMicro(int ms) {
  radioStop();
  xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
  static int16_t brut[320 * 2];
  double e = 0; int n = 0;
  uint32_t t0 = millis();
  while ((int)(millis() - t0) < ms) {
    size_t lu = i2s.readBytes((char *)brut, sizeof brut);
    for (size_t j = 0; j + 1 < lu / 2; j += 2) { int32_t s = std::max(abs(brut[j]), abs(brut[j + 1])) * 2; e += (double)s * s; n++; }
  }
  xSemaphoreGiveRecursive(verrouI2S);
  return n ? std::min(1.0, sqrt(e / n) / 4000.0) : 0;
}
float audio::dbfsMicro(int ms) {
  radioStop();
  xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
  static int16_t brut[320 * 2];
  double e = 0; int n = 0;
  uint32_t t0 = millis();
  while ((int)(millis() - t0) < ms) {
    size_t lu = i2s.readBytes((char *)brut, sizeof brut);
    for (size_t j = 0; j + 1 < lu / 2; j += 2) { int32_t s = std::max(abs(brut[j]), abs(brut[j + 1])); e += (double)s * s; n++; }
  }
  xSemaphoreGiveRecursive(verrouI2S);
  double rms = n ? sqrt(e / n) : 0;
  return rms < 1 ? -90.f : std::max(-90.f, (float)(20.0 * log10(rms / 32768.0)));
}
void audio::lireMicro(float *mono, int n) {
  radioStop();
  xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
  static int16_t brut[256 * 2];
  int k = 0;
  while (k < n) {
    size_t lu = i2s.readBytes((char *)brut, sizeof brut);
    if (!lu) break;
    for (size_t j = 0; j + 1 < lu / 2 && k < n; j += 2) mono[k++] = (brut[j] + brut[j + 1]) * (0.5f / 32768.f);
  }
  while (k < n) mono[k++] = 0;
  xSemaphoreGiveRecursive(verrouI2S);
}
void audio::lireMicroStereo(float *g, float *d, int n) {
  radioStop();
  xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
  static int16_t brut[256 * 2];
  int k = 0, ratees = 0;
  while (k < n) {
    size_t lu = i2s.readBytes((char *)brut, sizeof brut);
    if (!lu) { if (++ratees > 20) break; continue; }
    for (size_t j = 0; j + 1 < lu / 2 && k < n; j += 2, k++) { g[k] = brut[j] / 32768.f; d[k] = brut[j + 1] / 32768.f; }
  }
  while (k < n) { g[k] = d[k] = 0; k++; }
  xSemaphoreGiveRecursive(verrouI2S);
}
float audio::niveauRadio() { return radioOn && lecteur && lecteur->isRunning() ? 1.f : 0.f; }

bool audio::demarrer() {
  verrouI2S = xSemaphoreCreateRecursiveMutex();
  // Comme l'exemple officiel Waveshare (08_ES8311) : l'ampli NS4150B (GPIO46, actif à l'état haut) est allumé
  // dès le départ et le reste. Avant, il n'était allumé qu'au moment de jouer, 8 ms avant le son : trop court
  // pour qu'il démarre, et coupé pendant l'écoute → le début (ou tout) du son pouvait être perdu.
  pinMode(PIN_AMPLI, OUTPUT);
  digitalWrite(PIN_AMPLI, HIGH);
  if (!demarrerI2S()) {
    Serial.println("[son] I2S : échec");
    return false;
  }
  es8311 = es8311_create(0, ES8311_ADDRRES_0);
  es8311_clock_config_t horloge = {};
  horloge.mclk_inverted = false;
  horloge.sclk_inverted = false;
  horloge.mclk_from_mclk_pin = true;
  horloge.mclk_frequency = TAUX * 256;
  horloge.sample_frequency = TAUX;
  bool ok = es8311 && es8311_init(es8311, &horloge, ES8311_RESOLUTION_16, ES8311_RESOLUTION_16) == ESP_OK;
  if (ok) {
    es8311_sample_frequency_config(es8311, horloge.mclk_frequency, TAUX);
    es8311_microphone_config(es8311, false);
    es8311_voice_volume_set(es8311, 70, nullptr);
    es8311_voice_mute(es8311, false);
  }
  bool micOk = init7210();
  Serial.printf("[son] haut-parleur %s, micros %s\n", ok ? "ok" : "ABSENT", micOk ? "ok" : "ABSENTS");
  return ok;
}

void audio::volume(int v) {
  if (es8311) es8311_voice_volume_set(es8311, constrain(v, 0, 100), nullptr);
}
void audio::gainMicro(int db) {
  gainDb = constrain(db, 0, 37);
  bits7210(0x43, 0x0F, gainIndex(gainDb));
  bits7210(0x44, 0x0F, gainIndex(gainDb));
}

// ------------------------------------------------------------------ lecture
static uint32_t ampliCoupeA = 0;
static void ampli(bool on) {
  // l'ampli reste allumé en permanence (voir audio::demarrer) ; on le remet seulement à l'état haut au cas où
  if (on) digitalWrite(PIN_AMPLI, HIGH);
}

static volatile bool sonEnCours = false;
static volatile uint32_t finDernierSon = 0;
void audio::jouer(const int16_t *pcm, size_t n, volatile bool *stop) {
  if (!pcm || !n) return;
  radioStop();
  xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
  sonEnCours = true;
  ampli(true);
  static int16_t st[512];
  size_t i = 0;
  while (i < n) {
    if (stop && *stop) break;
    size_t k = std::min<size_t>(256, n - i);
    double somme = 0;
    for (size_t j = 0; j < k; j++) {
      int16_t s = pcm[i + j];
      st[2 * j] = st[2 * j + 1] = s;
      somme += (double)s * s;
    }
    ui::niveau(sqrt(somme / k) / 5500.0);
    i2s.write((uint8_t *)st, k * 4);
    i += k;
  }
  memset(st, 0, sizeof st);
  i2s.write((uint8_t *)st, sizeof st);  // vide la fin pour éviter un clac
  ui::niveau(0);
  finDernierSon = millis();
  sonEnCours = false;
  xSemaphoreGiveRecursive(verrouI2S);
}

void audio::bip(int freq, int ms, float force) {
  int n = TAUX * ms / 1000;
  int16_t *b = (int16_t *)malloc(n * 2);
  if (!b) return;
  for (int i = 0; i < n; i++) {
    float env = std::min(1.f, std::min(i / 160.f, (n - i) / 400.f));
    b[i] = sinf(2 * PI * freq * i / TAUX) * 32767 * force * env;
  }
  jouer(b, n);
  free(b);
  ui::niveau(0);
}

void audio::melodie(const int *notes, int n, int ms) {
  for (int i = 0; i < n; i++) {
    if (notes[i] > 0) bip(notes[i], ms, 0.22f);
    else delay(ms);
  }
}

// ------------------------------------------------------------------ écoute (s'arrête tout seul quand on se tait)
uint8_t *audio::ecouter(size_t &taille, volatile bool *stop, uint32_t maxMs, uint32_t attenteDebutMs) {
  taille = 0;
  const size_t maxEch = TAUX * maxMs / 1000;
  uint8_t *wav = (uint8_t *)ps_malloc(44 + maxEch * 2);
  if (!wav) return nullptr;
  int16_t *ech = (int16_t *)(wav + 44);
  radioStop();
  xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
  // (l'ampli reste allumé pendant l'écoute : rien ne joue, donc rien n'est capté)
  static int16_t brut[320 * 2];
  // vide ce qui traîne dans le tampon
  for (int i = 0; i < 4; i++) i2s.readBytes((char *)brut, sizeof brut);

  size_t n = 0;
  int canal = -1;
  float bruit = 0, seuil = 400;
  int trames = 0, voix = 0, silence = 0, debutVoix = -1;
  bool parle = false;
  const float gainLogiciel = 2.0f;
  int ratees = 0;
  int pauses = 0;
  while (n + 320 <= maxEch) {
    if (stop && *stop) break;
    size_t lu = i2s.readBytes((char *)brut, sizeof brut);
    if (lu < sizeof brut) { if (++ratees > 50) break; continue; }   // micro muet : on abandonne au lieu de boucler sans fin
    ratees = 0;
    // choisit le micro qui capte le mieux (le premier quart de seconde)
    if (canal < 0) {
      double l = 0, r = 0;
      for (int j = 0; j < 320; j++) { l += fabs(brut[2 * j]); r += fabs(brut[2 * j + 1]); }
      if (trames >= 6) canal = l >= r ? 0 : 1;
    }
    int c = canal < 0 ? 0 : canal;
    double e = 0;
    for (int j = 0; j < 320; j++) {
      int32_t s = brut[2 * j + c] * gainLogiciel;
      s = constrain(s, -32767, 32767);
      ech[n + j] = s;
      e += (double)s * s;
    }
    n += 320;
    float rms = sqrt(e / 320);
    trames++;
    if (trames <= 8) { bruit += rms / 8; if (trames == 8) seuil = std::max(bruit * 3.0f, 380.f); continue; }
    ui::niveau(std::min(1.f, rms / 4000.f));
    if (!parle) {
      voix = rms > seuil ? voix + 1 : 0;
      if (voix >= 3) { parle = true; debutVoix = std::max(0, (int)trames - 18); silence = 0; }
      if (trames > (int)(attenteDebutMs / 20)) break;  // personne ne parle
    } else {
      // Patient : il attend 1,2 s de silence avant de considérer que tu as fini. Si tu as déjà hésité
      // (pauses en cours de phrase), il t'accorde un peu plus, jusqu'à 2 s. Toucher l'écran envoie tout de suite.
      if (rms < seuil * 0.75f) silence++;
      else { if (silence >= 15) pauses++; silence = 0; }
      if (silence >= std::min(100, 60 + 15 * pauses)) break;
    }
  }
  xSemaphoreGiveRecursive(verrouI2S);
  ui::niveau(0);
  if (!parle && !(stop && *stop && n > TAUX / 2)) { free(wav); return nullptr; }
  // garde un peu avant le début de la voix
  size_t debut = debutVoix > 0 ? (size_t)debutVoix * 320 : 0;
  if (debut > 0 && debut < n) { memmove(ech, ech + debut, (n - debut) * 2); n -= debut; }
  uint32_t octets = n * 2;
  auto mot32 = [&](int pos, uint32_t v) { memcpy(wav + pos, &v, 4); };
  auto mot16 = [&](int pos, uint16_t v) { memcpy(wav + pos, &v, 2); };
  memcpy(wav, "RIFF", 4); mot32(4, 36 + octets); memcpy(wav + 8, "WAVEfmt ", 8);
  mot32(16, 16); mot16(20, 1); mot16(22, 1); mot32(24, TAUX); mot32(28, TAUX * 2); mot16(32, 2); mot16(34, 16);
  memcpy(wav + 36, "data", 4); mot32(40, octets);
  taille = 44 + octets;
  return wav;
}

// ------------------------------------------------------------------ diagnostic du haut-parleur (commande « son »)
static int lire8311(uint8_t reg) {
  Wire.beginTransmission(ES8311_ADRESSE);
  Wire.write(reg);
  if (Wire.endTransmission(false) != 0) return -1;
  if (Wire.requestFrom((int)ES8311_ADRESSE, 1) != 1) return -1;
  return Wire.read();
}
String audio::diagnostic() {
  String r = "ampli GPIO46=" + String(digitalRead(PIN_AMPLI)) + ", codec " + String(es8311 ? "ok" : "ABSENT") + ", registres ES8311 :";
  static const uint8_t regs[] = {0x00, 0x01, 0x02, 0x09, 0x0A, 0x0D, 0x0E, 0x12, 0x13, 0x14, 0x31, 0x32, 0x37};
  for (uint8_t g : regs) { int v = lire8311(g); char b[16]; snprintf(b, sizeof b, " %02X=%s", g, v < 0 ? "??" : String(v, HEX).c_str()); r += b; }
  // son d'essai : 1 seconde, assez fort
  int n = TAUX;
  int16_t *b = (int16_t *)malloc(n * 2);
  if (b) {
    for (int i = 0; i < n; i++) {
      float env = std::min(1.f, std::min(i / 400.f, (n - i) / 400.f));
      b[i] = sinf(2 * PI * 660 * i / TAUX) * 32767 * 0.45f * env;
    }
    jouer(b, n);
    free(b);
  }
  return r;
}

// ------------------------------------------------------------------ mains libres : guetter une phrase
// Écoute en continu par petits morceaux de 20 ms (le haut-parleur peut passer entre deux). Dès que quelqu'un parle,
// enregistre la phrase avec 0,4 s d'avant (pour ne pas couper « Komi »), jusqu'à 0,6 s de silence ou 5 s.
// Le niveau du silence de la pièce est appris en continu ; « sensibilite » > 1 rend l'éveil plus difficile.
static void enteteWav(uint8_t *wav, size_t n) {
  uint32_t octets = n * 2;
  auto mot32 = [&](int pos, uint32_t v) { memcpy(wav + pos, &v, 4); };
  auto mot16 = [&](int pos, uint16_t v) { memcpy(wav + pos, &v, 2); };
  memcpy(wav, "RIFF", 4); mot32(4, 36 + octets); memcpy(wav + 8, "WAVEfmt ", 8);
  mot32(16, 16); mot16(20, 1); mot16(22, 1); mot32(24, TAUX); mot32(28, TAUX * 2); mot16(32, 2); mot16(34, 16);
  memcpy(wav + 36, "data", 4); mot32(40, octets);
}
uint8_t *audio::guetter(size_t &taille, uint32_t attenteMs, float sensibilite, volatile bool *stop) {
  taille = 0;
  const int TR = 320, AVANT = 20;              // trames de 20 ms ; 0,4 s gardées avant la voix
  const size_t maxEch = TAUX * 8;
  static int16_t *anneau = nullptr;            // les 0,4 dernières secondes (PSRAM)
  static float bruit = 300;                    // niveau du silence de la pièce
  static int16_t brut[TR * 2];
  if (!anneau) anneau = (int16_t *)ps_malloc(AVANT * TR * 2);
  if (!anneau) return nullptr;
  uint8_t *wav = nullptr;
  int16_t *ech = nullptr;
  size_t n = 0;
  int pos = 0, rempli = 0, voix = 0, silence = 0, trameVoix = 0;
  bool parle = false;
  uint32_t t0 = millis();
  while (true) {
    if ((stop && *stop) || radioOn) break;
    if (!parle && millis() - t0 > attenteMs) break;
    // un son vient d'être joué (bip, voix) : ce qu'on capte, c'est lui → on recommence à zéro
    if (sonEnCours || millis() - finDernierSon < 400) {
      if (parle) { free(wav); wav = nullptr; parle = false; }
      rempli = 0; voix = 0; n = 0; trameVoix = 0;
      vTaskDelay(pdMS_TO_TICKS(40));
      continue;
    }
    xSemaphoreTakeRecursive(verrouI2S, portMAX_DELAY);
    size_t lu = i2s.readBytes((char *)brut, sizeof brut);
    xSemaphoreGiveRecursive(verrouI2S);
    if (lu < sizeof brut) { vTaskDelay(1); continue; }
    int16_t *dest = parle ? ech + n : anneau + pos * TR;
    double e = 0;
    for (int j = 0; j < TR; j++) {
      int32_t s = (int32_t)brut[2 * j] + brut[2 * j + 1];   // les deux micros ensemble
      s = constrain(s, -32767, 32767);
      dest[j] = s;
      e += (double)s * s;
    }
    float rms = sqrt(e / TR);
    float seuil = std::max(bruit * 3.2f, 520.f) * sensibilite;
    if (!parle) {
      if (rms < bruit * 2.2f || bruit < 120) bruit = bruit * 0.97f + rms * 0.03f;
      bruit = constrain(bruit, 60.f, 6000.f);
      pos = (pos + 1) % AVANT; if (rempli < AVANT) rempli++;
      voix = rms > seuil ? voix + 1 : 0;
      if (voix >= 4) {   // 80 ms de voix d'affilée : quelqu'un parle
        wav = (uint8_t *)ps_malloc(44 + maxEch * 2);
        if (!wav) return nullptr;
        ech = (int16_t *)(wav + 44);
        for (int k = 0; k < rempli; k++) memcpy(ech + k * TR, anneau + ((pos - rempli + k + AVANT) % AVANT) * TR, TR * 2);
        n = rempli * TR;
        parle = true; silence = 0; trameVoix = voix;
      }
    } else {
      n += TR;
      if (rms > seuil * 0.6f) { silence = 0; trameVoix++; } else silence++;
      if (silence >= 55 || n + TR > maxEch) break;   // 1,1 s de silence : la phrase est finie
    }
  }
  if (!parle) return nullptr;
  if (trameVoix < 12 || (stop && *stop)) { free(wav); return nullptr; }   // moins de 0,25 s de voix : un bruit (claquement, porte…)
  enteteWav(wav, n);
  taille = 44 + n * 2;
  return wav;
}
