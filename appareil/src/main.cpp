// Nexxus — compagnon IA sur Waveshare ESP32-S3-Touch-AMOLED-1.75
// Le boîtier est le corps (visage, oreilles, voix). Le cerveau est sur ton serveur (relay.php → Claude).
#include <Arduino.h>
#include <Wire.h>
#include <WiFi.h>
#include <ArduinoJson.h>
#include <Arduino_GFX.h>
#include <canvas/Arduino_Canvas.h>
#include <databus/Arduino_ESP32QSPI.h>
#include <display/Arduino_CO5300.h>
#include <TouchDrvCSTXXX.hpp>
#include <SensorQMI8658.hpp>
#define XPOWERS_CHIP_AXP2101
#include <XPowersLib.h>
#include "config.h"
#include "reglages.h"
#include "ui.h"
#include "son.h"
#include "cerveau.h"
#include "reseau.h"
#include "ble.h"
#include "http.h"
#include "taches.h"
#include <JPEGDEC.h>
#include <Preferences.h>
#include <esp_attr.h>
#if __has_include("esp_core_dump.h")
#include "esp_core_dump.h"
#endif

static Arduino_ESP32QSPI *bus = new Arduino_ESP32QSPI(LCD_CS, LCD_SCLK, LCD_SDIO0, LCD_SDIO1, LCD_SDIO2, LCD_SDIO3);
static Arduino_CO5300 *ecran = new Arduino_CO5300(bus, LCD_RESET, 0, ECRAN, ECRAN, 6, 0, 0, 0);
// Deux images en mémoire : on dessine la suivante pendant que la précédente part vers l'écran (plus fluide)
class Canevas : public Arduino_Canvas {
public:
  using Arduino_Canvas::Arduino_Canvas;
  void tampon(uint16_t *f) { _framebuffer = f; }
};
static Canevas *canevas = nullptr;
static uint16_t *tampons[2] = {nullptr, nullptr};
static int tamponDessin = 0;
static QueueHandle_t fileEnvoi;
static SemaphoreHandle_t envoiFini;
static volatile bool doitAllumer = false, doitEteindre = false;
static int lumVoulue = 0, lumEnvoyee = -1;
static void tacheEnvoi(void *) {
  uint16_t *fb;
  while (true) {
    if (xQueueReceive(fileEnvoi, &fb, portMAX_DELAY) != pdTRUE) continue;
    ecran->startWrite();
    ecran->writeAddrWindow(0, 0, ECRAN, ECRAN);
    bus->writePixelsRapide(fb, ECRAN * ECRAN);
    ecran->endWrite();
    xSemaphoreGive(envoiFini);
    vTaskDelay(1);   // laisse respirer le cœur 0 (sinon le chien de garde redémarre tout)
  }
}
// commandes à l'écran : seulement quand aucune image n'est en train de partir
static void commandesEcran() {
  if (doitEteindre) { doitEteindre = false; ecran->setBrightness(0); ecran->displayOff(); lumEnvoyee = 0; }
  if (doitAllumer) { doitAllumer = false; ecran->displayOn(); lumEnvoyee = -1; }
  if (lumVoulue != lumEnvoyee) { ecran->setBrightness(lumVoulue); lumEnvoyee = lumVoulue; }
}
static TouchDrvCST92xx tactile;
static SensorQMI8658 imu;
static XPowersPMU pmu;
static bool tactileOk = false, imuOk = false, pmuOk = false;

static uint32_t derniereActivite = 0;
static uint32_t nbDemarrages = 0, nbPlantages = 0; static int dernierPlantage = 0;   // carnet des démarrages (setup)
RTC_NOINIT_ATTR static uint32_t etapeBoucle;   // où en était la boucle : survit à un plantage, pour savoir où chercher
static String detailPlantage;                  // tâche + adresses du dernier plantage (gardé en mémoire)
static int luminositeActuelle = -1;
static bool ecranEteint = false, veilleForcee = false;
// mode école : écran éteint, aucun son, le toucher ne fait rien ; appui long 3 s sur BOOT pour sortir
static bool ecoleActif = false;
static time_t ecoleJusqua = 0;
static int ecoleSautJour = -1, ecoleMinutesDemande = 0;
static uint32_t ecoleDemarreA = 0;
static int batterie = -1;
static bool enCharge = false;

// ------------------------------------------------------------------ minuteurs
struct Minuteur { uint32_t fin, total; String nom; };
static std::vector<Minuteur> minuteurs;
static SemaphoreHandle_t verrouMin;
static volatile bool sonnerie = false;
static volatile bool reveilActif = false;
static void allumerEcran();
static uint32_t sonnerieDebut = 0;

static void ajouterMinuteur(uint32_t s, const String &nom) {
  xSemaphoreTake(verrouMin, portMAX_DELAY);
  if (minuteurs.size() < 5) minuteurs.push_back({millis() + s * 1000, s * 1000, nom});
  xSemaphoreGive(verrouMin);
}
static void annulerMinuteurs() {
  xSemaphoreTake(verrouMin, portMAX_DELAY);
  minuteurs.clear();
  xSemaphoreGive(verrouMin);
  sonnerie = false;
}
static volatile bool testSon = false;
static bool estLaNuit();
static bool nePasDeranger();
static bool sonsPermis();
// hauteur d'une note (méthode YIN simplifiée) : renvoie la fréquence en Hz, 0 si rien de net
static float hauteurNote(const float *x, int n, int taux) {
  const int tMin = taux / 1100, tMax = std::min(n / 2, taux / 60);
  static float d[400];
  double e = 0; for (int i = 0; i < n; i++) e += x[i] * x[i];
  if (sqrt(e / n) < 0.004) return 0;   // trop silencieux
  int W = n - tMax;
  float cumul = 0; d[0] = 1;
  for (int t = 1; t <= tMax && t < 400; t++) {
    float s = 0;
    for (int i = 0; i < W; i++) { float v = x[i] - x[i + t]; s += v * v; }
    cumul += s;
    d[t] = cumul > 0 ? s * t / cumul : 1;
  }
  int best = -1;
  for (int t = tMin; t < tMax - 1 && t < 399; t++) if (d[t] < 0.15f) { while (t + 1 < tMax && d[t + 1] < d[t]) t++; best = t; break; }
  if (best < 1 || best + 1 >= 400) return 0;   // pas de voisin pour affiner : on renonce
  float a = d[best - 1], b = d[best], c = d[best + 1], den = a - 2 * b + c;
  float tt = best + (fabsf(den) > 1e-6f ? 0.5f * (a - c) / den : 0);
  return taux / tt;
}
// radar sonore : d'où vient le bruit ? On compare l'arrivée du son sur les deux micros (quelques centièmes de milliseconde d'écart)
// et sa force de chaque côté ; on devine aussi ce que c'est (voix, choc, musique, bruit).
static void ecouterRadar() {
  const int N = 1024;
  static float *g = nullptr, *d = nullptr;
  if (!g) { g = (float *)ps_malloc(N * sizeof(float)); d = (float *)ps_malloc(N * sizeof(float)); }
  if (!g || !d) { vTaskDelay(pdMS_TO_TICKS(500)); return; }
  audio::lireMicroStereo(g, d, N);
  double mg = 0, md = 0; for (int i = 0; i < N; i++) { mg += g[i]; md += d[i]; }
  mg /= N; md /= N;
  double eg = 0, ed = 0, pic = 0; int zc = 0;
  for (int i = 0; i < N; i++) {
    g[i] -= mg; d[i] -= md;
    eg += g[i] * g[i]; ed += d[i] * d[i];
    float v = fabsf(g[i] + d[i]) * 0.5f; if (v > pic) pic = v;
    if (i && ((g[i] >= 0) != (g[i - 1] >= 0))) zc++;
  }
  float rg = sqrt(eg / N), rd = sqrt(ed / N), rms = (rg + rd) * 0.5f;
  static float fond = 0.002f, avant = 0; static int fortDeSuite = 0;
  float db = 20 * log10f(rms + 1e-7f), dbFond = 20 * log10f(fond + 1e-7f);
  bool fort = rms > fond * 3.2f && rms > 0.0025f;
  if (!fort) { fond = fond * 0.97f + rms * 0.03f; fortDeSuite = 0; avant = rms; return; }   // le calme apprend le bruit de fond
  fortDeSuite++;
  // écart de temps entre les micros : corrélation sur ±6 échantillons, affinée entre deux points
  const int L = 6; float cc[2 * L + 1];
  for (int k = -L; k <= L; k++) {
    double sm = 0;
    for (int i = L; i < N - L; i++) sm += g[i] * d[i + k];
    cc[k + L] = sm;
  }
  int best = 0; for (int k = 1; k < 2 * L + 1; k++) if (cc[k] > cc[best]) best = k;
  float decal = best - L;
  if (best > 0 && best < 2 * L) { float a = cc[best - 1], b = cc[best], c = cc[best + 1], den = a - 2 * b + c; if (fabsf(den) > 1e-9f) decal += 0.5f * (a - c) / den; }
  float coherence = cc[best] / (float)(sqrt(eg * ed) + 1e-9);
  const float ECART_MAX = 2.2f;   // ≈ 4,5 cm entre les micros à 16 kHz
  // le son arrive d'abord sur le micro le plus proche : si la voie de droite est en retard, le son vient de gauche
  float angle = asinf(constrain(-decal / ECART_MAX, -1.f, 1.f)) * 180 / PI;
  float ild = 20 * log10f((rd + 1e-7f) / (rg + 1e-7f));   // plus fort d'un côté
  if (coherence < 0.4f) angle = constrain(ild * 12, -90.f, 90.f);   // son trop diffus : on se fie à la force
  else angle = constrain(angle * 0.8f + ild * 3, -90.f, 90.f);
  // ce que c'est (approximatif)
  float zcr = zc / (float)N, crete = pic / (rms + 1e-7f);
  int type = 0;
  if (crete > 5.5f && rms > avant * 2.5f) type = 2;                 // choc : claquement, porte, pas
  else if (fortDeSuite > 12 && zcr > 0.01f && zcr < 0.2f) type = 3; // son qui dure : musique
  else if (zcr > 0.015f && zcr < 0.14f && crete < 5.5f) type = 1;   // voix
  avant = rms;
  float force = constrain((db - dbFond) / 30.f, 0.f, 1.f);
  static uint32_t dernier = 0;
  if (millis() - dernier > 110 || type == 2) {
    dernier = millis(); ui::radarSon(angle, force, type);
    static uint32_t dernierPing = 0;
    if (sonsPermis() && millis() - dernierPing > 900) {   // « ping » de sonar, pas plus d'un par seconde
      dernierPing = millis();
      audio::bip(1760, 30, 0.06f);
      audio::lireMicroStereo(g, d, N);   // on jette ce que le micro vient d'entendre : notre propre ping
      avant = 0;
    }
  }
}
// petits sons de l'interface : joués dans leur propre tâche pour ne jamais ralentir l'écran
static QueueHandle_t fileSonsUi = nullptr;
static bool sonsPermis() {
  return R.sonsUi && !ecoleActif && !cerveau::occupe() && !audio::radioActive() && !nePasDeranger() && !estLaNuit();
}
static void tacheSonsUi(void *) {
  const char *id;
  while (true) {
    if (xQueueReceive(fileSonsUi, &id, portMAX_DELAY) != pdTRUE) continue;
    if (!sonsPermis()) continue;
    String s = id;
    if (s == "tic") audio::bip(2400, 7, 0.09f);
    else if (s == "ouvrir") { audio::bip(988, 28, 0.10f); audio::bip(1480, 34, 0.10f); }
    else if (s == "grille") audio::bip(740, 22, 0.07f);
    else if (s == "bon") { audio::bip(1319, 55, 0.14f); audio::bip(1760, 70, 0.14f); }
    else if (s == "faux") audio::bip(311, 150, 0.14f);
    else if (s == "ding") audio::bip(1568, 140, 0.13f);
    else if (s == "lance") { static const int n[] = {523, 659, 784}; audio::melodie(n, 3, 35); }
    else if (s == "gagne") { static const int n[] = {784, 988, 1175, 1568}; audio::melodie(n, 4, 80); }
    else if (s == "clic") audio::bip(1800, 9, 0.07f);
  }
}
static void sonUi(const char *id) {   // appelé par l'écran : ne bloque jamais
  if (fileSonsUi && R.sonsUi) xQueueSend(fileSonsUi, &id, 0);
}
static void tacheTest(void *) {
  static const int gamme[] = {523, 659, 784, 1047};
  while (true) {
    String tc = ui::typeCarte();
    if (tc == "metronome") {   // un bip par temps, plus aigu sur le premier
      if (!ui::metroMarche) { vTaskDelay(pdMS_TO_TICKS(40)); continue; }
      uint32_t ib = 60000 / constrain(ui::metroBpm, 30, 240), mm = millis();
      if (ui::metroBattue && mm - ui::metroBattue < ib) { vTaskDelay(pdMS_TO_TICKS(std::min<uint32_t>(ib - (mm - ui::metroBattue), 20))); continue; }
      ui::metroNum = ui::metroBattue ? ui::metroNum + 1 : 0;
      ui::metroBattue = ui::metroBattue ? ui::metroBattue + ib : mm;
      if (millis() - ui::metroBattue > ib) ui::metroBattue = millis();   // rattrape un retard
      audio::bip(ui::metroNum % 4 == 0 ? 1568 : 1046, 28, 0.35f);
      continue;
    }
    if (tc == "radar" && !cerveau::occupe()) { ecouterRadar(); continue; }
    if (tc == "accordeur" && !cerveau::occupe()) {
      static float *ech = nullptr;
      if (!ech) ech = (float *)ps_malloc(2048 * sizeof(float));
      if (!ech) { vTaskDelay(pdMS_TO_TICKS(500)); continue; }
      audio::lireMicro(ech, 2048);
      float f = hauteurNote(ech, 2048, 16000);
      static float lisse = 0; static int vides = 0;
      if (f > 40 && f < 1100) { lisse = lisse > 0 && fabsf(f / lisse - 1) < 0.03f ? lisse * 0.6f + f * 0.4f : f; vides = 0; }
      else if (++vides > 6) lisse = 0;   // la note s'est éteinte
      ui::accordFreq = lisse;
      continue;
    }
    if (tc == "bruit" && !cerveau::occupe()) {   // sonomètre : estimation (le micro n'est pas étalonné)
      float db = audio::dbfsMicro(180) + 120 - (R.micro - 24);
      ui::bruitDb = constrain(db, 25.f, 115.f);
      continue;
    }
    if (tc == "test" && !cerveau::occupe()) {
      if (testSon) { testSon = false; audio::melodie(gamme, 4, 180); }
      else ui::niveauTest(audio::mesurerMicro(120));
    } else vTaskDelay(pdMS_TO_TICKS(300));
  }
}
static void tacheSonnerie(void *) {
  static const int notes[] = {1319, 0, 1319, 0, 1568, 0, 0, 0};
  while (true) {
    if (sonnerie && !cerveau::occupe() && !ecoleActif) {
      if (reveilActif) {  // réveil en douceur : de plus en plus fort
        static const int doux[] = {784, 988, 1175, 1568, 0, 0};
        float f = std::min(0.3f, 0.04f + (millis() - sonnerieDebut) / 90000.f * 0.26f);
        for (int i = 0; i < 6 && sonnerie; i++) { if (doux[i]) audio::bip(doux[i], 160, f); else delay(160); }
        if (millis() - sonnerieDebut > 10 * 60000) sonnerie = false;
        continue;
      }
      audio::melodie(notes, 8, 110);
      if (millis() - sonnerieDebut > 60000) sonnerie = false;
    } else vTaskDelay(pdMS_TO_TICKS(100));
  }
}

