#include "http.h"
#include "reglages.h"
#include <WiFi.h>
#include <esp_http_client.h>
#include <esp_crt_bundle.h>
#include "taches.h"

bool Tampon::ajouter(const uint8_t *p, size_t k) {
  if (n + k + 1 > cap) {
    size_t nc = std::max<size_t>(cap * 2, n + k + 4096);
    uint8_t *nd = (uint8_t *)ps_realloc(d, nc);
    if (!nd) return false;
    d = nd; cap = nc;
  }
  memcpy(d + n, p, k);
  n += k;
  d[n] = 0;
  return true;
}
void Tampon::liberer() { free(d); d = nullptr; n = cap = 0; }

String erreurReseau;
bool heureOk() { return time(nullptr) > 1700000000; }
// les certificats ont une date de validité : tant que l'heure d'internet n'est pas arrivée (juste après la connexion),
// toute connexion sécurisée échoue. On l'attend un peu au lieu d'échouer.
static void attendreHeure() {
  for (int i = 0; i < 40 && !heureOk() && WiFi.status() == WL_CONNECTED; i++) vTaskDelay(pdMS_TO_TICKS(200));
}
// Une connexion sécurisée demande ~40 Ko de mémoire INTERNE d'un seul tenant. S'il n'y en a pas, l'ouvrir quand
// même fait planter le boîtier : on attend qu'une autre connexion se termine, puis on renonce proprement.
#define MEMOIRE_TLS 36000
static bool assezDeMemoire(int attenteMs) {
  for (int t = 0; blocInterne() < MEMOIRE_TLS; t += 100) {
    if (t >= attenteMs) {
      erreurReseau = "mémoire du boîtier pleine (" + String(blocInterne() / 1024) + " Ko)";
      Serial.printf("[réseau] connexion refusée : mémoire interne %u o, bloc %u o\n", (unsigned)memoireInterne(), (unsigned)blocInterne());
      return false;
    }
    vTaskDelay(pdMS_TO_TICKS(100));
  }
  return true;
}
// les tâches de fond (météo, agenda, photos…) passent une par une : jamais deux connexions de fond à la fois
static SemaphoreHandle_t verrouFond = nullptr;
static portMUX_TYPE verrouCreation = portMUX_INITIALIZER_UNLOCKED;
static int requeteSeule(const String &url, const char *methode, const char *typeContenu, const uint8_t *corps, size_t n,
                        Tampon &sortie, int delaiMs, bool avecCode);

int requete(const String &url, const char *methode, const char *typeContenu, const uint8_t *corps, size_t n, Tampon &sortie,
            int delaiMs, bool avecCode) {
  if (!verrouFond) {
    SemaphoreHandle_t v = xSemaphoreCreateMutex();
    portENTER_CRITICAL(&verrouCreation);
    if (!verrouFond) { verrouFond = v; v = nullptr; }
    portEXIT_CRITICAL(&verrouCreation);
    if (v) vSemaphoreDelete(v);
  }
  xSemaphoreTake(verrouFond, portMAX_DELAY);
  int code = requeteSeule(url, methode, typeContenu, corps, n, sortie, delaiMs, avecCode);
  xSemaphoreGive(verrouFond);
  return code;
}
static int requeteSeule(const String &url, const char *methode, const char *typeContenu, const uint8_t *corps, size_t n,
                        Tampon &sortie, int delaiMs, bool avecCode) {
  sortie.liberer();
  if (WiFi.status() != WL_CONNECTED) { erreurReseau = "pas de Wi-Fi"; return 0; }
  attendreHeure();
  if (!assezDeMemoire(8000)) return 0;
  esp_http_client_config_t c = {};
  c.url = url.c_str();
  c.timeout_ms = delaiMs;
  c.crt_bundle_attach = esp_crt_bundle_attach;
  c.buffer_size = 4096;
  c.buffer_size_tx = 2048;
  c.user_agent = "Komi/1.0";
  c.keep_alive_enable = false;
  c.method = strcmp(methode, "POST") == 0 ? HTTP_METHOD_POST : HTTP_METHOD_GET;
  esp_http_client_handle_t h = esp_http_client_init(&c);
  if (!h) return 0;
  if (typeContenu) esp_http_client_set_header(h, "Content-Type", typeContenu);
  if (avecCode && R.code.length()) esp_http_client_set_header(h, "X-Nexxus-Code", R.code.c_str());
  int code = 0;
  esp_err_t err = esp_http_client_open(h, corps ? n : 0);
  if (err != ESP_OK) erreurReseau = String(esp_err_to_name(err)) + (heureOk() ? "" : ", heure pas encore réglée");
  if (err == ESP_OK) {
    bool ok = true;
    size_t envoye = 0;
    while (corps && envoye < n) {
      int k = esp_http_client_write(h, (const char *)corps + envoye, std::min<size_t>(4096, n - envoye));
      if (k <= 0) { ok = false; break; }
      envoye += k;
    }
    if (ok && esp_http_client_fetch_headers(h) >= 0) {
      code = esp_http_client_get_status_code(h);
      uint8_t *morceau = (uint8_t *)malloc(4096);
      while (morceau) {
        int k = esp_http_client_read(h, (char *)morceau, 4096);
        if (k <= 0) break;
        if (!sortie.ajouter(morceau, k)) break;
        if (sortie.n > 3 * 1024 * 1024) break;
      }
      free(morceau);
    }
  }
  esp_http_client_close(h);
  esp_http_client_cleanup(h);
  return code;
}

