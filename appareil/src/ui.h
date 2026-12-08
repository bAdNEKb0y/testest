// Nexxus — modèle de l'interface (visage + cartes), indépendant du matériel
#pragma once
#include <Arduino.h>
#include <vector>

class Arduino_GFX;

enum Humeur : uint8_t { H_NEUTRE, H_CONTENT, H_PERDU, H_SURPRIS, H_FACHE, H_TRISTE, H_CLIN, H_DORT, H_AMOUR };
enum Activite : uint8_t { A_REPOS, A_ECOUTE, A_REFLECHIT, A_PARLE, A_ERREUR, A_CONFIG };

enum TypeBloc : uint8_t { B_TITRE, B_SOUS, B_TEXTE, B_PETIT, B_LIGNE, B_PUCE, B_IMAGE, B_CHOIX, B_DEPART, B_METEO, B_JOUR, B_QR, B_BOUTON, B_CASE, B_REPONSE, B_FLECHE, B_GRAPHE, B_BARRE, B_SEMAINE, B_PENDU };

struct Bloc {
  TypeBloc k = B_TEXTE;
  String t, l, v, h, id;          // texte, étiquette, valeur, heure, identifiant d'image
  bool fort = false;
  uint16_t c = 0, ct = 0;         // couleurs (ligne de transport)
  int n = 0, code = 0, pluie = -1; // minutes, code météo, pluie %
  std::vector<String> items;      // choix d'un quiz
  uint16_t *img = nullptr;        // image décodée (RGB565, en PSRAM)
  int iw = 0, ih = 0;
};

struct Carte {
  uint32_t id = 0;
  String type;                    // fiche, tableau, infos, jeu, agenda, meteo, heure, appareil, config, message, minuteur
  std::vector<std::vector<Bloc>> pages;
  bool locale = false;            // fabriquée par le boîtier (pas par le cerveau)
  ~Carte();
};

// Ce que le reste du programme peut demander à l'écran (appelé depuis n'importe quelle tâche)
namespace ui {
  void initialiser(Arduino_GFX *canevas);
  void dessiner(uint32_t maintenant);           // une image complète dans le canevas
  bool aBouge();                                // faut-il envoyer l'image à l'écran ?

  void humeur(Humeur h, uint32_t dureeMs = 0);  // 0 = jusqu'à la prochaine
  void activite(Activite a);
  Activite activiteActuelle();
  void niveau(float v);                         // volume de la voix ou du micro, 0..1
  void sousTitre(const String &t, uint32_t dureeMs = 6000);
  void couleurYeux(uint16_t c);
  void formeYeux(int f);                        // 0 arrondis, 1 ronds, 2 carrés, 3 fins, 4 grands

  void montrerCarte(Carte *c);                  // prend possession de la carte
  void fermerCarte();
  bool carteOuverte();
  bool carteEst(const char *type);   // la carte ouverte est-elle de ce type ?
  String titreCarte();                          // pour le suivi de conversation
  String typeCarte();                           // type de la carte ouverte ("" si aucune)
  void attacherImage(uint32_t carteId, const String &imgId, uint16_t *px, int w, int h);

  // gestes (coordonnées écran)
  void toucher(int x, int y, bool appuye, uint32_t t);