// ------------------------------------------------------------------ photos en plein écran (toucher une image)
struct DemandePhoto { String id, legende; bool plan = false, centre = false; int zoom = 0; };
static String planId, planTitre;
static bool planCentre = false;
static int planZoom = 15;
static QueueHandle_t filePhotos;
static uint16_t *photoPx = nullptr;
static int dessinPhoto(JPEGDRAW *d) {
  int w = std::min<int>(d->iWidth, ECRAN - d->x), h = std::min<int>(d->iHeight, ECRAN - d->y);
  if (w <= 0 || h <= 0 || !photoPx) return 1;
  for (int r = 0; r < h; r++) memcpy(photoPx + (d->y + r) * ECRAN + d->x, d->pPixels + r * d->iWidth, w * 2);
  return 1;
}
static void tachePhotos(void *) {
  JPEGDEC &jpeg = *new JPEGDEC();   // 18 Ko : dans la PSRAM, pas dans la mémoire interne
  DemandePhoto *dp;
  while (true) {
    if (xQueueReceive(filePhotos, &dp, portMAX_DELAY) != pdTRUE) continue;
    Tampon t;
    int code = dp->plan ? relais("plan", "GET", nullptr, nullptr, 0, t, 25000, "&id=" + dp->id + "&z=" + String(dp->zoom))
                        : relais("vignette", "GET", nullptr, nullptr, 0, t, 20000, "&t=g&id=" + dp->id);
    if (code == 200 && t.n > 100 && jpeg.openRAM(t.d, t.n, dessinPhoto)) {
      photoPx = (uint16_t *)heap_caps_malloc(ECRAN * ECRAN * 2, MALLOC_CAP_SPIRAM);
      if (photoPx) {
        memset(photoPx, 0, ECRAN * ECRAN * 2);
        jpeg.setPixelType(RGB565_LITTLE_ENDIAN);
        jpeg.decode(0, 0, 0);
        ui::photo(photoPx, dp->legende, dp->plan, dp->centre);
        photoPx = nullptr;
      }
      jpeg.close();
    } else ui::sousTitre(dp->plan ? "Je n'arrive pas à charger la carte." : "Je n'arrive pas à charger cette photo.", 2500);
    delete dp;
  }
}

// ------------------------------------------------------------------ rappels de l'agenda (« rappelle-moi demain à 8 h… »)
struct Rappel { String id, texte; time_t quand; };
struct Alarme { String id, nom; int h = 0, m = 0; uint8_t jours = 0; };   // jours : bit 0 = dimanche … bit 6 = samedi ; 0 = une seule fois
static std::vector<Alarme> alarmes;
static volatile bool rafraichirAgenda = false;
static void chargerAlarmes(const String &json) {
  JsonDocument d;
  if (deserializeJson(d, json)) return;
  std::vector<Alarme> l;
  for (JsonObject a : d.as<JsonArray>()) {
    String hm = a["heure"] | "";
    if (hm.length() < 4) continue;
    uint8_t j = 0;
    for (JsonVariant v : a["jours"].as<JsonArray>()) j |= 1 << (v.as<int>() % 7);
    l.push_back({a["id"] | "", a["nom"] | "Réveil", hm.substring(0, 2).toInt(), hm.substring(3, 5).toInt(), j});
  }
  alarmes = l;
}
static std::vector<Rappel> rappels;
static SemaphoreHandle_t verrouRappels;
static String alarmesASauver;   // protégé par verrouRappels
static QueueHandle_t fileRappelsFaits;
static time_t lireDate(const char *s) {  // AAAA-MM-JJTHH:MM:SS, heure de Paris
  struct tm tm = {};
  if (!s || sscanf(s, "%d-%d-%dT%d:%d", &tm.tm_year, &tm.tm_mon, &tm.tm_mday, &tm.tm_hour, &tm.tm_min) != 5) return 0;
  tm.tm_year -= 1900; tm.tm_mon -= 1; tm.tm_isdst = -1;
  return mktime(&tm);
}
static bool estLaNuit();
static bool nePasDeranger();
static void sauverPas(bool forcer);
// initiative : de temps en temps, il regarde s'il a quelque chose d'utile à te dire (rappel proche, pluie, tâche…)
static void peutEtreProposer() {
  static uint32_t dernierEssai = 0;
  static int jour = -1, nbAujourdhui = 0;
  uint32_t m = millis();
  if (dernierEssai && m - dernierEssai < 40 * 60000) return;
  time_t t = time(nullptr); struct tm tm; localtime_r(&t, &tm);
  if (tm.tm_year < 120 || tm.tm_hour < 8 || tm.tm_hour >= 21 || estLaNuit() || nePasDeranger() || cerveau::modeInvite || ecoleActif) return;
  if (tm.tm_yday != jour) { jour = tm.tm_yday; nbAujourdhui = 0; }
  if (nbAujourdhui >= 8 || ecranEteint || cerveau::occupe()) return;
  uint32_t calme = m - derniereActivite;
  if (calme < 2 * 60000 || calme > 3 * 3600000UL) return;   // quelqu'un est passé récemment, mais ne lui parle pas en ce moment
  dernierEssai = m;
  Tampon r;
  if (relais("proactif", "POST", "application/json", (const uint8_t *)"{}", 2, r, 40000) != 200) return;
  JsonDocument d;
  if (deserializeJson(d, r.d, r.n) || (d["rien"] | false)) return;
  String dire = d["dire"] | "", idee = d["idee"] | "", h = d["humeur"] | "neutre";
  if (!dire.length()) return;
  nbAujourdhui++;
  ui::modeVeille(false);
  (void)h; ui::humeur(H_NEUTRE, 0);   // il va parler : yeux normaux
  audio::bip(988, 70, 0.1f);
  audio::bip(1319, 90, 0.1f);
  if (idee.length()) {
    Carte *c = new Carte();
    c->type = "idees"; c->locale = true;
    Bloc ch; ch.k = B_CHOIX; ch.items.push_back(idee); ch.items.push_back("Non merci");
    Bloc t; t.k = B_TEXTE; t.t = dire;
    c->pages.push_back({t, ch});
    ui::montrerCarte(c);
  }
  cerveau::dire(dire);
}

static void tacheRappels(void *) {
  uint32_t dernier = 0;
  while (true) {
    if (reseau::connecte() && R.serveur.length() && R.code.length()) peutEtreProposer();
    String *fait;
    if (xQueueReceive(fileRappelsFaits, &fait, pdMS_TO_TICKS(1000)) == pdTRUE) {
      Tampon t;
      if (fait->startsWith("{")) {   // envoi déjà prêt : {"action":..., ...}
        JsonDocument d;
        if (!deserializeJson(d, *fait)) {
          String action = d["action"] | "";
          int code = relais(action.c_str(), "POST", "application/json", (const uint8_t *)fait->c_str(), fait->length(), t, 15000);
          if (action == "spotify_commande") {   // la réponse = ce qui joue maintenant
            JsonDocument r;
            if (code != 200 || deserializeJson(r, t.d, t.n)) ui::spotifyEtat("", "", false, "Pas de réponse du relais");
            else if (r["erreur"].is<const char *>()) ui::spotifyEtat("", "", false, r["erreur"] | "");
            else ui::spotifyEtat(r["titre"] | "", r["artiste"] | "", r["joue"] | false, String(r["appareil"] | "").length() ? String("sur ") + (r["appareil"] | "") : String(""), r["image"] | "");
          }
        }
      } else {
        bool alarme = fait->startsWith("A:");
        String corps = "{\"id\":\"" + (alarme ? fait->substring(2) : *fait) + "\"}";
        relais(alarme ? "alarme_faite" : "rappel_fait", "POST", "application/json", (const uint8_t *)corps.c_str(), corps.length(), t, 15000);
      }
      bool spotify = fait->indexOf("\"spotify_commande\"") >= 0;
      delete fait;
      if (!spotify) dernier = 0;   // une case cochée rafraîchit l'agenda ; la télécommande Spotify, non
    }
    // pochette Spotify : téléchargée ici, à côté (pas dans la boucle de l'écran)
    {
      static String pochChargee;
      String voulue = ui::spotifyImageVoulue();
      if (voulue.length() && voulue != pochChargee && reseau::connecte()) {
        pochChargee = voulue;
        int w = 0, h = 0;
        uint16_t *px = cerveau::imageRelais(voulue, "c", w, h);
        if (px) ui::spotifyPochette(voulue, px, w, h);
      }
    }
    if (rafraichirAgenda) { rafraichirAgenda = false; dernier = 0; }
    if (reseau::connecte() && R.serveur.length() && R.code.length() && (!dernier || millis() - dernier > 180000)) {
      dernier = millis();   // toutes les 3 min (moins de trafic Wi-Fi) ; tout de suite si l'agenda vient de changer
      Tampon t;
      if (relais("agenda", "GET", nullptr, nullptr, 0, t, 15000) == 200) {
        JsonDocument d;
        if (!deserializeJson(d, t.d, t.n)) {
          std::vector<Rappel> l;
          for (JsonObject r : d["rappels"].as<JsonArray>()) l.push_back({r["id"] | "", r["texte"] | "Rappel", lireDate(r["quand"] | "")});
          String js;
          serializeJson(d["alarmes"], js);
          xSemaphoreTake(verrouRappels, portMAX_DELAY);
          rappels = l;
          chargerAlarmes(js);
          xSemaphoreGive(verrouRappels);
          static String dernierJs;
          if (js != dernierJs) {  // gardées en mémoire : les alarmes sonnent même sans Wi-Fi
            dernierJs = js;
            xSemaphoreTake(verrouRappels, portMAX_DELAY); alarmesASauver = js; xSemaphoreGive(verrouRappels);   // écrit par la boucle principale (cette tâche n'a pas le droit d'écrire en flash)
          }
        }
      }
    }
  }
}

// ------------------------------------------------------------------ météo de l'écran de veille (Open-Meteo, sans clé, sans serveur)
static String encoderURL(const String &s) {
  String o;
  const char *h = "0123456789ABCDEF";
  for (unsigned i = 0; i < s.length(); i++) {
    uint8_t c = s[i];
    if (isalnum(c) || c == '-' || c == '_' || c == '.') o += (char)c;
    else { o += '%'; o += h[c >> 4]; o += h[c & 15]; }
  }
  return o;
}
static void tacheMeteo(void *) {
  String villeConnue;
  float lat = 0, lon = 0;
  String nomVille;
  while (true) {
    if (reseau::connecte() && R.ville.length()) {
      if (villeConnue != R.ville) {
        Tampon t;
        if (requete("https://geocoding-api.open-meteo.com/v1/search?count=1&language=fr&name=" + encoderURL(R.ville), "GET", nullptr, nullptr, 0, t, 15000, false) == 200) {
          JsonDocument d;
          if (!deserializeJson(d, t.d, t.n) && d["results"][0]["latitude"].is<float>()) {
            lat = d["results"][0]["latitude"]; lon = d["results"][0]["longitude"];
            nomVille = d["results"][0]["name"] | R.ville;
            villeConnue = R.ville;
          }
        }
      }
      if (villeConnue.length()) {
        Tampon t;
        String url = "https://api.open-meteo.com/v1/forecast?latitude=" + String(lat, 3) + "&longitude=" + String(lon, 3) + "&current=temperature_2m,weather_code&timezone=auto";
        if (requete(url, "GET", nullptr, nullptr, 0, t, 15000, false) == 200) {
          JsonDocument d;
          if (!deserializeJson(d, t.d, t.n) && !d["current"]["temperature_2m"].isNull())
            ui::meteo(d["current"]["weather_code"] | 0, String((int)lroundf(d["current"]["temperature_2m"].as<float>())) + "°", nomVille);
        }
        vTaskDelay(pdMS_TO_TICKS(20 * 60000));
        continue;
      }
    }
    vTaskDelay(pdMS_TO_TICKS(30000));
  }
}

// ------------------------------------------------------------------ cartes fabriquées par le boîtier
static Bloc bloc(TypeBloc k, const String &t, const String &l = "", const String &v = "") {
  Bloc b; b.k = k; b.t = t; b.l = l; b.v = v; return b;
}
static String adressePage() {
  if (reseau::connecte()) return "http://" + reseau::ip();
  if (reseau::enConfiguration()) return "http://192.168.4.1";
  return "";
}

