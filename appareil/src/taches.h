// Nexxus — tâches dont la pile va dans la PSRAM (8 Mo) au lieu de la mémoire interne (~300 Ko, partagée avec
// le Wi-Fi, les connexions sécurisées et l'écran). Réservé aux tâches qui n'écrivent JAMAIS dans la flash
// (pas de Preferences, pas de sauverReglages) : une écriture flash coupe l'accès à la PSRAM.
#pragma once
#include <Arduino.h>
#include <esp_heap_caps.h>

inline bool tachePsram(TaskFunction_t f, const char *nom, uint32_t pile, void *arg, UBaseType_t prio, BaseType_t coeur) {
  StackType_t *s = (StackType_t *)heap_caps_malloc(pile, MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT);
  StaticTask_t *tcb = (StaticTask_t *)heap_caps_malloc(sizeof(StaticTask_t), MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT);
  if (s && tcb && xTaskCreateStaticPinnedToCore(f, nom, pile, arg, prio, s, tcb, coeur)) return true;
  free(s);
  free(tcb);
  return xTaskCreatePinnedToCore(f, nom, pile, arg, prio, nullptr, coeur) == pdPASS;   // repli : mémoire interne
}

inline uint32_t memoireInterne() { return heap_caps_get_free_size(MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT); }
inline uint32_t blocInterne() { return heap_caps_get_largest_free_block(MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT); }
