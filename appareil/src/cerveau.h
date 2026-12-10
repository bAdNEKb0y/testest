// Nexxus — écoute, réflexion (relais → Claude) et parole
#pragma once
#include <Arduino.h>

namespace cerveau {
  void demarrer();
  void parler();                        // toucher : écouter (ou couper la parole / finir d'écouter)
  void question(const String &texte, bool conversation = false);   // question écrite ; conversation = il réécoute ensuite (mains libres)
  void dire(const String &texte);       // juste lire un texte à voix haute
  void taire();                         // arrête tout
  bool occupe();
  String testerServeur();               // diagnostic du relais (JSON)
  String dernierEtat();                 // message lisible pour la page de réglages
  // actions demandées par le cerveau (le programme principal les exécute)
  extern void (*surMinuteur)(uint32_t secondes, const String &nom);
  extern void (*surAnnulerMinuteurs)();
  extern void (*surCarteLocale)(const String &quoi);
  extern void (*surPlan)(const String &id, const String &titre, bool centre, int zoom);
  extern void (*surRadio)(const String &url, const String &nom);
  extern void (*surStopRadio)();
  extern volatile int minuterieMusique;
  uint16_t *imageRelais(const String &id, const char *taille, int &w, int &h);   // petite image via le relais (à libérer avec free)   // minutes avant d'arrêter la musique (lu puis remis à 0 par la boucle)
  extern void (*surBlindTest)(const String &url);
  extern void (*surNePasDeranger)(int minutes);   // 0 = désactiver
  extern void (*surReglage)(const String &quoi, int valeur);   // « baisse la luminosité », « plus fort » (valeur 0..100)
  extern void (*surInvite)(bool actif);           // mode invité (se désactive par un appui long sur BOOT)
  extern void (*surPauses)(int minutes, int heures);   // rappels de pause écran (0 = arrêter)
  extern volatile bool modeInvite;
  extern volatile bool silence;                   // mode école : il ne parle plus du tout
  extern void (*surEcole)(int minutes);           // mode école (jusqu'à la fin, en minutes)
  extern void (*surAlarmesChangees)();
}