static void carteAppareil() {
  Carte *c = new Carte();
  c->type = "appareil"; c->locale = true;
  std::vector<Bloc> p;
  p.push_back(bloc(B_SOUS, "Mes infos"));
  p.push_back(bloc(B_TITRE, R.nom));
  p.push_back(bloc(B_LIGNE, "", "Wi-Fi", reseau::connecte() ? reseau::nomReseau() : (reseau::enConfiguration() ? "installation" : "déconnecté")));
  if (reseau::connecte()) p.push_back(bloc(B_LIGNE, "", "Adresse", reseau::ip()));
  p.push_back(bloc(B_LIGNE, "", "Code", R.pin));
  if (batterie >= 0) p.push_back(bloc(B_LIGNE, "", "Batterie", String(batterie) + " %" + (enCharge ? " (charge)" : "")));
  p.push_back(bloc(B_LIGNE, "", "Cerveau", R.serveur.length() && R.code.length() ? "branché" : "pas réglé"));
  p.push_back(bloc(B_LIGNE, "", "Version", NEXXUS_VERSION " · " __DATE__ " " __TIME__));
  p.push_back(bloc(B_LIGNE, "", "Démarrages", String(nbDemarrages) + (nbPlantages ? " · " + String(nbPlantages) + " imprévus (code " + String(dernierPlantage) + ")" : String(" · aucun imprévu"))));   // date de fabrication : on voit tout de suite si la mise à jour est passée
  c->pages.push_back(p);
  String url = adressePage();
  if (url.length()) {
    std::vector<Bloc> p2;
    p2.push_back(bloc(B_SOUS, "Page de réglages"));
    p2.push_back(bloc(B_QR, url + "/"));
    p2.push_back(bloc(B_TEXTE, reseau::connecte() ? "komi.local ou " + reseau::ip() : url));
    p2.push_back(bloc(B_PETIT, "Identifiant : komi   Code : " + R.pin));
    c->pages.push_back(p2);
  }
  ui::montrerCarte(c);
}

static void carteHeure() {
  Carte *c = new Carte();
  c->type = "heure"; c->locale = true;
  c->pages.push_back({bloc(B_TITRE, "Heure")});
  ui::montrerCarte(c);
}

// sens du toucher : bit 4 = axes échangés (écran tourné d'un quart), bit 1 = gauche/droite inversé, bit 2 = haut/bas inversé
static void transformerToucher(int16_t &x, int16_t &y, int sens) {
  if (sens & 4) std::swap(x, y);
  if (sens & 1) x = ECRAN - 1 - x;
  if (sens & 2) y = ECRAN - 1 - y;
}
static int16_t calX[3], calY[3];
// ------------------------------------------------------------------ toucher lu à part, souvent : aucun toucher court n'est raté, même quand l'image est lente
static portMUX_TYPE muxTactile = portMUX_INITIALIZER_UNLOCKED;
static volatile bool tPresse = false, tVu = false, tManque = false;
static volatile int16_t tX = 0, tY = 0, tManqueX = 0, tManqueY = 0, tDebX = 0, tDebY = 0, tManqueDebX = 0, tManqueDebY = 0;
static void tacheTactile(void *) {
  uint32_t dernierContact = 0;
  while (true) {
    int16_t x[2] = {0, 0}, y[2] = {0, 0};
    bool p = tactile.getPoint(x, y, 1) > 0;
    if (p && (x[0] < -20 || y[0] < -20 || x[0] > ECRAN + 20 || y[0] > ECRAN + 20)) p = false;   // parasite sur le bus
    portENTER_CRITICAL(&muxTactile);
    if (p) {
      tX = constrain(x[0], 0, ECRAN - 1); tY = constrain(y[0], 0, ECRAN - 1);
      if (!tPresse) { tPresse = true; tVu = false; tDebX = tX; tDebY = tY; }
      dernierContact = millis();
    } else if (tPresse && millis() - dernierContact > 90) {   // la puce « perd » parfois le doigt quelques lectures pendant un glissé : il faut 90 ms sans contact pour lâcher
      tPresse = false;
      if (!tVu) { tManque = true; tManqueX = tX; tManqueY = tY; tManqueDebX = tDebX; tManqueDebY = tDebY; }
    }
    portEXIT_CRITICAL(&muxTactile);
    vTaskDelay(pdMS_TO_TICKS(8));
  }
}
// cherche, parmi les 8 sens possibles, celui qui met les 3 touchers le plus près des 3 points
static void finirCalibrage() {
  int meilleur = R.sensToucher; long erreurMin = -1;
  for (int sens = 0; sens < 8; sens++) {
    long e = 0;
    for (int i = 0; i < 3; i++) {
      int16_t x = calX[i], y = calY[i]; transformerToucher(x, y, sens);
      int cx, cy; ui::calibrageCible(i, cx, cy);
      e += (long)(x - cx) * (x - cx) + (long)(y - cy) * (y - cy);
    }
    if (erreurMin < 0 || e < erreurMin) { erreurMin = e; meilleur = sens; }
  }
  float ecart = sqrtf(erreurMin / 3.f);
  bool change = meilleur != R.sensToucher;
  R.sensToucher = meilleur; sauverReglages();
  String t = ecart > 90 ? "Hmm, les points étaient loin. Je garde le meilleur réglage, tu peux recommencer."
           : change ? "C'est réglé ! Le toucher suit maintenant ton doigt." : "Tout était déjà bien réglé !";
  ui::calibrageResultat(t + " Touche pour fermer.");
  ui::humeur(H_CONTENT, 2000);
}
static bool installationWifi() { return reseau::enConfiguration() && !reseau::connecte(); }
static void carteConfig() {
  Carte *c = new Carte();
  c->type = "config"; c->locale = true;
  std::vector<Bloc> p;
  String mdp = reseau::mdpAP();
  if (mdp.length()) {
    String lisible = mdp.length() == 8 ? mdp.substring(0, 4) + " " + mdp.substring(4) : mdp;   // affiché en deux groupes, à taper sans l'espace
    p.push_back(bloc(B_LIGNE, "", "Mot de passe", lisible));
    p.push_back(bloc(B_QR, "WIFI:T:WPA;S:" + reseau::nomAP() + ";P:" + mdp + ";;"));
  } else {   // tout premier réglage : Wi-Fi sans mot de passe
    p.push_back(bloc(B_LIGNE, "", "Mot de passe", "aucun"));
    p.push_back(bloc(B_QR, "WIFI:T:nopass;S:" + reseau::nomAP() + ";;"));
  }
  p.push_back(bloc(B_LIGNE, "", "Wi-Fi", reseau::nomAP()));
  p.push_back(bloc(B_TITRE, "Connecte ton téléphone"));
  p.push_back(bloc(B_TEXTE, mdp.length() ? "Scanne le code avec l'appareil photo, ou choisis " + reseau::nomAP() + " dans le Wi-Fi du téléphone et tape le mot de passe (sans l'espace)."
                                         : "Scanne le code avec l'appareil photo, ou choisis " + reseau::nomAP() + " dans le Wi-Fi du téléphone : il n'y a pas de mot de passe."));
  p.push_back(bloc(B_TEXTE, "La page de réglages s'ouvre toute seule. Sinon, va sur 192.168.4.1 et ajoute ton Wi-Fi."));
  p.push_back(bloc(B_TEXTE, "Ça ne marche pas ? Branche-moi à un ordinateur et ouvre la page « configurer-komi » dans Chrome : tout se règle par le câble."));
  c->pages.push_back(p);
  ui::montrerCarte(c);
}

void montrerCode() {
  Carte *c = new Carte();
  c->type = "code"; c->locale = true;
  c->pages.push_back({bloc(B_SOUS, "Code du boîtier"), bloc(B_TITRE, R.pin), bloc(B_TEXTE, "Pour la page de réglages (identifiant : komi).")});
  ui::montrerCarte(c);
  derniereActivite = millis();
}

static void carteMinuteurFini(const String &nom) {
  Carte *c = new Carte();
  c->type = "minuteur"; c->locale = true;
  c->pages.push_back({bloc(B_SOUS, "Minuteur"), bloc(B_TITRE, nom + " : c'est l'heure !"), bloc(B_PETIT, "Touche l'écran pour arrêter")});
  ui::montrerCarte(c);
}

// ------------------------------------------------------------------ réveil
static uint32_t repeterReveilA = 0;
static String reveilNom;
static void sonnerReveil(const String &nom) {
  if (ecoleActif) return;   // mode école : pas de sonnerie
  allumerEcran();
  reveilActif = true;
  reveilNom = nom;
  audio::radioStop();
  ui::aube(true);
  ui::humeur(H_NEUTRE, 0);
  time_t t = time(nullptr); struct tm tm; localtime_r(&t, &tm);
  char h[8]; snprintf(h, sizeof h, "%02d:%02d", tm.tm_hour, tm.tm_min);
  Carte *c = new Carte();
  c->type = "reveil"; c->locale = true;
  Bloc stop = bloc(B_BOUTON, "Je suis réveillé !"); stop.id = "stop_reveil";
  Bloc encore = bloc(B_BOUTON, "Encore 5 minutes"); encore.id = "encore_reveil";
  c->pages.push_back({bloc(B_SOUS, nom), bloc(B_TITRE, h), stop, encore});
  ui::montrerCarte(c);
  sonnerie = true;
  sonnerieDebut = millis();
}
static void finReveil(bool encore) {
  sonnerie = false;
  reveilActif = false;
  ui::aube(false);
  ui::fermerCarte();
  if (encore) { repeterReveilA = millis() + 5 * 60000; ui::sousTitre("D'accord, encore 5 minutes...", 3000); ui::humeur(H_DORT, 0); return; }
  repeterReveilA = 0;
  ui::humeur(H_CONTENT, 5000);
  if (R.serveur.length() && R.code.length()) cerveau::question("C'est l'heure du réveil, je viens de me lever. Fais-moi le briefing du matin.");
  else ui::sousTitre("Bonjour ! Bonne journée !", 4000);
}

static void carteRadio(const String &nom) {
  Carte *c = new Carte();
  c->type = "radio"; c->locale = true;
  Bloc stop = bloc(B_BOUTON, "Arrêter la radio"); stop.id = "stop_radio";
  c->pages.push_back({bloc(B_SOUS, "Radio en direct"), bloc(B_TITRE, nom), bloc(B_PETIT, "Touche mon petit visage pour me parler"), stop});
  ui::montrerCarte(c);
}

// ------------------------------------------------------------------ applis avec leur propre écran (sans attendre le cerveau)
static void carteMinuteurChoix() {
  Carte *c = new Carte();
  c->type = "minuteur_choix"; c->locale = true;
  std::vector<Bloc> p = {bloc(B_SOUS, "Minuteur"), bloc(B_TITRE, "Combien de temps ?")};
  static const int MIN[] = {1, 3, 5, 10, 15, 20, 30, 45, 60};
  for (int m : MIN) { Bloc b = bloc(B_BOUTON, String(m) + (m == 1 ? " minute" : " minutes")); b.id = "minu:" + String(m * 60); p.push_back(b); }
  p.push_back(bloc(B_PETIT, "Ou dis « Komi, un minuteur de 7 minutes pour les pâtes »."));
  c->pages.push_back(p);
  ui::montrerCarte(c);
}
static void carteReveils() {
  Carte *c = new Carte();
  c->type = "reveils"; c->locale = true;
  std::vector<Bloc> p = {bloc(B_SOUS, "Réveils")};
  static const char *J[] = {"dim", "lun", "mar", "mer", "jeu", "ven", "sam"};
  if (alarmes.empty()) p.push_back(bloc(B_TITRE, "Aucun réveil"));
  for (auto &a : alarmes) {
    char h[8]; snprintf(h, sizeof h, "%02d:%02d", a.h, a.m);
    String jours;
    if (!a.jours) jours = "une fois";
    else if (a.jours == 0x7F) jours = "tous les jours";
    else if (a.jours == 0x3E) jours = "en semaine";
    else for (int j = 0; j < 7; j++) if (a.jours & (1 << j)) jours += String(jours.length() ? " " : "") + J[j];
    p.push_back(bloc(B_LIGNE, a.nom.length() ? a.nom : String("Réveil"), h + String(" · ") + jours));
  }
  p.push_back(bloc(B_PETIT, "Pour en ajouter : « Komi, réveille-moi à 7 h en semaine »."));
  c->pages.push_back(p);
  ui::montrerCarte(c);
}
static void carteDes(int n) {   // n = 0 : juste l'écran ; 1 ou 2 : lance les dés
  Carte *c = new Carte();
  c->type = "des"; c->locale = true;
  std::vector<Bloc> p = {bloc(B_SOUS, "Dés")};
  if (n <= 0) p.push_back(bloc(B_TITRE, "Lance les dés !"));
  else {
    int a = 1 + esp_random() % 6, b = 1 + esp_random() % 6;
    p.push_back(bloc(B_TITRE, n == 1 ? String(a) : String(a) + " + " + String(b) + " = " + String(a + b)));
  }
  Bloc un = bloc(B_BOUTON, "Lancer 1 dé"); un.id = "des:1";
  Bloc deux = bloc(B_BOUTON, "Lancer 2 dés"); deux.id = "des:2";
  p.push_back(un); p.push_back(deux);
  c->pages.push_back(p);
  ui::montrerCarte(c);
}

static void carteOutil(const char *type) {
  Carte *c = new Carte();
  c->type = type; c->locale = true;
  c->pages.push_back({bloc(B_TITRE, type)});
  ui::montrerCarte(c);
}