int relais(const char *action, const char *methode, const char *typeContenu, const uint8_t *corps, size_t n, Tampon &sortie,
           int delaiMs, const String &suite) {
  if (!R.serveur.length()) return -1;
  String url = R.serveur + (R.serveur.indexOf('?') >= 0 ? "&a=" : "?a=") + action + suite;
  return requete(url, methode, typeContenu, corps, n, sortie, delaiMs, true);
}

// ---------------------------------------------------------------- voie rapide
// Pendant une conversation, le boîtier enchaîne : ta voix → la réponse → sa voix (une ou plusieurs phrases).
// Rouvrir une connexion sécurisée coûte environ une demi-seconde à chaque fois sur l'ESP32 : on garde donc
// UNE connexion au relais ouverte pour ces appels-là (esp_http_client_perform la réutilise d'un appel à l'autre),
// et on la rouvre seulement si le serveur l'a fermée.
static esp_http_client_handle_t voie = nullptr;
static String voieServeur;
static uint32_t voieDernier = 0;
static SemaphoreHandle_t voieVerrou = nullptr;

static esp_err_t voieEvenement(esp_http_client_event_t *e) {
  if (e->event_id == HTTP_EVENT_ON_DATA && e->user_data && e->data_len > 0) {
    Tampon *t = (Tampon *)e->user_data;
    if (t->n < 3 * 1024 * 1024) t->ajouter((const uint8_t *)e->data, e->data_len);
  }
  return ESP_OK;
}
static void voieFermer() {
  if (voie) { esp_http_client_cleanup(voie); voie = nullptr; }
  voieDernier = 0;
}

static int voieEssai(const String &url, const char *methode, const char *typeContenu, const uint8_t *corps, size_t n,
                     Tampon &sortie, int delaiMs) {
  sortie.liberer();
  if (!voie) {
    if (!assezDeMemoire(6000)) return 0;
    esp_http_client_config_t c = {};
    c.url = url.c_str();
    c.timeout_ms = delaiMs;
    c.crt_bundle_attach = esp_crt_bundle_attach;
    c.buffer_size = 4096;
    c.buffer_size_tx = 2048;
    c.user_agent = "Komi/1.2";
    c.keep_alive_enable = true;
    c.event_handler = voieEvenement;
    voie = esp_http_client_init(&c);
    if (!voie) return 0;
    voieServeur = R.serveur;
  } else {
    esp_http_client_set_url(voie, url.c_str());
    esp_http_client_set_timeout_ms(voie, delaiMs);
  }
  esp_http_client_set_user_data(voie, &sortie);
  bool post = strcmp(methode, "POST") == 0;
  esp_http_client_set_method(voie, post ? HTTP_METHOD_POST : HTTP_METHOD_GET);
  if (typeContenu) esp_http_client_set_header(voie, "Content-Type", typeContenu);
  else esp_http_client_delete_header(voie, "Content-Type");
  if (R.code.length()) esp_http_client_set_header(voie, "X-Nexxus-Code", R.code.c_str());
  esp_http_client_set_post_field(voie, post && corps ? (const char *)corps : nullptr, post && corps ? (int)n : 0);
  esp_err_t err = esp_http_client_perform(voie);
  esp_http_client_set_user_data(voie, nullptr);
  esp_http_client_set_post_field(voie, nullptr, 0);   // le corps appartient à l'appelant : on ne le garde pas
  if (err != ESP_OK) { erreurReseau = String(esp_err_to_name(err)) + (heureOk() ? "" : ", heure pas encore réglée"); voieFermer(); return 0; }
  voieDernier = millis();
  return esp_http_client_get_status_code(voie);
}

int relaisRapide(const char *action, const char *methode, const char *typeContenu, const uint8_t *corps, size_t n, Tampon &sortie,
                 int delaiMs, const String &suite) {
  if (!R.serveur.length()) return -1;
  if (!voieVerrou) voieVerrou = xSemaphoreCreateMutex();
  xSemaphoreTake(voieVerrou, portMAX_DELAY);
  if (WiFi.status() != WL_CONNECTED) { erreurReseau = "pas de Wi-Fi"; voieFermer(); xSemaphoreGive(voieVerrou); return 0; }
  attendreHeure();
  String url = R.serveur + (R.serveur.indexOf('?') >= 0 ? "&a=" : "?a=") + action + suite;
  // adresse du relais changée, ou connexion inactive depuis un moment (les serveurs la ferment après quelques secondes)
  if (voie && (voieServeur != R.serveur || millis() - voieDernier > 4000)) voieFermer();
  bool reutilisee = voie != nullptr;
  uint32_t debut = millis();
  int code = voieEssai(url, methode, typeContenu, corps, n, sortie, delaiMs);
  // échec immédiat sur une connexion réutilisée = le serveur l'avait fermée : on réessaie une fois avec une neuve.
  // (un échec lent, comme un délai dépassé, n'est pas réessayé : la question ne doit pas partir deux fois)
  if (code == 0 && reutilisee && millis() - debut < 2500 && WiFi.status() == WL_CONNECTED)
    code = voieEssai(url, methode, typeContenu, corps, n, sortie, delaiMs);
  xSemaphoreGive(voieVerrou);
  return code;
}

// une conversation finie laisse la connexion au relais ouverte (~40 Ko de mémoire interne) : on la ferme après 5 s de calme
void relaisRangement() {
  if (!voieVerrou || !voie) return;
  if (xSemaphoreTake(voieVerrou, 0) != pdTRUE) return;
  if (voie && millis() - voieDernier > 5000) voieFermer();
  xSemaphoreGive(voieVerrou);
}
