// Nexxus — requêtes HTTPS vers le relais (certificats vérifiés)
#pragma once
#include <Arduino.h>

extern String erreurReseau;   // dernière raison d'un échec réseau (expliquée à l'écran)
bool heureOk();               // l'heure d'internet est arrivée (sans elle, les connexions sécurisées échouent)

struct Tampon {
  uint8_t *d = nullptr;
  size_t n = 0, cap = 0;
  bool ajouter(const uint8_t *p, size_t k);
  void liberer();
  String texte() const { return d ? String((const char *)d, n) : String(); }
  ~Tampon() { liberer(); }
};

// action = ?a=... du relais. Renvoie le code HTTP (0 si le réseau a échoué).
int relais(const char *action, const char *methode, const char *typeContenu, const uint8_t *corps, size_t n, Tampon &sortie,
           int delaiMs = 30000, const String &suite = "");
// même chose, mais en gardant la connexion ouverte entre les appels d'une conversation (écoute, réponse, voix)
int relaisRapide(const char *action, const char *methode, const char *typeContenu, const uint8_t *corps, size_t n, Tampon &sortie,
                 int delaiMs, const String &suite = "");
int requete(const String &url, const char *methode, const char *typeContenu, const uint8_t *corps, size_t n, Tampon &sortie,
            int delaiMs, bool avecCode);
void relaisRangement();   // ferme la connexion rapide au relais si elle ne sert plus (à appeler souvent)