void appliquerReglages();
static volatile int reglageVoulu[2] = {-1, -1};   // volume (0..100), luminosité (10..255) demandés à la voix
// ------------------------------------------------------------------ personnalités (double-clic sur BOOT, ou page de réglages)
struct Perso { const char *id, *nom, *phrase; uint32_t couleur; };
static const Perso PERSOS[] = {
  {"pote", "Le pote", "Salut ! Je redeviens moi-même, ton pote.", 0x35E0FF},
  {"majordome", "Le majordome", "À votre service, Monsieur.", 0xF1F5F9},
  {"sarcastique", "Le sarcastique", "Oh, génial. Encore un changement de personnalité.", 0xA78BFA},
  {"prof", "Le prof", "Bien, on reprend la leçon. Qui a une question ?", 0x4ADE80},
  {"coach", "Le coach sportif", "Allez, on se bouge ! Dix pompes et on en parle !", 0xFFA94D},
  {"zen", "Le zen", "Respire. Tout va bien. Je suis là.", 0x8EC5FF},
  {"pirate", "Le pirate", "Mille sabords, moussaillon ! On lève l'ancre !", 0xFFD43B},
};
static void appliquerTheme() {}
static void personnaliteSuivante() {
  int n = sizeof(PERSOS) / sizeof(PERSOS[0]), i = 0;
  for (int k = 0; k < n; k++) if (R.style == PERSOS[k].id) i = k;
  const Perso &p = PERSOS[(i + 1) % n];
  R.style = p.id;
  R.couleur = p.couleur;
  sauverReglages();
  appliquerReglages();
  Carte *c = new Carte();
  c->type = "perso"; c->locale = true;
  c->pages.push_back({bloc(B_SOUS, "Personnalité"), bloc(B_TITRE, p.nom), bloc(B_PETIT, "double-clic sur BOOT pour la suivante")});
  ui::montrerCarte(c);
  ui::humeur(H_SURPRIS, 1500);
  if (R.serveur.length() && R.code.length()) cerveau::dire(p.phrase);
  else ui::sousTitre(p.phrase, 3000);
}

// envois au serveur sans bloquer l'écran (tâche cochée, carte de révision) : passent par la tâche des rappels
static void envoyer(JsonDocument &d) {
  if (!fileRappelsFaits) return;
  String *corps = new String();
  serializeJson(d, *corps);
  if (xQueueSend(fileRappelsFaits, &corps, 0) != pdTRUE) delete corps;
}
static void carteJeu(const char *type) {
  Carte *c = new Carte();
  c->type = type; c->locale = true;
  c->pages.push_back({bloc(B_TITRE, type)});
  ui::montrerCarte(c);
}
// tutoriel des gestes (au tout premier démarrage, et depuis l'appli « Aide ») : l'écran montre chaque geste et attend qu'on le fasse
static void carteTuto() {
  Carte *c = new Carte();
  c->type = "gestes"; c->locale = true;
  c->pages.push_back({bloc(B_TITRE, "Salut, je suis " + R.nom + " !"),
                      bloc(B_TEXTE, "Mes réglages : komi.local sur le même Wi-Fi, identifiant komi, code " + R.pin + ".")});
  ui::montrerCarte(c);
  ui::humeur(H_CONTENT, 2000);
}
// après une mise à jour : ce qui a changé (une seule fois)
static const char *NOUVEAUTES[] = {
  "Chaque appli a son écran",
  "« Plus fort », « baisse la luminosité »",
  "Prochain métro à ta station",
  "Vraie conversation, sans redire « Komi »",
  "Il te laisse le temps de parler",
  "Mains libres : dis « Komi… »",
  "Voix plus fluide",
  "Les deux boutons ensemble : j'annule",
  "Haut-parleur toujours prêt",
  "Réponses plus rapides",
  "Plus de « mémoire pleine »",
  "Navigation plus fluide",
};
static void carteNouveautes() {
  Carte *c = new Carte();
  c->type = "fiche"; c->locale = true;
  std::vector<Bloc> p = {bloc(B_SOUS, "Mise à jour · " NEXXUS_VERSION), bloc(B_TITRE, "Quoi de neuf ?")};
  for (auto n : NOUVEAUTES) p.push_back(bloc(B_PUCE, n));
  c->pages.push_back(p);
  ui::montrerCarte(c);
}
static bool versionNouvelle() {   // vrai une seule fois après chaque nouveau firmware
  static const char *ID = __DATE__ " " __TIME__;
  Preferences pr; pr.begin("version", false);
  String avant = pr.getString("id", "");
  bool neuf = avant != ID;
  if (neuf) pr.putString("id", ID);
  pr.end();
  return neuf && avant.length();   // pas au tout premier démarrage (c'est le tutoriel qui passe)
}
static void carteLocale(const String &quoi) {
  if (quoi.startsWith("tables")) { ui::tables(quoi.indexOf(':') > 0 ? quoi.substring(quoi.indexOf(':') + 1).toInt() : 0); carteJeu("tables"); }
  else if (quoi == "heure") carteHeure();
  else if (quoi == "apps") { ui::fermerCarte(); ui::applis(true); }
  else if (quoi == "calcul") carteJeu("calcul");
  else if (quoi.startsWith("metronome:")) {   // « un métronome à 100 » : réglé et lancé
    audio::radioStop(); carteJeu("metronome");
    ui::metroBpm = constrain(quoi.substring(10).toInt(), 30, 240); ui::metroNum = 0; ui::metroBattue = 0; ui::metroMarche = true;
  }
  else if (quoi == "chrono:go") { carteOutil("chrono"); ui::chronoLancer(); }
  else if (quoi == "metronome" || quoi == "accordeur" || quoi == "piece") { audio::radioStop(); carteJeu(quoi == "metronome" ? "metronome" : quoi == "accordeur" ? "accordeur" : "piece"); }
  else if (quoi == "roue") carteJeu("roue");
  else if (quoi == "minuteur") carteMinuteurChoix();
  else if (quoi == "reveils") carteReveils();
  else if (quoi == "des") carteDes(0);
  else if (quoi == "radar") { audio::radioStop(); carteJeu("radar"); }
  else if (quoi == "snake") carteJeu("snake");
  else if (quoi == "pomodoro:stop") { ui::pomoMarche = false; if (ui::carteEst("pomodoro")) ui::fermerCarte(); }
  else if (quoi.startsWith("pomodoro")) {   // « pomodoro:25:5 » lancé à la voix, ou l'appli de la grille
    carteJeu("pomodoro");
    int a = quoi.indexOf(':'), b = a > 0 ? quoi.indexOf(':', a + 1) : -1;
    if (a > 0) ui::pomodoro(quoi.substring(a + 1, b > 0 ? b : quoi.length()).toInt(), b > 0 ? quoi.substring(b + 1).toInt() : 5);
  }
  else if (quoi == "roue:go") { carteJeu("roue"); ui::roue({"Oui", "Non", "Peut-être", "Demain"}, -1); }
  else if (quoi == "spotify") {   // télécommande : on demande tout de suite ce qui joue
    if (!ui::carteOuverte() || !ui::carteEst("spotify")) carteJeu("spotify");
    JsonDocument d; d["action"] = "spotify_commande"; d["c"] = "etat"; envoyer(d);
  }
  else if (quoi == "tuto" || quoi == "aide") carteTuto();
  else if (quoi == "calibrage") carteOutil("calibrage");
  else if (quoi == "nouveautes") carteNouveautes();
  else if (quoi == "cadran") {   // cadran suivant, montré tout de suite en aperçu
    R.cadran = (R.cadran + 1) % 3; sauverReglages(); ui::cadran(R.cadran);
    static const char *noms[] = {"Cadran numérique", "Cadran à aiguilles", "Cadran géant"};
    ui::fermerCarte(); ui::modeVeille(true); veilleForcee = true;
    ui::sousTitre(String(noms[R.cadran]) + " · touche pour revenir", 3000);
  }
  else if (quoi == "pas") { sauverPas(false); carteJeu("pas"); }
  else if (quoi == "bruit" || quoi == "niveau" || quoi == "reflexes") carteJeu(quoi == "bruit" ? "bruit" : quoi == "niveau" ? "niveau" : "reflexes");
  else if (quoi == "wifi_invite") {   // QR code fait ici : le mot de passe ne quitte jamais le boîtier
    Carte *c = new Carte();
    c->type = "code"; c->locale = true;
    if (!R.wifiInviteNom.length()) c->pages.push_back({bloc(B_SOUS, "Wi-Fi des invités"), bloc(B_TITRE, "Pas encore réglé"), bloc(B_TEXTE, "Ajoute le nom et le mot de passe sur ma page de réglages (komi.local).")});
    else {
      String mdp = R.wifiInviteMdp, echappe;
      for (char ch : mdp) { if (ch == '\\' || ch == ';' || ch == ',' || ch == ':' || ch == '"') echappe += '\\'; echappe += ch; }
      c->pages.push_back({bloc(B_QR, "WIFI:T:" + String(mdp.length() ? "WPA" : "nopass") + ";S:" + R.wifiInviteNom + ";P:" + echappe + ";;"), bloc(B_TITRE, R.wifiInviteNom), bloc(B_PETIT, "Scanne avec l'appareil photo pour te connecter")});
    }
    ui::montrerCarte(c);
  }
  else if (quoi == "lampe" || quoi == "chrono" || quoi == "respiration" || quoi == "test" || quoi == "dessin") carteOutil(quoi.c_str());
  else carteAppareil();
}

// ------------------------------------------------------------------ réglages appliqués
static void appliquerTheme();
void appliquerReglages() {
  ui::cadran(R.cadran);
  appliquerTheme();
  ui::couleurYeux(couleur565(R.couleur));
  ui::objectifPas = R.objectifPas;
  ui::cadran(R.cadran);
  ui::formeYeux(R.forme);
  audio::volume(R.volume);
  audio::gainMicro(R.micro);
  // la luminosité suit toute seule le nouveau réglage (transition douce dans la boucle), sans repasser par le noir
}

// ------------------------------------------------------------------ test du serveur (demandé par configurer-komi.html)
// Vrai essai : le boîtier appelle le relais avec son code, comme pour une question. Résultat lu dans « etat ».
static String testServeur;            // résultat (écrit seulement par la tâche du test, lu quand elle a fini)
static bool testServeurLance = false;
static volatile bool testServeurEnCours = false;
static SemaphoreHandle_t semTestServeur = nullptr;
static void unTestServeur() {
  String r;
  if (!reseau::connecte()) r = "✗ Pas de Wi-Fi : règle d'abord ta box (étape 2).";
  else if (!R.serveur.length() || !R.code.length()) r = "✗ Adresse du serveur ou code appareil manquant.";
  else {
    Tampon t;
    int code = relais("agenda", "GET", nullptr, nullptr, 0, t, 20000);
    JsonDocument d;
    String detail;
    if (t.n && !deserializeJson(d, t.d, t.n)) detail = d["erreur"] | "";
    if (code == 200) r = "✓ Le serveur répond et accepte le code. Touche le visage et pose une question !";
    else if (code == 401) r = "✗ Code refusé : " + (detail.length() ? detail : String("le code du boîtier n'est pas le même que CODE_APPAREIL sur Vercel.")) +
                            " (Sur Vercel, après avoir changé CODE_APPAREIL, il faut redéployer.)";
    else if (code == 0) r = "✗ Serveur injoignable : " + erreurReseau + ".";
    else if (code == 404) r = "✗ Adresse introuvable (404) : vérifie " + R.serveur;
    else r = "✗ Le serveur a répondu " + String(code) + (detail.length() ? " : " + detail : String("."));
  }
  testServeur = r;
  Serial.println("[test serveur] " + r);
}
static void tacheTestServeur(void *) {   // reste en attente : relancée à chaque demande (pas de fuite de mémoire)
  while (true) {
    xSemaphoreTake(semTestServeur, portMAX_DELAY);
    unTestServeur();
    testServeurEnCours = false;
  }
}
static String lancerTestServeur() {
  if (testServeurEnCours) return "Test déjà en cours.";
  if (!semTestServeur) {
    semTestServeur = xSemaphoreCreateBinary();
    if (!semTestServeur || !tachePsram(tacheTestServeur, "testsrv", 8192, nullptr, 1, 0)) { semTestServeur = nullptr; return "✗ Impossible de lancer le test."; }
  }
  testServeurLance = true;
  testServeurEnCours = true;
  xSemaphoreGive(semTestServeur);
  return "Test du serveur lancé.";
}

String etatAppareil() {
  JsonDocument d;
  d["wifi"] = reseau::connecte() ? reseau::nomReseau() : (reseau::enConfiguration() ? "installation (" + reseau::nomAP() + ")" : "déconnecté");
  d["ip"] = reseau::ip();
  d["connecte"] = reseau::connecte();   // vraiment connecté à la box (l'adresse 192.168.4.1 est celle du Wi-Fi de réglage)
  if (reseau::raisonRefus()) d["wifi_raison"] = reseau::raisonRefus();
  d["batterie"] = batterie >= 0 ? String(batterie) + " %" + (enCharge ? " ⚡" : "") : String("—");
  d["cerveau"] = R.serveur.length() && R.code.length() ? cerveau::dernierEtat() : String("pas réglé");
  d["version"] = NEXXUS_VERSION " (" __DATE__ " " __TIME__ ")";
  d["demarrages"] = nbDemarrages; d["imprevus"] = nbPlantages; d["dernier_imprevu"] = dernierPlantage;
  if (detailPlantage.length()) d["plantage"] = detailPlantage;
  d["ram_interne"] = memoireInterne();     // mémoire interne libre (Wi-Fi, connexions sécurisées, écran)
  d["ram_bloc"] = blocInterne();           // plus gros morceau d'un seul tenant
  d["ram_min"] = (uint32_t)heap_caps_get_minimum_free_size(MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT);
  d["sauvegarde"] = derniereSauvegardeOk;
  d["config"] = reseau::enConfiguration();
  d["serveur"] = R.serveur; d["code_regle"] = R.code.length() > 0;
  if (testServeurLance) d["test_serveur"] = testServeurEnCours ? String("en cours") : testServeur;
  if (reseau::erreurWifi().length()) d["wifi_erreur"] = reseau::erreurWifi();
  d["redemarrage"] = (int)esp_reset_reason();
  String s;
  serializeJson(d, s);
  return s;
}

