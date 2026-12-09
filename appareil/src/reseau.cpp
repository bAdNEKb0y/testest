#include "reseau.h"
#include "reglages.h"
#include "cerveau.h"
#include "ui.h"
#include "page.h"
#include <WiFi.h>
#include <WiFiMulti.h>
#include <WebServer.h>
#include <DNSServer.h>
#include <ESPmDNS.h>
#include <Update.h>
#include <ArduinoJson.h>
#include <esp_sntp.h>
#include <Preferences.h>

namespace reseau {
void (*surReglagesChanges)() = nullptr;
void (*surCodeDemande)() = nullptr;
}

extern String etatAppareil();               // main.cpp
extern void appliquerReglages();            // main.cpp
extern String executerCommande(const String &c);  // main.cpp

static WebServer serveur(80);
static DNSServer dns;
static WiFiMulti multi;
static volatile bool apActif = false, relancer = false, essaiForce = false;
static String apNom, apMdp;
static bool apOuvert = false;
static volatile uint8_t evenementAP = 0;   // posé par le rappel Wi-Fi, affiché par la tâche réseau
static volatile int raisonSTA = 0;          // dernière raison de refus de la box (codes du Wi-Fi de l'ESP32)
static int essaisForces = 0;                // après l'ajout d'un réseau : quelques essais rapprochés
// raison du refus → phrase claire (fonction pure)
static String phraseRefus(int raison, wl_status_t st, const String &nom) {
  if (st == WL_CONNECTED) return "";
  switch (raison) {
    case 201: case 210: case 211:   // pas de point d'accès trouvé
      return "Je ne trouve pas " + nom + ". Il doit être en 2,4 GHz (pas 5 GHz) et pas trop loin.";
    case 2: case 15: case 202: case 204: case 14: case 23:   // poignée de main ratée = mauvais mot de passe
      return "Le mot de passe de " + nom + " est refusé. Vérifie les majuscules et les espaces.";
    case 203: return "La box " + nom + " refuse le boîtier (filtrage ou trop d'appareils ?).";
    default: break;
  }
  if (st == WL_CONNECT_FAILED) return "Le mot de passe de " + nom + " est refusé. Vérifie les majuscules et les espaces.";
  if (st == WL_NO_SSID_AVAIL) return "Je ne trouve pas " + nom + ". Il doit être en 2,4 GHz (pas 5 GHz) et pas trop loin.";
  return "Je n'arrive pas à me connecter à " + nom + (raison ? " (raison " + String(raison) + ")." : ".");
}
static uint32_t connecteDepuis = 0;

bool reseau::connecte() { return WiFi.status() == WL_CONNECTED; }
int reseau::raisonRefus() { return raisonSTA; }
bool reseau::enConfiguration() { return apActif; }
String reseau::ip() { return connecte() ? WiFi.localIP().toString() : (apActif ? WiFi.softAPIP().toString() : String("")); }
String reseau::nomReseau() { return connecte() ? WiFi.SSID() : String(""); }
String reseau::nomAP() { return apNom; }
String reseau::mdpAP() { return apMdp; }
static String derniereErreur;
String reseau::erreurWifi() { return derniereErreur; }
void reseau::reconnecter() { relancer = true; }

// ------------------------------------------------------------------ sécurité de la page
// sans code seulement pendant le tout premier réglage (Wi-Fi ouvert) ; ensuite, même depuis le Wi-Fi du boîtier, il faut le code
static bool depuisAP() {
  IPAddress c = serveur.client().remoteIP();
  return apActif && apOuvert && c[0] == 192 && c[1] == 168 && c[2] == 4;
}
// anti-devinette : au-delà de 20 refus en 5 minutes, la page se ferme 5 minutes
static uint32_t refusDebut = 0, bloqueJusqua = 0; static int refus = 0;
static bool autorise() {
  if (depuisAP()) return true;
  if (bloqueJusqua && (int32_t)(bloqueJusqua - millis()) > 0) { serveur.send(429, "text/plain; charset=utf-8", "Trop d'essais. Reessaie dans quelques minutes."); return false; }
  if (serveur.authenticate("komi", R.pin.c_str())) { refus = 0; return true; }
  if (millis() - refusDebut > 300000) { refusDebut = millis(); refus = 0; }
  if (++refus > 20) { bloqueJusqua = millis() + 300000; refus = 0; ui::sousTitre("Quelqu'un essaie de deviner mon code : je bloque 5 minutes.", 6000); }
  if (reseau::surCodeDemande) reseau::surCodeDemande();
  serveur.requestAuthentication(BASIC_AUTH, "Komi", "Le code est affiche sur l'ecran du boitier");
  return false;
}
static void json(const String &s, int code = 200) {
  serveur.sendHeader("Cache-Control", "no-store");
  serveur.send(code, "application/json; charset=utf-8", s);
}
static bool lireCorps(JsonDocument &d) {
  return !deserializeJson(d, serveur.arg("plain"));
}

