#include "reglages.h"
#include <Preferences.h>
#include <mutex>

Reglages R;
static Preferences P;
// la page web, le Bluetooth et le boîtier peuvent sauver en même temps : un seul à la fois
static std::recursive_mutex verrouReglages;

uint16_t couleur565(uint32_t c) {
  uint8_t r = c >> 16, g = c >> 8, b = c;
  return ((r & 0xF8) << 8) | ((g & 0xFC) << 3) | (b >> 3);
}

void chargerReglages() {
  std::lock_guard<std::recursive_mutex> _v(verrouReglages);
  P.begin("nexxus", true);
  R.nom = P.getString("nom", R.nom);
  R.prenom = P.getString("prenom", R.prenom);
  R.ville = P.getString("ville", R.ville);
  { String def = R.serveur; R.serveur = P.getString("serveur", def); R.serveur.trim(); if (!R.serveur.length()) R.serveur = def; }   // vide = ton relais Vercel
  R.code = P.getString("code", R.code);
  R.style = P.getString("style", R.style);
  if (R.style == "hacker") R.style = "pote";   // personnalité retirée
  R.voix = P.getString("voix", R.voix);
  R.debit = P.getFloat("debit", R.debit);
  R.couleur = P.getUInt("couleur", R.couleur);
  R.forme = P.getInt("forme", R.forme);
  R.luminosite = P.getInt("lum", R.luminosite);
  R.volume = P.getInt("volume", R.volume);
  R.micro = P.getInt("micro", R.micro);
  R.sensToucher = P.getInt("sensT", R.sensToucher);
  R.veille = P.getInt("veille", R.veille);
  R.nuitDebut = P.getInt("nuitD", R.nuitDebut);
  R.nuitFin = P.getInt("nuitF", R.nuitFin);
  R.nuit = P.getBool("nuit", R.nuit);
  R.sousTitres = P.getBool("st", R.sousTitres);
  R.sonsUi = P.getBool("su", R.sonsUi);
  R.mainsLibres = P.getBool("ml", R.mainsLibres);
  R.conversation = P.getBool("cv", R.conversation);
  R.ndd = P.getBool("ndd", R.ndd);
  R.nddDebut = P.getInt("nddD", R.nddDebut);
  R.nddFin = P.getInt("nddF", R.nddFin);
  R.objectifPas = P.getInt("objPas", R.objectifPas);
  R.cadran = P.getInt("cadran", R.cadran);
  R.ecole = P.getBool("ecole", R.ecole);
  R.wifiInviteNom = P.getString("wiNom", "");
  R.wifiInviteMdp = P.getString("wiMdp", "");
  R.ecoleDebut = P.getInt("ecoleD", R.ecoleDebut);
  R.ecoleFin = P.getInt("ecoleF", R.ecoleFin);
  R.ecoleMercrediMatin = P.getBool("ecoleMer", R.ecoleMercrediMatin);
  R.pin = P.getString("pin", "");
  R.astuces = P.getInt("astuces", 0);
  int n = P.getInt("nres", 0);
  R.reseaux.clear();
  for (int i = 0; i < n && i < 5; i++)
    R.reseaux.push_back({P.getString(("s" + String(i)).c_str(), ""), P.getString(("p" + String(i)).c_str(), "")});
  P.end();
  if (R.pin.length() != 6) {
    R.pin = String(100000 + esp_random() % 900000);
    sauverReglages();
  }
}

bool derniereSauvegardeOk = true;
void sauverReglages() {
  std::lock_guard<std::recursive_mutex> _v(verrouReglages);
  if (!P.begin("nexxus", false)) { derniereSauvegardeOk = false; Serial.println("[réglages] mémoire inaccessible"); return; }
  P.putString("nom", R.nom);
  P.putString("prenom", R.prenom);
  P.putString("ville", R.ville);
  P.putString("serveur", R.serveur);
  P.putString("code", R.code);
  P.putString("style", R.style);
  P.putString("voix", R.voix);
  P.putFloat("debit", R.debit);
  P.putUInt("couleur", R.couleur);
  P.putInt("forme", R.forme);
  P.putInt("lum", R.luminosite);
  P.putInt("volume", R.volume);
  P.putInt("micro", R.micro);
  P.putInt("sensT", R.sensToucher);
  P.putInt("veille", R.veille);
  P.putInt("nuitD", R.nuitDebut);
  P.putInt("nuitF", R.nuitFin);
  P.putBool("nuit", R.nuit);
  P.putBool("st", R.sousTitres);
  P.putBool("su", R.sonsUi);
  P.putBool("ml", R.mainsLibres);
  P.putBool("cv", R.conversation);
  P.putBool("ndd", R.ndd);
  P.putInt("nddD", R.nddDebut);
  P.putInt("nddF", R.nddFin);
  P.putInt("objPas", R.objectifPas);
  P.putInt("cadran", R.cadran);
  P.putBool("ecole", R.ecole);
  P.putString("wiNom", R.wifiInviteNom);
  P.putString("wiMdp", R.wifiInviteMdp);
  P.putInt("ecoleD", R.ecoleDebut);
  P.putInt("ecoleF", R.ecoleFin);
  P.putBool("ecoleMer", R.ecoleMercrediMatin);
  P.putString("pin", R.pin);
  P.putInt("astuces", R.astuces);
  P.putInt("nres", R.reseaux.size());
  for (size_t i = 0; i < R.reseaux.size(); i++) {
    P.putString(("s" + String(i)).c_str(), R.reseaux[i].ssid);
    P.putString(("p" + String(i)).c_str(), R.reseaux[i].mdp);
  }
  // relecture : on vérifie que l'essentiel est vraiment écrit
  derniereSauvegardeOk = P.getString("serveur", "\x01") == R.serveur && P.getString("code", "\x01") == R.code &&
                         P.getInt("nres", -1) == (int)R.reseaux.size();
  P.end();
  if (!derniereSauvegardeOk) Serial.println("[réglages] ATTENTION : l'écriture n'a pas été relue correctement");
}

void ajouterReseau(const String &ssid, const String &mdp) {
  if (!ssid.length()) return;
  for (auto &r : R.reseaux)
    if (r.ssid == ssid) { r.mdp = mdp; sauverReglages(); return; }
  R.reseaux.insert(R.reseaux.begin(), {ssid, mdp});
  if (R.reseaux.size() > 5) R.reseaux.resize(5);
  sauverReglages();   // (les anciennes entrées en trop sont ignorées grâce à « nres »)
}

void oublierReseau(const String &ssid) {
  for (size_t i = 0; i < R.reseaux.size(); i++)
    if (R.reseaux[i].ssid == ssid) { R.reseaux.erase(R.reseaux.begin() + i); break; }
  sauverReglages();
}

void reinitialiserTout() {   // retour usine : réglages, alarmes, records, pas, version vue
  std::lock_guard<std::recursive_mutex> _v(verrouReglages);
  for (const char *ns : {"nexxus", "alarmes", "jeux", "pas", "version", "komiap"}) { Preferences p; if (p.begin(ns, false)) { p.clear(); p.end(); } }
}