static Humeur humeurNom(String h) {
  h.toLowerCase();
  if (h.startsWith("cont")) return H_CONTENT;
  if (h.startsWith("tri")) return H_TRISTE;
  if (h.startsWith("f")) return H_FACHE;
  if (h.startsWith("sur")) return H_SURPRIS;
  if (h.startsWith("cli")) return H_CLIN;
  if (h.startsWith("per")) return H_PERDU;
  if (h.startsWith("dor") || h.startsWith("dodo")) return H_DORT;
  if (h.startsWith("am") || h.startsWith("coeur")) return H_AMOUR;
  return H_NEUTRE;
}

// Commandes texte : page web, Bluetooth et port série
String executerCommande(const String &brute) {
  String c = brute;
  c.trim();
  String bas = c;
  bas.toLowerCase();
  derniereActivite = millis();
  auto apres = [&](int n) { String s = c.substring(n); s.trim(); return s; };
  if (!c.length()) return "Rien reçu.";
  if (bas.startsWith("? ")) { cerveau::question(apres(2)); return "Question envoyée."; }
  if (bas.startsWith("question ")) { cerveau::question(apres(9)); return "Question envoyée."; }
  if (bas.startsWith("dis ")) { cerveau::dire(apres(4)); return "Je le dis."; }
  if (bas.startsWith("humeur ")) {
    Humeur h = humeurNom(apres(7));
    ui::humeur(h, (h == H_NEUTRE || h == H_DORT) ? 0 : 8000);
    return "Humeur changée.";
  }
  if (bas.startsWith("volume ")) { R.volume = constrain(apres(7).toInt(), 0, 100); sauverReglages(); appliquerReglages(); return "Volume " + String(R.volume) + "."; }
  if (bas.startsWith("lumiere ") || bas.startsWith("lumière ")) {
    R.luminosite = constrain(c.substring(c.indexOf(' ') + 1).toInt(), 10, 255); sauverReglages(); appliquerReglages(); return "Luminosité réglée.";
  }
  if (bas.startsWith("carte ")) { carteLocale(apres(6)); return "Carte affichée."; }
  if (bas == "fermer") { ui::fermerCarte(); return "Fermé."; }
  if (bas == "test" || bas == "mode test") { carteOutil("test"); return "Mode test affiché sur l'écran."; }
  if (bas == "calibrer" || bas == "regler le toucher" || bas == "régler le toucher") { allumerEcran(); carteOutil("calibrage"); return "Touche les 3 points bleus sur l'écran."; }
  if (bas.startsWith("toucher ")) { R.sensToucher = constrain(apres(8).toInt(), 0, 7); sauverReglages(); return "Sens du toucher : " + String(R.sensToucher) + "."; }
  if (bas == "tais-toi" || bas == "stop" || bas == "silence") { cerveau::taire(); sonnerie = false; return "Chut."; }
  if (bas.startsWith("wifi ")) {
    String r = apres(5);
    int p = r.indexOf(';');
    String ssid = p >= 0 ? r.substring(0, p) : r, mdp = p >= 0 ? r.substring(p + 1) : "";
    ssid.trim();
    if (!ssid.length() || ssid.length() > 32) return "Nom de réseau invalide. Exemple : wifi MaBox;motdepasse";
    if (mdp.length() && mdp.length() < 8) return "Un mot de passe Wi-Fi fait au moins 8 caractères.";
    ajouterReseau(ssid, mdp);
    reseau::reconnecter();
    return "Réseau « " + ssid + " » ajouté" + String(derniereSauvegardeOk ? " et enregistré" : " (ATTENTION : pas enregistré dans la mémoire)") + ", je m'y connecte.";
  }
  if (bas.startsWith("oublie wifi ")) { oublierReseau(apres(12)); reseau::reconnecter(); return "Réseau oublié."; }
  if (bas.startsWith("serveur ")) {
    String u = apres(8); u.trim();
    if (!u.startsWith("http")) return "Adresse invalide : elle doit commencer par https://";
    R.serveur = u; sauverReglages();
    return derniereSauvegardeOk ? "Serveur réglé et enregistré." : "ATTENTION : serveur réglé mais PAS enregistré dans la mémoire.";
  }
  if (bas.startsWith("codeappareil ")) {
    String c = apres(13); c.trim();
    R.code = c; sauverReglages();
    return derniereSauvegardeOk ? "Code appareil réglé et enregistré." : "ATTENTION : code réglé mais PAS enregistré dans la mémoire.";
  }
  if (bas == "testserveur" || bas == "test serveur") return lancerTestServeur();
  if (bas == "mainslibres on" || bas == "mains libres on") { R.mainsLibres = true; sauverReglages(); return "Mains libres activé : dis « Komi… »."; }
  if (bas == "mainslibres off" || bas == "mains libres off") { R.mainsLibres = false; sauverReglages(); return "Mains libres coupé."; }
  if (bas == "son" || bas == "test son") { allumerEcran(); ui::sousTitre("Test du haut-parleur…", 1500); return "Volume " + String(R.volume) + ", " + audio::diagnostic(); }
  if (bas == "memoire" || bas == "mémoire")
    return "Mémoire interne libre " + String(memoireInterne()) + " o (plus gros bloc " + String(blocInterne()) + " o, minimum vu " +
           String((uint32_t)heap_caps_get_minimum_free_size(MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT)) + " o), PSRAM libre " + String(ESP.getFreePsram()) + " o.";
  if (bas == "etat" || bas == "état") return etatAppareil();
  if (bas == "scan") {
    int n = WiFi.scanNetworks(false, false);
    JsonDocument d; JsonArray a = d.to<JsonArray>();
    for (int i = 0; i < n && i < 25; i++) {
      if (!WiFi.SSID(i).length()) continue;
      JsonObject o = a.add<JsonObject>();
      o["ssid"] = WiFi.SSID(i); o["rssi"] = WiFi.RSSI(i); o["securise"] = WiFi.encryptionType(i) != WIFI_AUTH_OPEN; o["canal"] = WiFi.channel(i);
    }
    WiFi.scanDelete();
    String s; serializeJson(d, s); return s;
  }
  if (bas == "ip") return reseau::ip().length() ? reseau::ip() : "pas connecté";
  if (bas == "redemarre" || bas == "redémarre") { delay(300); ESP.restart(); }
  // sinon, c'est une question
  cerveau::question(c);
  return "Question envoyée.";
}

// ------------------------------------------------------------------ démarrage
// ------------------------------------------------------------------ mains libres : « Komi, … »
// Le boîtier écoute en continu (rien ne part tant que personne ne parle). Quand quelqu'un parle, un court extrait
// part au relais, qui dit si la phrase commence par « Komi » ; on ne garde rien. Pause pendant qu'il parle, écoute,
// joue de la musique, en mode école, en « ne pas déranger », et dans les applis qui utilisent le micro.
static volatile bool oreillePause = true;
static void tacheOreille(void *) {
  float sensibilite = 1.0f;          // monte après des faux départs (télé, discussion), redescend avec le temps
  int faux = 0, jour = -1, nbJour = 0;
  uint32_t dernierEnvoi = 0, dernierRelache = millis();
  while (true) {
    if (oreillePause || !R.mainsLibres || !reseau::connecte() || !R.serveur.length() || !R.code.length()) { vTaskDelay(pdMS_TO_TICKS(300)); continue; }
    if (millis() - dernierRelache > 10 * 60000) { dernierRelache = millis(); sensibilite = std::max(1.0f, sensibilite * 0.85f); }
    size_t n = 0;
    uint8_t *wav = audio::guetter(n, 3000, sensibilite, &oreillePause);
    if (!wav) continue;
    // garde-fous : pas plus d'un extrait toutes les 2 s, ni plus de 900 par jour (limites gratuites de Groq)
    time_t t = time(nullptr); struct tm tm; localtime_r(&t, &tm);
    if (tm.tm_yday != jour) { jour = tm.tm_yday; nbJour = 0; }
    if (oreillePause || (dernierEnvoi && millis() - dernierEnvoi < 2000) || nbJour >= 900) { free(wav); continue; }
    dernierEnvoi = millis(); nbJour++;
    Tampon r;
    int code = relaisRapide("eveil", "POST", "audio/wav", wav, n, r, 8000);
    free(wav);
    JsonDocument d;
    if (code != 200 || deserializeJson(d, r.d, r.n)) { vTaskDelay(pdMS_TO_TICKS(1500)); continue; }
    if (!(d["eveil"] | false)) {
      if (++faux >= 4) { faux = 0; sensibilite = std::min(2.6f, sensibilite * 1.25f); }   // on parle beaucoup autour : moins sensible
      continue;
    }
    faux = 0;
    if (oreillePause) continue;
    String reste = d["texte"] | "";
    reste.trim();
    derniereActivite = millis();
    sonnerie = false;
    if (reste.length() >= 3) cerveau::question(reste, true);   // « Komi, quelle heure est-il ? » : il répond, puis la conversation continue
    else cerveau::parler();                              // « Komi ! » : il t'écoute
    vTaskDelay(pdMS_TO_TICKS(1500));
  }
}
static bool appliMicro() {   // applis qui se servent du micro : l'oreille se tait
  String t = ui::typeCarte();
  return t == "accordeur" || t == "radar" || t == "bruit" || t == "test" || t == "blindtest" || t == "calibrage" || t == "metronome";
}

// les deux boutons du côté appuyés ensemble : on arrête tout ce qui était demandé (écoute, réponse, voix, radio, alarme)
static void annulerTout() {
  allumerEcran();
  cerveau::taire();
  audio::radioStop();
  sonnerie = false;
  ui::humeur(H_NEUTRE, 0);
  ui::sousTitre("Annulé.", 1800);
}
static void allumerEcran() {
  if (ecoleActif) return;
  if (ecranEteint) { doitAllumer = true; ecranEteint = false; }
  ui::modeVeille(false);
  veilleForcee = false;
  derniereActivite = millis();
  // (avant : luminositeActuelle = -1 à chaque toucher → l'écran retombait presque au noir puis remontait)
  if (lumEnvoyee == 0) luminositeActuelle = -1;   // seulement s'il était vraiment éteint : il se rallume en douceur
}

static bool estLaNuit() {
  if (!R.nuit) return false;
  time_t t = time(nullptr);
  struct tm tm;
  localtime_r(&t, &tm);
  if (tm.tm_year < 120) return false;
  int h = tm.tm_hour;
  return R.nuitDebut > R.nuitFin ? (h >= R.nuitDebut || h < R.nuitFin) : (h >= R.nuitDebut && h < R.nuitFin);
}

// mode invité (le cerveau cache tes infos privées) et pauses écran
static time_t inviteJusqua = 0;
static uint32_t pauseIntervalle = 0, prochainePause = 0, finPauses = 0;
static int numPause = 0;
// ne pas déranger : plage horaire des réglages, ou « ne me dérange pas pendant 2 heures »
static time_t nddJusqua = 0;
static bool nePasDeranger() {
  time_t t = time(nullptr);
  if (nddJusqua && t < nddJusqua) return true;
  if (!R.ndd || t < 1700000000) return false;
  struct tm tm; localtime_r(&t, &tm);
  int h = tm.tm_hour;
  return R.nddDebut > R.nddFin ? (h >= R.nddDebut || h < R.nddFin) : (h >= R.nddDebut && h < R.nddFin);
}

// compteur de pas : pics de l'accéléromètre réguliers (entre 0,3 et 1,5 s), comptés par séries d'au moins 6
static int pasEnAttente = 0, pasJourSauve = 0, pasJourNum = -1;
static uint32_t dernierPas = 0;
static float accLisse = 1, accBase = 1;
static bool auDessus = false;
static void compterPas(float a, uint32_t m) {
  accLisse += (a - accLisse) * 0.35f;     // filtre le bruit
  accBase += (a - accBase) * 0.02f;       // gravité moyenne
  float d = accLisse - accBase;
  if (!auDessus && d > 0.13f) {
    auDessus = true;
    uint32_t ecart = m - dernierPas;
    if (ecart > 300) {                     // plus court : c'est un rebond du même pas
      dernierPas = m;
      if (ecart < 1500) {
        if (pasEnAttente < 0) ui::pasJour++;
        else if (++pasEnAttente >= 6) { ui::pasJour += pasEnAttente; pasEnAttente = -1; }   // série confirmée
      } else pasEnAttente = 1;             // nouvelle série
    }
  } else if (auDessus && d < 0.04f) auDessus = false;
}
static void sauverPas(bool forcer) {
  time_t t = time(nullptr);
  if (t < 1700000000) return;
  struct tm tm; localtime_r(&t, &tm);
  if (pasJourNum != tm.tm_yday) {   // nouveau jour : on repart de zéro
    if (pasJourNum >= 0) ui::pasJour = 0;
    pasJourNum = tm.tm_yday;
    forcer = true;
  }
  if (forcer || abs(ui::pasJour - pasJourSauve) >= 200) {
    pasJourSauve = ui::pasJour;
    Preferences pr; pr.begin("pas", false); pr.putInt("n", ui::pasJour); pr.putInt("j", pasJourNum); pr.end();
  }
}

static volatile bool majReseau = false, demandeCode = false;