static String reglagesJson() {
  JsonDocument d;
  d["nom"] = R.nom; d["prenom"] = R.prenom; d["ville"] = R.ville; d["serveur"] = R.serveur; d["code_regle"] = R.code.length() > 0;
  d["style"] = R.style; d["voix"] = R.voix; d["debit"] = R.debit;
  char c[8]; snprintf(c, sizeof c, "#%06X", (unsigned)R.couleur); d["couleur"] = c;
  d["forme"] = R.forme; d["luminosite"] = R.luminosite; d["volume"] = R.volume; d["micro"] = R.micro; d["sens_toucher"] = R.sensToucher; d["veille"] = R.veille;
  d["nuit"] = R.nuit; d["nuit_debut"] = R.nuitDebut; d["nuit_fin"] = R.nuitFin; d["sous_titres"] = R.sousTitres; d["sons_ui"] = R.sonsUi; d["mains_libres"] = R.mainsLibres; d["conversation"] = R.conversation;
  d["ndd"] = R.ndd; d["ndd_debut"] = R.nddDebut; d["ndd_fin"] = R.nddFin; d["objectif_pas"] = R.objectifPas; d["cadran"] = R.cadran;
  d["wifi_erreur"] = derniereErreur;
  d["wifi_invite_nom"] = R.wifiInviteNom; d["wifi_invite_regle"] = R.wifiInviteMdp.length() > 0;
  d["ecole"] = R.ecole; d["ecole_debut"] = R.ecoleDebut; d["ecole_fin"] = R.ecoleFin; d["ecole_mercredi"] = R.ecoleMercrediMatin;
  JsonArray rs = d["reseaux"].to<JsonArray>();
  for (auto &r : R.reseaux) rs.add(r.ssid);
  String s; serializeJson(d, s); return s;
}