  // ce que l'interface demande au reste du programme
  extern void (*surParler)();                   // toucher le visage
  extern void (*surChoix)(const String &texte); // toucher une réponse de quiz
  extern void (*surBouton)(const String &id);   // bouton d'une carte locale
  extern void (*surCase)(const String &id, bool coche);     // case cochée dans une liste de tâches
  extern void (*surRevision)(const String &id, bool su);    // carte de révision : « je savais » / « à revoir »
  extern String (*titreMusique)();              // titre du morceau annoncé par la radio (blind test)
  extern int recordTables;                      // meilleur score aux tables de multiplication
  void tables(int table);
  void applis(bool on);
  void cadran(int c);                           // cadran de l'écran de veille : 0 numérique, 1 aiguilles, 2 géant                         // grille d'applis façon montre (glisser sur le visage)
  bool applisOuvertes();
  extern int pasJour, objectifPas;
  extern float bruitDb, bulleX, bulleY;          // sonomètre (dB estimés), niveau à bulle (inclinaison en g)
  // télécommande Spotify (mise à jour par le relais)
  void spotifyEtat(const String &titre, const String &artiste, bool joue, const String &info = "", const String &image = "");
  String spotifyImageVoulue();                                                  // id de la pochette à télécharger
  void spotifyPochette(const String &id, uint16_t *px, int w, int h);           // la pochette arrive (ui la libère)
  void spotifyJoue(bool joue);
  // métronome, accordeur, pile ou face, roue
  extern int metroBpm; extern volatile bool metroMarche; extern volatile uint32_t metroBattue; extern volatile int metroNum;
  extern volatile float accordFreq;
  void radarSon(float angle, float force, int type);   // radar sonore : angle -90 (gauche) … +90 (droite), force 0..1, type 0 bruit 1 voix 2 choc 3 musique                 // fréquence entendue (Hz), 0 = rien
  void piece(int resultat = -1);
  // réglage automatique du toucher : 3 points à toucher ; le boîtier calcule le bon sens (miroir, rotation)
  int calibrageEtape();                         // point attendu (0..2), 3 = fini, -1 = pas en cours
  void calibrageCible(int i, int &x, int &y);   // où est dessiné le point i
  void calibrageSuivant();
  void calibrageResultat(const String &texte);
  void gesteTuto(char g);                      // tutoriel des gestes : 'B' bouton BOOT, 'S' secousse (venus du boîtier)
  void chronoLancer();
  extern void (*surSon)(const char *);              // petits sons de l'interface (ouvrir, tic, gagné, bon, faux…), joués à part                               // démarre le chrono à zéro (lancé à la voix)                     // lance la pièce (0 pile, 1 face, -1 au hasard)
  void roue(const std::vector<String> &options, int gagnant);
  extern int recordSnake;
  void radarInverser(bool inverse);                // gauche et droite échangées (gardé en mémoire)                       // meilleur score au Snake
  extern volatile bool pomoMarche;               // un Pomodoro tourne (l'écran reste allumé)
  void pomodoro(int travailMin = 25, int pauseMin = 5);
  extern int recordReflexes;                    // meilleur temps de réaction (ms)              // compteur de pas du jour
  void sport();                                 // (re)démarre la séance de sport de la carte ouverte                       // lance le jeu des tables (0 = toutes)
  extern void (*surImage)(const String &id, const String &legende);  // toucher une photo : la voir en grand
  void photo(uint16_t *px466, const String &legende, bool plan = false, bool epingle = false);  // plein écran (466 x 466, prend possession)
  extern void (*surZoom)(int sens);             // carte : glisser vers le haut = zoomer, vers le bas = dézoomer
  void attenteImage();
  void musique(bool on);
  void niveauTest(float micro);                 // mode test : niveau du micro mesuré                        // radio : égaliseur autour de l'écran
  void aube(bool on);                           // réveil : le fond s'éclaire comme un lever de soleil                          // petit anneau qui tourne pendant un chargement
  extern uint16_t *(*tampon)();                 // image en cours de dessin (pour l'effacer plus vite)

  // écran de veille (heure, météo, petits yeux qui bougent)
  void modeVeille(bool v);
  bool enVeille();
  void meteo(int code, const String &temp, const String &ville);
  // minuteurs affichés autour de l'écran
  void minuteurs(int nb, uint32_t restantMs, uint32_t totalMs, const String &nom);
  // infos système pour les cartes locales
  extern String (*infosAppareil)();
  extern bool batterieFaible;
  extern bool horsLigne;
  extern bool invite;                           // mode invité : petit badge sous le visage
}