static String raisonRedemarrage;   // redémarrage imprévu : noté dans le journal (série + page) ; à l'écran seulement s'il y a quelque chose à faire
static bool raisonAMontrer = false;
void setup() {
  // Mémoire : par défaut, chaque petit morceau (texte, réponse JSON, liste…) de moins de 4 Ko allait dans la mémoire
  // INTERNE (~300 Ko), celle dont le Wi-Fi, les connexions sécurisées et l'écran ont absolument besoin → « mémoire pleine ».
  // Désormais tout ce qui dépasse 32 octets va d'abord dans la PSRAM (8 Mo). Le Wi-Fi, le chiffrement et les tâches
  // demandent eux-mêmes la mémoire interne : ils ne sont pas concernés.
  heap_caps_malloc_extmem_enable(32);
  Serial.begin(115200);
  switch (esp_reset_reason()) {
    case ESP_RST_BROWNOUT: raisonRedemarrage = "Je me suis éteint d'un coup : pas assez de courant. Essaie un autre câble ou un autre chargeur."; raisonAMontrer = true; break;
    case ESP_RST_PANIC: case ESP_RST_INT_WDT: case ESP_RST_TASK_WDT: case ESP_RST_WDT: raisonRedemarrage = "redémarrage après un bug"; break;   // journal seulement, plus de message à l'écran
    default: break;
  }
  if (raisonRedemarrage.length()) Serial.printf("[démarrage] raison %d : %s\n", (int)esp_reset_reason(), raisonRedemarrage.c_str());
  {   // carnet des démarrages : combien, et pourquoi le dernier (visible dans « mes infos » et sur la page)
    Preferences pr; pr.begin("diag", false);
    nbDemarrages = pr.getUInt("n", 0) + 1; pr.putUInt("n", nbDemarrages);
    if (raisonRedemarrage.length()) {
      nbPlantages = pr.getUInt("p", 0) + 1; pr.putUInt("p", nbPlantages); pr.putInt("r", (int)esp_reset_reason());
      String d = "étape " + String(etapeBoucle < 100 ? etapeBoucle : 0);
#if defined(CONFIG_ESP_COREDUMP_ENABLE_TO_FLASH) && CONFIG_ESP_COREDUMP_ENABLE_TO_FLASH && defined(CONFIG_ESP_COREDUMP_DATA_FORMAT_ELF)
      esp_core_dump_summary_t *cs = (esp_core_dump_summary_t *)calloc(1, sizeof(esp_core_dump_summary_t));
      if (cs && esp_core_dump_get_summary(cs) == ESP_OK) {
        char b[24];
        d += " · tâche " + String(cs->exc_task);
        snprintf(b, sizeof b, " · pc 0x%08lx", (unsigned long)cs->exc_pc); d += b;
        for (int i = 0; i < (int)cs->exc_bt_info.depth && i < 8; i++) { snprintf(b, sizeof b, " 0x%08lx", (unsigned long)cs->exc_bt_info.bt[i]); d += b; }
        esp_core_dump_image_erase();
      }
      free(cs);
#endif
      pr.putString("d", d);
    } else nbPlantages = pr.getUInt("p", 0);
    detailPlantage = pr.getString("d", "");
    Serial.printf("[démarrage] n°%u, %u imprévus, dernier : %s\n", (unsigned)nbDemarrages, (unsigned)nbPlantages, detailPlantage.c_str());
    dernierPlantage = pr.getInt("r", 0);
    pr.end();
  }
  chargerReglages();
  Wire.begin(I2C_SDA, I2C_SCL, 400000);
  verrouMin = xSemaphoreCreateMutex();

  pmuOk = pmu.begin(Wire, AXP2101_SLAVE_ADDRESS, I2C_SDA, I2C_SCL);
  if (pmuOk) {
    pmu.disableIRQ(XPOWERS_AXP2101_ALL_IRQ);
    pmu.clearIrqStatus();
    pmu.enableIRQ(XPOWERS_AXP2101_PKEY_SHORT_IRQ);  // bouton PWR : appui court
    pmu.enableBattDetection();
    pmu.enableBattVoltageMeasure();
    pmu.enableVbusVoltageMeasure();
    pmu.enableSystemVoltageMeasure();
  }

  if (!ecran->begin()) Serial.println("[écran] échec");
  if (!bus->preparerRapide()) Serial.println("[écran] tampons rapides impossibles");
  ecran->fillScreen(0);
  ecran->setBrightness(0);
  canevas = new Canevas(ECRAN, ECRAN, ecran);
  if (!canevas->begin(GFX_SKIP_OUTPUT_BEGIN)) Serial.println("[écran] pas assez de mémoire");
  tampons[0] = canevas->getFramebuffer();
  tampons[1] = (uint16_t *)heap_caps_aligned_alloc(16, ECRAN * ECRAN * 2, MALLOC_CAP_SPIRAM);
  if (!tampons[1]) tampons[1] = tampons[0];
  fileEnvoi = xQueueCreate(1, sizeof(uint16_t *));
  envoiFini = xSemaphoreCreateBinary();
  xSemaphoreGive(envoiFini);
  xTaskCreatePinnedToCore(tacheEnvoi, "ecran", 4096, nullptr, 6, nullptr, 0);
  ui::initialiser(canevas);
  if (raisonAMontrer) ui::sousTitre(raisonRedemarrage, 9000);   // tout de suite, même si ça replante avant le « bonjour »

  tactile.setPins(TP_RESET, TP_INT);
  tactileOk = tactile.begin(Wire, 0x5A, I2C_SDA, I2C_SCL);
  if (tactileOk) {
    tactile.setMaxCoordinates(ECRAN, ECRAN); tactile.setMirrorXY(true, true);
    xTaskCreatePinnedToCore(tacheTactile, "tactile", 6144, nullptr, 3, nullptr, 1);
  }
  imuOk = imu.begin(Wire, QMI8658_L_SLAVE_ADDRESS, I2C_SDA, I2C_SCL);
  if (imuOk) {
    imu.configAccelerometer(SensorQMI8658::ACC_RANGE_4G, SensorQMI8658::ACC_ODR_125Hz, SensorQMI8658::LPF_MODE_0);
    imu.enableAccelerometer();
  }
  pinMode(BOUTON_BOOT, INPUT_PULLUP);
  Serial.printf("[nexxus] %s — tactile %d, imu %d, pmu %d, PSRAM %u Ko libres\n", NEXXUS_VERSION, tactileOk, imuOk, pmuOk, (unsigned)(ESP.getFreePsram() / 1024));

  audio::demarrer();
  appliquerReglages();

  // liaisons entre les modules
  ui::surParler = []() { allumerEcran(); sonnerie = false; cerveau::parler(); };
  ui::surChoix = [](const String &t) {
    if (t == "Non merci") { ui::fermerCarte(); ui::humeur(H_CLIN, 2000); return; }
    cerveau::question(t);
  };
  ui::surBouton = [](const String &id) {
    if (id == "stop_alarme") sonnerie = false;
    else if (id == "stop_reveil") finReveil(false);
    else if (id == "encore_reveil") finReveil(true);
    else if (id == "stop_radio") { audio::radioStop(); ui::fermerCarte(); }
    else if (id == "test_son") testSon = true;
    else if (id.startsWith("spot:")) {
      sonUi("clic");
      if (WiFi.status() != WL_CONNECTED) { ui::spotifyEtat("", "", false, "Il me faut Internet"); return; }
      JsonDocument d; d["action"] = "spotify_commande"; d["c"] = id.substring(5); envoyer(d);
    }
    else if (id.startsWith("appl:")) carteLocale(id.substring(5));            // appli du boîtier
    else if (id.startsWith("appq:")) {   // appli qui passe par le cerveau : « appq:Nom|phrase »
      allumerEcran();
      int bar = id.indexOf('|');
      String nom = bar > 0 ? id.substring(5, bar) : String("");
      String phrase = bar > 0 ? id.substring(bar + 1) : id.substring(5);
      if (WiFi.status() != WL_CONNECTED) { ui::humeur(H_PERDU, 2500); ui::sousTitre("Il me faut Internet pour ça. Les applis en couleur marchent sans.", 4500); ui::applis(true); }
      else {
        // son écran s'ouvre tout de suite ; le cerveau le remplit dès qu'il a la réponse
        if (nom.length()) {
          Carte *c = new Carte();
          c->type = "attente"; c->locale = true;
          c->pages.push_back({bloc(B_SOUS, "Appli"), bloc(B_TITRE, nom), bloc(B_PETIT, "Je prépare ça…"), bloc(B_PETIT, "Tu peux aussi me parler directement.")});
          ui::montrerCarte(c);
        }
        cerveau::question(phrase, true);
      }
    }
    else if (id.startsWith("minu:")) {   // minuteur choisi sur son écran
      uint32_t s = id.substring(5).toInt();
      if (s > 0) { ajouterMinuteur(s, "Minuteur"); sonUi("clic"); }
    }
    else if (id.startsWith("des:")) { sonUi("clic"); carteDes(id.substring(4).toInt()); }   // appli qui passe par le cerveau
    else if (id == "tuto_fini") { ui::fermerCarte(); ui::humeur(H_CONTENT, 3000); cerveau::dire("À toi de jouer ! Touche mes yeux quand tu veux."); }
    else if (id == "record_reflexes") { Preferences pr; pr.begin("jeux", false); pr.putInt("reflexes", ui::recordReflexes); pr.end(); }
    else if (id.startsWith("radar_inverse:")) { Preferences pr; pr.begin("jeux", false); pr.putBool("radarInv", id.endsWith("1")); pr.end(); }
    else if (id == "record_snake") { Preferences pr; pr.begin("jeux", false); pr.putInt("snake", ui::recordSnake); pr.end(); }
    else if (id == "pomo_pause") { allumerEcran(); cerveau::dire("Bravo, c'est l'heure de la pause ! Lève-toi un peu."); }
    else if (id == "pomo_travail") { allumerEcran(); cerveau::dire("La pause est finie, on s'y remet !"); }
    else if (id == "record_tables") { Preferences pr; pr.begin("jeux", false); pr.putInt("tables", ui::recordTables); pr.end(); }
    else if (id == "blindtest_encore") cerveau::question("Encore un blind test !");
    else if (id.startsWith("sport:")) cerveau::dire(id.substring(6) + " !");
    else if (id.startsWith("sport_repos:")) cerveau::dire("Repos. Ensuite : " + id.substring(12) + ".");
    else if (id == "sport_fin") { cerveau::dire("Séance terminée, bravo ! Bois un peu d'eau."); ui::humeur(H_CONTENT, 5000); }
  };
  ui::surCase = [](const String &id, bool coche) {
    JsonDocument d; d["action"] = "tache_cochee"; d["id"] = id; d["fait"] = coche;
    envoyer(d);
    if (coche) audio::bip(1568, 40, 0.15f);
  };
  ui::surRevision = [](const String &id, bool su) {
    JsonDocument d; d["action"] = "revision_resultat"; d["id"] = id; d["su"] = su;
    envoyer(d);
  };
  ui::titreMusique = audio::titreRadio;
  fileSonsUi = xQueueCreate(6, sizeof(const char *));
  xTaskCreatePinnedToCore(tacheSonsUi, "sons", 3072, nullptr, 1, nullptr, 0);
  ui::surSon = sonUi;
  cerveau::surEcole = [](int minutes) {
    if (minutes <= 0) return;
    ecoleMinutesDemande = minutes;
    ecoleDemarreA = millis() + 7000;   // le temps de dire « bonne journée »
  };
  cerveau::surInvite = [](bool actif) {
    cerveau::modeInvite = actif;
    ui::invite = actif;
    inviteJusqua = actif ? time(nullptr) + 4 * 3600 : 0;
  };
  cerveau::surPauses = [](int minutes, int heures) {
    if (minutes <= 0) { pauseIntervalle = 0; return; }
    pauseIntervalle = constrain(minutes, 10, 120) * 60000UL;
    prochainePause = millis() + pauseIntervalle;
    finPauses = millis() + constrain(heures, 1, 8) * 3600000UL;
    numPause = 0;
  };
  cerveau::surReglage = [](const String &quoi, int v) {   // appliqué par la boucle principale (pas depuis la tâche du cerveau)
    if (v < 0 || v > 100) return;
    if (quoi == "volume") reglageVoulu[0] = v;
    else if (quoi == "luminosite") reglageVoulu[1] = std::max(10, v * 255 / 100);
  };
  cerveau::surNePasDeranger = [](int minutes) {
    nddJusqua = minutes > 0 ? time(nullptr) + minutes * 60 : 0;
    if (minutes <= 0 && R.ndd) { R.ndd = false; sauverReglages(); }   // « tu peux me déranger » coupe aussi la plage horaire
  };
  { Preferences pr; pr.begin("pas", true); ui::pasJour = pr.getInt("n", 0); pasJourNum = pr.getInt("j", -1); pasJourSauve = ui::pasJour; pr.end(); }
  { Preferences pr; pr.begin("jeux", true); ui::recordTables = pr.getInt("tables", 0); ui::recordReflexes = pr.getInt("reflexes", 0); ui::recordSnake = pr.getInt("snake", 0); ui::radarInverser(pr.getBool("radarInv", false)); pr.end(); }
  cerveau::surBlindTest = [](const String &url) {
    if (audio::radio(url)) { carteJeu("blindtest"); ui::humeur(H_CONTENT, 3000); }
    else ui::sousTitre("Cette radio ne veut pas démarrer, redemande-moi un blind test.", 4000);
  };
  cerveau::surRadio = [](const String &url, const String &nom) {
    if (audio::radio(url)) { carteRadio(nom); ui::humeur(H_CONTENT, 4000); }
    else ui::sousTitre("Cette radio ne veut pas démarrer, essaie une autre.", 4000);
  };
  cerveau::surStopRadio = []() { audio::radioStop(); };
  cerveau::surAlarmesChangees = []() { rafraichirAgenda = true; };
  ui::surImage = [](const String &id, const String &legende) {
    if (id.startsWith("p:")) {  // aperçu d'un trajet : la carte en grand, qu'on peut zoomer
      planId = id.substring(2); planTitre = "Ton trajet"; planCentre = false; planZoom = 0;
      DemandePhoto *d = new DemandePhoto{planId, planTitre, true, false, 0};
      if (xQueueSend(filePhotos, &d, 0) != pdTRUE) delete d;
      return;
    }
    DemandePhoto *d = new DemandePhoto{id, legende};
    if (xQueueSend(filePhotos, &d, 0) != pdTRUE) delete d;
  };
  ui::tampon = []() { return tampons[tamponDessin]; };
  cerveau::surPlan = [](const String &id, const String &titre, bool centre, int zoom) {
    planId = id; planTitre = titre; planCentre = centre; planZoom = zoom;
    ui::attenteImage();
    DemandePhoto *d = new DemandePhoto{id, titre, true, centre, zoom};
    if (xQueueSend(filePhotos, &d, 0) != pdTRUE) delete d;
  };
  ui::surZoom = [](int sens) {
    if (!planId.length()) return;
    if (planZoom == 0) planZoom = 16;  // zoom automatique : on part d'une valeur moyenne
    planZoom = constrain(planZoom + sens, 3, 19);
    DemandePhoto *d = new DemandePhoto{planId, planTitre, true, planCentre, planZoom};
    if (xQueueSend(filePhotos, &d, 0) != pdTRUE) delete d;
  };
  cerveau::surMinuteur = ajouterMinuteur;
  cerveau::surAnnulerMinuteurs = annulerMinuteurs;
  cerveau::surCarteLocale = carteLocale;
  reseau::surReglagesChanges = []() { majReseau = true; };
  reseau::surCodeDemande = []() { demandeCode = true; };

  cerveau::demarrer();
  reseau::demarrer();
  ble::demarrer(R.nom);   // (désactivé à la compilation : KOMI_BLE)
  xTaskCreatePinnedToCore(tacheSonnerie, "sonnerie", 4096, nullptr, 1, nullptr, 0);
  xTaskCreatePinnedToCore(tacheTest, "test", 4096, nullptr, 1, nullptr, 0);
  tachePsram(tacheMeteo, "meteo", 8192, nullptr, 1, 0);
  verrouRappels = xSemaphoreCreateMutex();
  { Preferences pr; pr.begin("alarmes", true); chargerAlarmes(pr.getString("l", "[]")); pr.end(); }
  fileRappelsFaits = xQueueCreate(4, sizeof(String *));
  tachePsram(tacheRappels, "rappels", 8192, nullptr, 1, 0);
  filePhotos = xQueueCreate(2, sizeof(DemandePhoto *));
  tachePsram(tachePhotos, "photos", 8192, nullptr, 2, 0);
  tachePsram(tacheOreille, "oreille", 8192, nullptr, 2, 1);

  // réveil : les yeux s'ouvrent
  ui::humeur(H_DORT);
  derniereActivite = millis();
}