static void routes() {
  serveur.on("/", HTTP_GET, []() {
    if (!autorise()) return;
    serveur.sendHeader("Cache-Control", "no-store");
    serveur.send_P(200, "text/html; charset=utf-8", PAGE_REGLAGES);
  });
  serveur.on("/api/etat", HTTP_GET, []() { if (autorise()) json(etatAppareil()); });
  serveur.on("/api/reglages", HTTP_GET, []() { if (autorise()) json(reglagesJson()); });
  serveur.on("/api/reglages", HTTP_POST, []() {
    if (!autorise()) return;
    JsonDocument d;
    if (!lireCorps(d)) return json("{\"erreur\":\"illisible\"}", 400);
    if (d["nom"].is<const char *>()) R.nom = d["nom"].as<String>().substring(0, 20);
    if (d["prenom"].is<const char *>()) R.prenom = d["prenom"].as<String>().substring(0, 30);
    if (d["ville"].is<const char *>()) { R.ville = d["ville"].as<String>().substring(0, 40); R.ville.trim(); }
    if (d["serveur"].is<const char *>()) { R.serveur = d["serveur"].as<String>(); R.serveur.trim(); }
    if (d["code"].is<const char *>() && d["code"].as<String>().length()) R.code = d["code"].as<String>();
    if (d["style"].is<const char *>()) R.style = d["style"].as<String>();
    if (d["voix"].is<const char *>()) R.voix = d["voix"].as<String>();
    if (!d["debit"].isNull()) R.debit = constrain(d["debit"].as<float>(), 0.8f, 1.3f);
    if (d["couleur"].is<const char *>()) R.couleur = strtoul(d["couleur"].as<const char *>() + 1, nullptr, 16);
    if (!d["forme"].isNull()) R.forme = constrain(d["forme"].as<int>(), 0, 4);
    if (!d["luminosite"].isNull()) R.luminosite = constrain(d["luminosite"].as<int>(), 10, 255);
    if (!d["volume"].isNull()) R.volume = constrain(d["volume"].as<int>(), 0, 100);
    if (!d["micro"].isNull()) R.micro = constrain(d["micro"].as<int>(), 12, 37);
    if (!d["sens_toucher"].isNull()) R.sensToucher = constrain(d["sens_toucher"].as<int>(), 0, 7);
    if (!d["veille"].isNull()) R.veille = constrain(d["veille"].as<int>(), 0, 120);
    if (!d["nuit"].isNull()) R.nuit = d["nuit"].as<bool>();
    if (!d["ndd"].isNull()) R.ndd = d["ndd"].as<bool>();
    if (!d["ndd_debut"].isNull()) R.nddDebut = constrain(d["ndd_debut"].as<int>(), 0, 23);
    if (!d["ndd_fin"].isNull()) R.nddFin = constrain(d["ndd_fin"].as<int>(), 0, 23);
    if (!d["wifi_invite_nom"].isNull()) R.wifiInviteNom = d["wifi_invite_nom"].as<String>().substring(0, 32);
    if (!d["wifi_invite_mdp"].isNull() && d["wifi_invite_mdp"].as<String>().length()) R.wifiInviteMdp = d["wifi_invite_mdp"].as<String>().substring(0, 63);
    if (!d["ecole"].isNull()) R.ecole = d["ecole"].as<bool>();
    if (!d["ecole_debut"].isNull()) R.ecoleDebut = constrain(d["ecole_debut"].as<int>(), 0, 23);
    if (!d["ecole_fin"].isNull()) R.ecoleFin = constrain(d["ecole_fin"].as<int>(), 0, 23);
    if (!d["ecole_mercredi"].isNull()) R.ecoleMercrediMatin = d["ecole_mercredi"].as<bool>();
    if (!d["cadran"].isNull()) R.cadran = constrain(d["cadran"].as<int>(), 0, 2);
    if (!d["objectif_pas"].isNull()) R.objectifPas = constrain(d["objectif_pas"].as<int>(), 500, 50000);
    if (!d["nuit_debut"].isNull()) R.nuitDebut = constrain(d["nuit_debut"].as<int>(), 0, 23);
    if (!d["nuit_fin"].isNull()) R.nuitFin = constrain(d["nuit_fin"].as<int>(), 0, 23);
    if (!d["sous_titres"].isNull()) R.sousTitres = d["sous_titres"].as<bool>();
    if (!d["sons_ui"].isNull()) R.sonsUi = d["sons_ui"].as<bool>();
    if (!d["mains_libres"].isNull()) R.mainsLibres = d["mains_libres"].as<bool>();
    if (!d["conversation"].isNull()) R.conversation = d["conversation"].as<bool>();
    sauverReglages();
    appliquerReglages();
    json(reglagesJson());
  });
  serveur.on("/api/wifi", HTTP_POST, []() {
    if (!autorise()) return;
    JsonDocument d;
    if (!lireCorps(d)) return json("{\"erreur\":\"illisible\"}", 400);
    String ssid = d["ssid"] | "", mdp = d["mdp"] | "";
    ssid.trim();
    if (!ssid.length() || ssid.length() > 32 || mdp.length() > 63) return json("{\"erreur\":\"Nom de réseau ou mot de passe invalide.\"}", 400);
    if (!(d["oublier"] | false) && mdp.length() && mdp.length() < 8) return json("{\"erreur\":\"Un mot de passe Wi-Fi fait au moins 8 caractères.\"}", 400);
    if (d["oublier"] | false) oublierReseau(ssid); else ajouterReseau(ssid, mdp);
    reseau::reconnecter();
    json(reglagesJson());
  });
  serveur.on("/api/scan", HTTP_GET, []() {
    if (!autorise()) return;
    int n = WiFi.scanNetworks(false, false);
    JsonDocument d;
    JsonArray a = d.to<JsonArray>();
    for (int i = 0; i < n && i < 20; i++) {
      String s = WiFi.SSID(i);
      if (!s.length()) continue;
      bool deja = false;
      for (JsonVariant v : a) if (v["ssid"] == s) deja = true;
      if (deja) continue;
      JsonObject o = a.add<JsonObject>();
      o["ssid"] = s; o["force"] = WiFi.RSSI(i); o["ouvert"] = WiFi.encryptionType(i) == WIFI_AUTH_OPEN;
    }
    WiFi.scanDelete();
    String s; serializeJson(d, s); json(s);
  });
  serveur.on("/api/commande", HTTP_POST, []() {
    if (!autorise()) return;
    JsonDocument d;
    if (!lireCorps(d)) return json("{\"erreur\":\"illisible\"}", 400);
    String r = executerCommande(d["c"] | "");
    JsonDocument o; o["reponse"] = r;
    String s; serializeJson(o, s); json(s);
  });
  serveur.on("/api/test", HTTP_GET, []() { if (autorise()) json(cerveau::testerServeur()); });
  serveur.on("/api/redemarrer", HTTP_POST, []() {
    if (!autorise()) return;
    json("{\"ok\":true}");
    delay(400);
    ESP.restart();
  });
  serveur.on("/api/usine", HTTP_POST, []() {
    if (!autorise()) return;
    json("{\"ok\":true}");
    reinitialiserTout();
    delay(400);
    ESP.restart();
  });
  // mise à jour sans fil : envoyer komi-maj.bin
  serveur.on("/maj", HTTP_POST,
    []() {
      if (!autorise()) return;
      bool ok = !Update.hasError() && Update.isFinished();
      json(ok ? "{\"ok\":true}" : "{\"erreur\":\"La mise à jour a échoué. Vérifie que c'est bien le fichier komi-maj.bin (pas komi-complet.bin).\"}", ok ? 200 : 500);
      if (!ok) ui::sousTitre("La mise à jour a raté : je garde l'ancienne version.", 8000);
      if (ok) { delay(600); ESP.restart(); }
    },
    []() {
      static bool permis = false;
      HTTPUpload &u = serveur.upload();
      if (u.status == UPLOAD_FILE_START) {
        permis = depuisAP() || serveur.authenticate("komi", R.pin.c_str());
        if (!permis) return;
        if (cerveau::surStopRadio) cerveau::surStopRadio();   // la radio et la mise à jour se gêneraient
        ui::sousTitre("Mise à jour en cours… ne m'éteins pas !", 120000);
        ui::humeur(H_SURPRIS);
        if (!Update.begin(UPDATE_SIZE_UNKNOWN)) { permis = false; return; }
      } else if (u.status == UPLOAD_FILE_WRITE && permis) {
        // un vrai firmware ESP32 commence par l'octet magique 0xE9
        if (u.totalSize == u.currentSize && u.currentSize && u.buf[0] != 0xE9) { Update.abort(); permis = false; return; }
        if (Update.write(u.buf, u.currentSize) != u.currentSize) { Update.abort(); permis = false; }
      } else if (u.status == UPLOAD_FILE_END && permis) {
        Update.end(true);
        ui::sousTitre(Update.hasError() ? "La mise à jour a raté." : "Mise à jour faite, je redémarre !", 8000);
      } else if (u.status == UPLOAD_FILE_ABORTED && permis) {
        Update.abort(); permis = false;
        ui::sousTitre("Envoi coupé : je garde l'ancienne version.", 6000);
      }
    });
  serveur.onNotFound([]() {
    if (apActif) {  // portail : toute adresse mène à la page de réglages
      serveur.sendHeader("Location", "http://" + WiFi.softAPIP().toString() + "/", true);
      serveur.send(302, "text/plain", "");
      return;
    }
    serveur.send(404, "text/plain", "introuvable");
  });
}

// ------------------------------------------------------------------ Wi-Fi
static void ouvrirAP() {
  if (apActif) return;
  uint64_t mac = ESP.getEfuseMac();
  char nom[20];
  // tout premier réglage (aucun réseau connu) : Wi-Fi OUVERT, sans mot de passe. Plus rien à taper, et le téléphone
  // ne peut pas réessayer un ancien mot de passe gardé en mémoire (le nom est différent).
  // Le reste du temps : Wi-Fi protégé par 8 chiffres, et la page demande le code du boîtier.
  apOuvert = R.reseaux.empty();
  snprintf(nom, sizeof nom, apOuvert ? "Komi-Install-%04X" : "Komi-%04X", (unsigned)((mac >> 32) & 0xFFFF));
  apNom = nom;
  if (apOuvert) apMdp = "";
  else if (!apMdp.length()) {
    // mot de passe tiré une seule fois puis gardé : il ne change plus à chaque redémarrage
    Preferences pr;
    pr.begin("komiap", false);
    apMdp = pr.getString("mdp", "");
    bool chiffres = apMdp.length() == 8;
    for (unsigned i = 0; i < apMdp.length(); i++) if (!isdigit((unsigned char)apMdp[i])) chiffres = false;
    if (!chiffres) {   // 8 chiffres : rien à confondre, et le clavier du téléphone ne met pas de majuscule toute seule
      apMdp = "";
      for (int i = 0; i < 8; i++) apMdp += char('0' + esp_random() % 10);
      pr.putString("mdp", apMdp);
    }
    pr.end();
  }
  // le boîtier arrête de chercher sa box tout seul en arrière-plan : sinon il change de canal sans arrêt
  // et le téléphone affiche « connexion impossible » (on relance nous-mêmes les essais, rarement)
  WiFi.setAutoReconnect(false);
  WiFi.disconnect(false);
  WiFi.mode(WIFI_AP_STA);
  bool ok = WiFi.softAP(apNom.c_str(), apOuvert ? nullptr : apMdp.c_str(), 6);   // canal 6, fixe
  if (!ok) { Serial.println("[wifi] le Wi-Fi de réglage n'a pas démarré, nouvel essai"); delay(300); WiFi.softAP(apNom.c_str(), apOuvert ? nullptr : apMdp.c_str(), 6); }
  delay(100);
  WiFi.setSleep(false);                  // pas de mise en veille du Wi-Fi pendant l'installation : le téléphone ne décroche plus
  WiFi.setTxPower(WIFI_POWER_15dBm);     // un peu moins fort : moins de pics de courant (le boîtier est à côté du téléphone)
  dns.start(53, "*", WiFi.softAPIP());
  apActif = true;
  Serial.printf("[wifi] réseau de réglage %s / %s\n", apNom.c_str(), apMdp.c_str());
  if (reseau::surReglagesChanges) reseau::surReglagesChanges();
}
static void fermerAP() {
  if (!apActif) return;
  dns.stop();
  WiFi.softAPdisconnect(true);
  WiFi.mode(WIFI_STA);
  WiFi.setTxPower(WIFI_POWER_19_5dBm);
  WiFi.setAutoReconnect(true);
  apActif = false;
  if (reseau::surReglagesChanges) reseau::surReglagesChanges();
}