// ------------------------------------------------------------------ boucle : 30 images par seconde
static uint32_t debutBoucle = millis();
static bool reveilFait = false, bonjourFait = false;
static bool appuiEnCours = false, appuiAvaleEnCours = false;
static uint32_t dernierCapteur = 0, derniereBatterie = 0, dernierBoot = 0, derniereSecousse = 0;
static bool bootAvant = false, nuitAvant = false;
static float accPrec = 1;
static String ligneSerie;

void loop() {
  uint32_t m = millis();

  if (!reveilFait && m - debutBoucle > 700) {
    reveilFait = true;
    ui::humeur(H_NEUTRE);
    static const int notes[] = {784, 988, 1175};
    xTaskCreate([](void *) { audio::melodie(notes, 3, 90); vTaskDelete(nullptr); }, "bonjour", 3072, nullptr, 1, nullptr);
  }
  if (reveilFait && !bonjourFait && m - debutBoucle > 2500) {
    bonjourFait = true;
    if (!reseau::enConfiguration()) {
      String nom = R.prenom.length() ? " " + R.prenom : "";
      bool maj = versionNouvelle();
      if (R.astuces == 0) carteTuto();   // tout premier démarrage : le petit tutoriel
      else if (maj) carteNouveautes();
      else ui::sousTitre(R.astuces < 3 ? "Salut" + nom + " ! Touche-moi pour me parler." : "Salut" + nom + " !", 4500);
      if (R.astuces < 3) { R.astuces++; sauverReglages(); }
    }
    if (raisonAMontrer) ui::sousTitre(raisonRedemarrage, 8000);
  }

  etapeBoucle = 1;
  // --- réseau : installation, connexion
  if (majReseau) {
    majReseau = false;
    if (installationWifi()) carteConfig();
    else if (reseau::connecte() && ui::carteOuverte() && ui::titreCarte() == "Connecte ton téléphone") {
      carteAppareil();
      ui::humeur(H_CONTENT, 4000);
      ui::sousTitre("Connecté !", 3000);
    }
    ui::horsLigne = !reseau::connecte();
  }
  if (demandeCode) { demandeCode = false; allumerEcran(); montrerCode(); }
  // tout premier réglage : si la carte du QR code a été fermée, elle revient au bout de 20 s
  static uint32_t sansConfigDepuis = 0;
  if (installationWifi() && R.reseaux.empty() && !ui::carteOuverte() && !ui::applisOuvertes()) {
    if (!sansConfigDepuis) sansConfigDepuis = m;
    else if (m - sansConfigDepuis > 20000) { sansConfigDepuis = 0; carteConfig(); }
  } else sansConfigDepuis = 0;

  // télécommande Spotify ouverte : on rafraîchit le titre toutes les 8 s (le morceau change tout seul)
  static uint32_t dernierSpotify = 0;
  if (m - dernierSpotify > 8000 && ui::carteEst("spotify") && reseau::connecte()) {
    dernierSpotify = m;
    JsonDocument d; d["action"] = "spotify_commande"; d["c"] = "etat"; envoyer(d);
  }

  // minuterie de sommeil : la musique baisse doucement pendant 30 s puis s'arrête
  static uint32_t arretMusique = 0, arretPose = 0;
  if (cerveau::minuterieMusique < 0) { cerveau::minuterieMusique = 0; if (arretMusique) { arretMusique = 0; audio::volume(R.volume); } }
  if (cerveau::minuterieMusique > 0) {
    int mn = cerveau::minuterieMusique; cerveau::minuterieMusique = 0;
    arretMusique = m + mn * 60000UL; arretPose = m;
    ui::sousTitre("La musique s'arrêtera dans " + String(mn) + " min.", 3500);
  }
  if (arretMusique) {
    if (!audio::radioActive() && m - arretPose > 60000) { arretMusique = 0; audio::volume(R.volume); }   // arrêtée entre-temps
    else if ((int32_t)(arretMusique - m) <= 0) {
      audio::radioStop(); audio::volume(R.volume); arretMusique = 0;
      ui::fermerCarte(); ui::humeur(H_DORT, 4000);
    } else if (arretMusique - m < 30000 && audio::radioActive()) {
      static uint32_t dernierFondu = 0;
      if (m - dernierFondu > 500) { dernierFondu = m; audio::volume(R.volume * (arretMusique - m) / 30000); }
    }
  }

  etapeBoucle = 2;
  // --- toucher
  // le toucher est lu à part, toutes les 8 ms (tacheTactile) : ici on prend juste le dernier état
  int16_t tx[2] = {0, 0}, ty[2] = {0, 0};
  bool presse = false;
  static int16_t brutX = 0, brutY = 0;
  // geste entier arrivé entre deux images : on le rejoue sur deux images (départ puis arrivée), pour qu'un glissé reste un glissé
  static int8_t rejeu = 0; static int16_t rejeuX = 0, rejeuY = 0;
  portENTER_CRITICAL(&muxTactile);
  if (rejeu == 1) { presse = true; brutX = rejeuX; brutY = rejeuY; rejeu = 0; }
  else if (tPresse) { presse = true; brutX = tX; brutY = tY; tVu = true; }
  else if (tManque) {
    presse = true; brutX = tManqueDebX; brutY = tManqueDebY; tManque = false;
    if (abs(tManqueX - tManqueDebX) + abs(tManqueY - tManqueDebY) > 20) { rejeu = 1; rejeuX = tManqueX; rejeuY = tManqueY; }
  }
  portEXIT_CRITICAL(&muxTactile);
  if (presse) { tx[0] = brutX; ty[0] = brutY; transformerToucher(tx[0], ty[0], R.sensToucher); }
  if (ecoleActif) presse = false;   // mode école : le toucher ne fait rien
  // réglage du toucher : on garde la position brute de chaque point touché
  static bool calAppui = false;
  int calE = ui::calibrageEtape();
  if (calE >= 0 && calE < 3) {
    if (presse && !appuiEnCours && !ecranEteint && !ui::enVeille()) { calX[calE] = brutX; calY[calE] = brutY; calAppui = true; }
    if (!presse && calAppui) { calAppui = false; ui::calibrageSuivant(); if (ui::calibrageEtape() == 3) finirCalibrage(); }
  } else calAppui = false;
  if (presse && !appuiEnCours) {
    appuiEnCours = true;
    // le premier toucher sur un écran éteint ou endormi sert juste à le réveiller
    appuiAvaleEnCours = ecranEteint || ui::enVeille();
    allumerEcran();
    if (sonnerie && !reveilActif) { sonnerie = false; appuiAvaleEnCours = true; ui::fermerCarte(); }
  }
  if (!presse && appuiEnCours) appuiEnCours = false;
  if (!appuiAvaleEnCours) ui::toucher(presse ? tx[0] : 0, presse ? ty[0] : 0, presse, m);
  if (!presse) appuiAvaleEnCours = false;
  if (presse) derniereActivite = m;

  etapeBoucle = 3;
  // --- bouton BOOT : clic = parler, double-clic = changer de personnalité, appui long (1,5 s) = mes infos
  //     BOOT + PWR ensemble (à moins de 0,8 s d'écart) = j'annule la demande en cours
  static bool bootLongFait = false;
  static uint32_t clicEnAttente = 0;
  static uint32_t appuiBoot = 0, appuiPwr = 0;
  bool boot = digitalRead(BOUTON_BOOT) == LOW;
  if (boot && !bootAvant) {
    appuiBoot = m;
    if (appuiPwr && m - appuiPwr < 800) { appuiPwr = 0; appuiBoot = 0; dernierBoot = m; bootLongFait = true; clicEnAttente = 0; annulerTout(); }
    else if (ecoleActif) { dernierBoot = m; bootLongFait = false; clicEnAttente = 0; }
    else if (ui::carteEst("gestes")) { dernierBoot = m; bootLongFait = true; clicEnAttente = 0; allumerEcran(); ui::gesteTuto('B'); }
    else if (clicEnAttente && m - clicEnAttente < 380) { clicEnAttente = 0; bootLongFait = true; allumerEcran(); personnaliteSuivante(); }
    else { dernierBoot = m; bootLongFait = false; }
  }
  if (boot && !bootLongFait && m - dernierBoot > (ecoleActif ? 3000u : 1500u)) {
    bootLongFait = true; clicEnAttente = 0;
    if (ecoleActif) {   // sortie du mode école jusqu'à demain
      time_t t = time(nullptr); struct tm tm; localtime_r(&t, &tm);
      ecoleSautJour = tm.tm_yday; ecoleJusqua = 0;
    }
    else {
      allumerEcran();
      if (cerveau::modeInvite) { cerveau::modeInvite = false; ui::invite = false; inviteJusqua = 0; ui::humeur(H_CONTENT, 3000); ui::sousTitre("Mode invité terminé. Re-bonjour !", 3500); }
      else carteAppareil();
    }
  }
  if (!boot && bootAvant && !bootLongFait && m - dernierBoot > 30 && !ecoleActif) clicEnAttente = m;
  if (clicEnAttente && !boot && m - clicEnAttente >= 380) { clicEnAttente = 0; allumerEcran(); sonnerie = false; cerveau::parler(); }
  bootAvant = boot;

  etapeBoucle = 4;
  // --- bouton PWR : appui court = rallume l'écran (appui long 6 s = éteindre, géré par la puce d'alimentation)
  static uint32_t dernierPwr = 0;
  if (pmuOk && m - dernierPwr > 100) {
    dernierPwr = m;
    pmu.getIrqStatus();
    // les 5 premières secondes, l'appui qui a allumé la carte ne compte pas (sinon elle se met en veille dès le départ)
    if (pmu.isPekeyShortPressIrq() && m - debutBoucle > 5000) {
      // le bouton PWR fait comme BOOT : un appui = je t'écoute (on ne se trompe plus de bouton)
      allumerEcran();
      appuiPwr = m;
      if (!ecoleActif && (boot || (appuiBoot && m - appuiBoot < 800))) {   // les deux boutons ensemble : on annule
        appuiPwr = 0; appuiBoot = 0; bootLongFait = true; clicEnAttente = 0; annulerTout();
      }
      else if (ui::carteEst("gestes")) ui::gesteTuto('B');
      else if (sonnerie) { sonnerie = false; cerveau::taire(); }
      else cerveau::parler();
    }
    pmu.clearIrqStatus();
  }

  etapeBoucle = 5;
  // --- capteurs : secousse
  if (imuOk && m - dernierCapteur > 40) {
    dernierCapteur = m;
    float ax, ay, az;
    if (imu.getAccelerometer(ax, ay, az)) {
      ui::bulleX = ax; ui::bulleY = ay;
      float a = sqrtf(ax * ax + ay * ay + az * az);
      compterPas(a, m);
      if (fabsf(a - accPrec) > 0.6f && ui::carteEst("gestes")) { allumerEcran(); ui::gesteTuto('S'); }
      else if (fabsf(a - accPrec) > 0.9f && m - derniereSecousse > 4000 && !cerveau::occupe() && !nePasDeranger() && m - dernierPas > 2000) {
        derniereSecousse = m;
        allumerEcran();
        ui::humeur(H_SURPRIS, 2500);
        static const char *cris[] = {"Wouah, doucement !", "Hé, ça secoue !", "Oh là là, j'ai le tournis !"};
        ui::sousTitre(cris[esp_random() % 3], 2500);
      }
      accPrec = a;
    }
  }
  if (reglageVoulu[0] >= 0 || reglageVoulu[1] >= 0) {   // « plus fort », « baisse la luminosité » (demandé à la voix)
    if (reglageVoulu[0] >= 0) { R.volume = reglageVoulu[0]; reglageVoulu[0] = -1; }
    if (reglageVoulu[1] >= 0) { R.luminosite = reglageVoulu[1]; reglageVoulu[1] = -1; }
    appliquerReglages();
    sauverReglages();
  }
  static uint32_t derniereAlarmeSauvee = 0;
  if (m - derniereAlarmeSauvee > 2000) {   // alarmes reçues par la tâche des rappels : écrites ici, en flash
    derniereAlarmeSauvee = m;
    relaisRangement();
    String js;
    xSemaphoreTake(verrouRappels, portMAX_DELAY); js = alarmesASauver; alarmesASauver = ""; xSemaphoreGive(verrouRappels);
    if (js.length()) { Preferences pr; pr.begin("alarmes", false); pr.putString("l", js); pr.end(); }
  }
  if (pmuOk && (m - derniereBatterie > 30000 || derniereBatterie == 0)) {
    derniereBatterie = m;
    sauverPas(false);
    if (pmu.isBatteryConnect()) { batterie = pmu.getBatteryPercent(); enCharge = pmu.isCharging(); }
    else { batterie = -1; enCharge = false; }
    ui::batterieFaible = batterie >= 0 && batterie <= 10 && !enCharge;
    // prévenir une fois à 10 % puis à 5 % (sans réveiller la nuit ni parler en mode école)
    static int alerteBatterie = 100;
    if (enCharge || batterie < 0 || batterie > 15) alerteBatterie = 100;
    else {
      int seuil = batterie <= 5 ? 5 : batterie <= 10 ? 10 : 100;
      if (seuil < alerteBatterie) {
        alerteBatterie = seuil;
        if (!ecoleActif && !estLaNuit() && !nePasDeranger()) {
          ui::humeur(H_TRISTE, 4000);
          String t = seuil == 5 ? "Plus que " + String(batterie) + " % de batterie : branche-moi vite !" : "Ma batterie est faible (" + String(batterie) + " %). Tu peux me brancher ?";
          ui::sousTitre(t, 7000);
          if (!ui::carteOuverte()) cerveau::dire(t);
        }
      }
    }
  }

  etapeBoucle = 6;
  // --- minuteurs
  {
    xSemaphoreTake(verrouMin, portMAX_DELAY);
    String fini;
    for (size_t i = 0; i < minuteurs.size();) {
      if ((int32_t)(m - minuteurs[i].fin) >= 0) { fini = minuteurs[i].nom; minuteurs.erase(minuteurs.begin() + i); }
      else i++;
    }
    if (!minuteurs.empty()) {
      auto &p = *std::min_element(minuteurs.begin(), minuteurs.end(), [](const Minuteur &a, const Minuteur &b) { return a.fin < b.fin; });
      ui::minuteurs(minuteurs.size(), p.fin - m, p.total, p.nom);
    } else ui::minuteurs(0, 0, 1, "");
    xSemaphoreGive(verrouMin);
    if (fini.length()) {
      allumerEcran();
      carteMinuteurFini(fini);
      ui::humeur(H_SURPRIS, 5000);
      sonnerie = true;
      sonnerieDebut = m;
    }
  }

  etapeBoucle = 7;
  // --- rappels arrivés à l'heure
  static uint32_t derniereVerifRappels = 0;
  if (m - derniereVerifRappels > 1000) {
    derniereVerifRappels = m;
    time_t maintenant = time(nullptr);
    String texte, id;
    xSemaphoreTake(verrouRappels, portMAX_DELAY);
    for (size_t i = 0; i < rappels.size(); i++)
      if (rappels[i].quand > 0 && rappels[i].quand <= maintenant && maintenant > 1700000000) {
        texte = rappels[i].texte; id = rappels[i].id;
        rappels.erase(rappels.begin() + i);
        break;
      }
    xSemaphoreGive(verrouRappels);
    // alarmes : une fois par minute
    static int derniereMinute = -1;
    struct tm tmA; localtime_r(&maintenant, &tmA);
    int cleMinute = tmA.tm_yday * 1440 + tmA.tm_hour * 60 + tmA.tm_min;
    if (maintenant > 1700000000 && cleMinute != derniereMinute && !reveilActif) {
      derniereMinute = cleMinute;
      String nomA, idUnique;
      xSemaphoreTake(verrouRappels, portMAX_DELAY);
      for (auto &a : alarmes)
        if (a.h == tmA.tm_hour && a.m == tmA.tm_min && (a.jours == 0 || (a.jours & (1 << tmA.tm_wday)))) {
          nomA = a.nom;
          if (a.jours == 0) idUnique = a.id;
          break;
        }
      xSemaphoreGive(verrouRappels);
      if (nomA.length()) {
        sonnerReveil(nomA);
        if (idUnique.length()) { String *f = new String("A:" + idUnique); if (xQueueSend(fileRappelsFaits, &f, 0) != pdTRUE) delete f; }
      }
    }
    if (repeterReveilA && (int32_t)(millis() - repeterReveilA) > 0 && !reveilActif) { repeterReveilA = 0; sonnerReveil(reveilNom); }
    if (id.length() && texte.startsWith(">")) {   // rappel-commande : « >Montre ma liste avant de partir » est posé au cerveau
      String *f = new String(id);
      if (xQueueSend(fileRappelsFaits, &f, 0) != pdTRUE) delete f;
      if (!nePasDeranger() && !ecoleActif) { allumerEcran(); cerveau::question(texte.substring(1)); }
      id = "";
    }
    // fin du mode invité au bout de 4 h, et pauses écran
    if (cerveau::modeInvite && inviteJusqua && maintenant > inviteJusqua) { cerveau::modeInvite = false; ui::invite = false; inviteJusqua = 0; }
    if (pauseIntervalle && (int32_t)(millis() - finPauses) > 0) pauseIntervalle = 0;
    if (pauseIntervalle && (int32_t)(millis() - prochainePause) > 0) {
      prochainePause = millis() + pauseIntervalle;
      if (!nePasDeranger() && !ecoleActif) {
        static const char *idees[] = {"Regarde au loin pendant 20 secondes", "Lève-toi et étire-toi", "Bois un verre d'eau", "Fais 10 grandes respirations", "Marche un peu dans la pièce", "Ferme les yeux une minute"};
        String idee = idees[numPause++ % 6];
        allumerEcran();
        Carte *c = new Carte();
        c->type = "minuteur"; c->locale = true;
        c->pages.push_back({bloc(B_SOUS, "Pause écran"), bloc(B_TITRE, idee), bloc(B_PETIT, "Touche l'écran quand c'est fait")});
        ui::montrerCarte(c);
        ui::humeur(H_CLIN, 4000);
        audio::bip(880, 120, 0.2f);
        cerveau::dire("C'est l'heure d'une petite pause ! " + idee + ".");
      }
    }
    if (id.length()) {
      allumerEcran();
      Carte *c = new Carte();
      c->type = "minuteur"; c->locale = true;
      c->pages.push_back({bloc(B_SOUS, "Rappel"), bloc(B_TITRE, texte), bloc(B_PETIT, "Touche l'écran pour arrêter")});
      ui::montrerCarte(c);
      if (nePasDeranger() || cerveau::modeInvite) ui::humeur(H_CLIN, 3000);   // en silence : juste la carte
      else {
        ui::humeur(H_SURPRIS, 5000);
        sonnerie = true;
        sonnerieDebut = m;
        cerveau::dire("Rappel : " + texte);
      }
      String *f = new String(id);
      if (xQueueSend(fileRappelsFaits, &f, 0) != pdTRUE) delete f;
    }
  }

  etapeBoucle = 8;
  // --- nuit, veille et luminosité
  bool nuit = estLaNuit();
  if (nuit != nuitAvant) nuitAvant = nuit;   // la nuit : l'écran est juste plus doux (plus de veille)
  bool actif = cerveau::occupe() || sonnerie || ui::activiteActuelle() != A_REPOS || reseau::enConfiguration();
  if (actif) derniereActivite = m;
  // derniereActivite peut avoir été mise à jour (millis()) APRÈS le début de ce tour : sans ce garde-fou, m - derniereActivite
  // devenait un nombre énorme et le boîtier se mettait en veille, voire éteignait l'écran, juste après un toucher
  uint32_t inactif = (int32_t)(m - derniereActivite) > 0 ? m - derniereActivite : 0;
  int lum = R.luminosite;
  String typeOuvert = ui::typeCarte();
  bool lampe = typeOuvert == "lampe";
  if (lampe || (typeOuvert == "metronome" && ui::metroMarche) || typeOuvert == "accordeur" || typeOuvert == "radar" || typeOuvert == "snake" || ui::pomoMarche) derniereActivite = m;
  if (ui::applisOuvertes() || m - debutBoucle < 60000) derniereActivite = m;   // grille d'applis ouverte, ou première minute : pas de veille
  // PLUS DE VEILLE AUTOMATIQUE : le boîtier reste toujours éveillé. Seuls l'aperçu du cadran (appli « Cadrans »)
  // et le mode école (si tu l'actives) affichent l'écran d'horloge.
  if (installationWifi()) veilleForcee = false;
  bool enVeille = veilleForcee || ecoleActif;
  if (enVeille != ui::enVeille() && !ui::carteOuverte() && !(enVeille && ui::applisOuvertes())) ui::modeVeille(enVeille);
  if (nuit) lum = std::min(R.luminosite, 60);
  else if (enVeille) lum = std::min(lum, 70);
  (void)inactif;
  if (lampe) lum = lampe && nuit ? 120 : 255;   // la lampe éclaire vraiment (un peu moins la nuit)
  // le jour, l'écran s'éteint 30 min après la veille ; la nuit, il reste une petite horloge
  etapeBoucle = 9;
  // --- mode école : on entre et on sort aux bons moments
  static uint32_t dernierEcole = 0;
  if (m - dernierEcole > 1000) {
    dernierEcole = m;
    if (ecoleDemarreA && (int32_t)(m - ecoleDemarreA) >= 0) { ecoleJusqua = time(nullptr) + ecoleMinutesDemande * 60; ecoleDemarreA = 0; ecoleSautJour = -1; }
    bool e = false;
    time_t t = time(nullptr);
    if (ecoleJusqua && t < ecoleJusqua) e = true;
    else if (R.ecole && t > 1700000000) {
      struct tm tm; localtime_r(&t, &tm);
      int fin = (tm.tm_wday == 3 && R.ecoleMercrediMatin) ? 12 : R.ecoleFin;
      e = tm.tm_wday >= 1 && tm.tm_wday <= 5 && tm.tm_yday != ecoleSautJour && tm.tm_hour >= R.ecoleDebut && tm.tm_hour < fin;
    }
    if (ecoleJusqua && t >= ecoleJusqua) ecoleJusqua = 0;
    if (e && !ecoleActif) {
      cerveau::taire();
      audio::radioStop();
      sonnerie = false;
      ui::fermerCarte();
      ui::modeVeille(true);
      ecoleActif = true;
      cerveau::silence = true;
    } else if (!e && ecoleActif) {
      ecoleActif = false;
      cerveau::silence = false;
      veilleForcee = false;
      allumerEcran();
      derniereActivite = m;
      ui::modeVeille(false);
      ui::humeur(H_CONTENT, 4000);
      ui::sousTitre("Fin du mode école. Re-bonjour !", 4000);
    }
    if (ecoleActif) { sonnerie = false; reveilActif = false; }
  }
  bool eteindre = ecoleActif;   // l'écran ne s'éteint plus tout seul (seulement en mode école, si tu l'actives)
  if (eteindre && !ecranEteint) { doitEteindre = true; ecranEteint = true; }
  if (!ecranEteint && lum != luminositeActuelle && reveilFait) {
    // transition douce
    int cible = lum, actuelle = luminositeActuelle < 0 ? 0 : luminositeActuelle;
    luminositeActuelle = actuelle + constrain(cible - actuelle, -12, 12);
    lumVoulue = luminositeActuelle;
  }

  etapeBoucle = 10;
  // --- port série : mêmes commandes que le Bluetooth (pratique pour tester)
  while (Serial.available()) {
    char ch = Serial.read();
    if (ch == '\n' || ch == '\r') { if (ligneSerie.length()) { String r = executerCommande(ligneSerie); Serial.print("=> "); Serial.println(r); ligneSerie = ""; } }
    else if (ligneSerie.length() < 300) ligneSerie += ch;
  }

  ui::musique(audio::radioActive());
  oreillePause = !R.mainsLibres || ecoleActif || cerveau::silence || cerveau::occupe() || audio::radioActive() || sonnerie || reveilActif ||
                 nePasDeranger() || appliMicro() || ui::activiteActuelle() != A_REPOS || m - debutBoucle < 8000;
  if (reveilActif) derniereActivite = m;

  etapeBoucle = 11;
  // --- dessin
  if (!ecranEteint) {
    ui::dessiner(m);                                   // dessine dans le tampon libre
    xSemaphoreTake(envoiFini, portMAX_DELAY);          // l'image précédente est arrivée
    commandesEcran();
    uint16_t *fb = tampons[tamponDessin];
    xQueueSend(fileEnvoi, &fb, portMAX_DELAY);         // elle part pendant qu'on dessine la suivante
    if (tampons[1] != tampons[0]) { tamponDessin ^= 1; canevas->tampon(tampons[tamponDessin]); }
  } else {
    xSemaphoreTake(envoiFini, portMAX_DELAY);
    commandesEcran();
    xSemaphoreGive(envoiFini);
  }
  uint32_t duree = millis() - m;
  int attente = (ecranEteint ? 100 : 16) - (int)duree;   // jusqu'à 60 images par seconde : navigation plus fluide
  if (attente > 0) delay(attente);
  else delay(1);
}