static void chargerReseaux() {
  multi.APlistClean();
  for (auto &r : R.reseaux) multi.addAP(r.ssid.c_str(), r.mdp.length() ? r.mdp.c_str() : nullptr);
}

static void tacheReseau(void *) {
  WiFi.persistent(false);
  // ce qui se passe avec le téléphone, dit à l'écran : on voit tout de suite où ça bloque
  // ATTENTION : ce rappel tourne dans la petite tâche d'événements du Wi-Fi (pile de 4 Ko). Afficher du texte d'ici
  // la faisait déborder → plantage (« Oups, j'ai dû redémarrer »). On note juste l'événement ; la tâche réseau l'affiche.
  WiFi.onEvent([](WiFiEvent_t e, WiFiEventInfo_t info) {
    if (e == ARDUINO_EVENT_WIFI_STA_DISCONNECTED) { raisonSTA = info.wifi_sta_disconnected.reason; return; }   // pourquoi la box a dit non
    if (!apActif) return;
    if (e == ARDUINO_EVENT_WIFI_AP_STACONNECTED) evenementAP = 1;
    else if (e == ARDUINO_EVENT_WIFI_AP_STAIPASSIGNED) evenementAP = 2;
    else if (e == ARDUINO_EVENT_WIFI_AP_STADISCONNECTED) evenementAP = 3;
  });
  WiFi.setHostname("komi");
  WiFi.mode(WIFI_STA);
  WiFi.setSleep(false);   // Wi-Fi toujours réveillé : réponses plus rapides, moins de coupures avec certaines box (consomme un peu plus)
  chargerReseaux();
  routes();
  serveur.begin();
  bool mdns = false, heure = false;
  uint32_t essai = 0, perduDepuis = millis(), apFermeA = 0;
  if (R.reseaux.empty()) ouvrirAP();
  while (true) {
    if (evenementAP) {
      uint8_t e = evenementAP; evenementAP = 0;
      if (e == 1) { Serial.println("[wifi] un téléphone se connecte"); ui::sousTitre("Téléphone connecté au Wi-Fi " + apNom + "…", 4000); }
      else if (e == 2) { Serial.println("[wifi] adresse donnée au téléphone"); ui::sousTitre("C'est bon ! Ouvre 192.168.4.1 si la page ne s'ouvre pas.", 8000); }
      else if (e == 3) { Serial.println("[wifi] téléphone déconnecté"); ui::sousTitre("Téléphone déconnecté du boîtier.", 3000); }
    }
    if (relancer) { relancer = false; chargerReseaux(); WiFi.disconnect(false); essai = 0; essaiForce = true; essaisForces = 3; }
    if (WiFi.status() != WL_CONNECTED) {
      connecteDepuis = 0;
      // pendant que le téléphone est branché sur le Wi-Fi de réglage, on ne cherche pas la box toute seule :
      // chaque essai fait changer le Wi-Fi de canal, et le téléphone décroche. On essaie seulement quand on vient d'ajouter un réseau.
      // Wi-Fi de réglage ouvert : on ne cherche la box que juste après l'ajout d'un réseau, ou toutes les 3 minutes
      // si aucun téléphone n'est venu depuis 3 minutes (chaque recherche fait décrocher le téléphone)
      static uint32_t dernierTelephone = 0;
      if (apActif && WiFi.softAPgetStationNum() > 0) dernierTelephone = millis();
      bool telephone = apActif && dernierTelephone && millis() - dernierTelephone < 180000;
      bool force = essaiForce || (essaisForces > 0 && millis() - essai > 12000);
      if (!R.reseaux.empty() && (force || (millis() - essai > (apActif ? 180000u : 8000u) && !telephone))) {
        essai = millis(); essaiForce = false;
        if (essaisForces > 0) essaisForces--;
        raisonSTA = 0;
        String nom = "« " + R.reseaux[0].ssid + " »";
        wl_status_t st;
        if (force) {
          // juste après l'ajout : on va DIRECTEMENT sur le réseau ajouté (sans passer par une recherche qui peut le rater)
          Serial.printf("[wifi] connexion à %s…\n", R.reseaux[0].ssid.c_str());
          ui::sousTitre("Je me connecte à " + nom + "…", 6000);
          WiFi.begin(R.reseaux[0].ssid.c_str(), R.reseaux[0].mdp.length() ? R.reseaux[0].mdp.c_str() : nullptr);
          uint32_t t0 = millis();
          while (millis() - t0 < 15000) {
            st = WiFi.status();
            if (st == WL_CONNECTED || st == WL_CONNECT_FAILED) break;
            if (raisonSTA && millis() - t0 > 4000) break;   // la box a déjà dit pourquoi elle refuse
            if (apActif) dns.processNextRequest();
            serveur.handleClient();
            vTaskDelay(pdMS_TO_TICKS(50));
          }
          st = WiFi.status();
          if (st != WL_CONNECTED) WiFi.disconnect(false);   // n'insiste pas en arrière-plan (le Wi-Fi de réglage resterait instable)
        } else {
          if (R.reseaux.size() > 1) nom = "ma box";
          multi.run(apActif ? 8000 : 10000);
          st = WiFi.status();
        }
        // on dit pourquoi ça n'a pas marché
        String e = phraseRefus(raisonSTA, st, nom);
        if (e.length()) Serial.printf("[wifi] échec : %s (statut %d, raison %d)\n", e.c_str(), (int)st, (int)raisonSTA);
        if (e.length() && (force || e != derniereErreur)) ui::sousTitre(e, 8000);
        derniereErreur = e;
        if (st == WL_CONNECTED) essaisForces = 0;
      }
      // plus de réseau connu depuis 40 s : on ouvre le Wi-Fi de réglage
      if (!apActif && millis() - perduDepuis > 40000) ouvrirAP();
    } else {
      perduDepuis = millis();
      derniereErreur = "";
      if (!connecteDepuis) {
        connecteDepuis = millis();
        Serial.printf("[wifi] connecté à %s, %s\n", WiFi.SSID().c_str(), WiFi.localIP().toString().c_str());
        // komi.local : relancé à chaque connexion (sinon il peut se perdre après un changement de box)
        if (mdns) MDNS.end();
        mdns = MDNS.begin("komi"); if (mdns) MDNS.addService("http", "tcp", 80);
        if (!heure) { configTzTime("CET-1CEST,M3.5.0,M10.5.0/3", "pool.ntp.org", "time.google.com"); heure = true; }
        if (apActif) apFermeA = millis() + 90000;  // laisse le temps de voir l'adresse sur le téléphone
        if (reseau::surReglagesChanges) reseau::surReglagesChanges();
      }
      if (apActif && apFermeA && millis() > apFermeA) { fermerAP(); apFermeA = 0; }
    }
    if (apActif) dns.processNextRequest();
    serveur.handleClient();
    vTaskDelay(pdMS_TO_TICKS(apActif ? 2 : 5));
  }
}

void reseau::demarrer() {
  xTaskCreatePinnedToCore(tacheReseau, "reseau", 12288, nullptr, 2, nullptr, 0);
}
