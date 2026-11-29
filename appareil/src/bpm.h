// Komi — détecteur de tempo (BPM) pour la musique entendue par les micros
#pragma once
#include <math.h>
#include <algorithm>
// détecteur de tempo : enveloppe d'énergie à 100 Hz (trames de 10 ms), montées d'énergie, autocorrélation entre 60 et 200 BPM
struct DetecteurBpm {
  static const int NE = 600;          // 6 s d'enveloppe
  float env[NE]; int n = 0, pos = 0;
  float precedent = 0;
  void ajouterTrame(const float *x, int k) {   // k échantillons à 16 kHz = une trame
    double e = 0; for (int i = 0; i < k; i++) e += x[i] * x[i];
    float v = logf(1e-6f + (float)(e / k));
    float monte = v - precedent; precedent = v;
    env[pos] = monte > 0 ? monte : 0; pos = (pos + 1) % NE; if (n < NE) n++;
  }
  // renvoie le tempo (0 si incertain) et une confiance 0..1
  float tempo(float &confiance, float &phase) {
    confiance = 0; phase = 0;
    if (n < 300) return 0;
    static float o[NE]; float moy = 0;
    for (int i = 0; i < n; i++) { o[i] = env[(pos - n + i + NE) % NE]; moy += o[i]; }
    moy /= n; for (int i = 0; i < n; i++) o[i] -= moy;
    double e0 = 0; for (int i = 0; i < n; i++) e0 += o[i] * o[i];
    if (e0 < 1e-6) return 0;
    float meilleur = -1e9f; int lagB = 0; static float ac[121];
    for (int lag = 30; lag <= 100; lag++) {            // 200 à 60 BPM
      double s = 0; for (int i = lag; i < n; i++) s += o[i] * o[i - lag];
      ac[lag - 30] = s / e0;
    }
    for (int lag = 30; lag <= 100; lag++) {
      float bpm = 6000.f / lag;
      float poids = expf(-0.5f * powf(log2f(bpm / 115.f) / 0.9f, 2));   // préfère les tempos courants (autour de 115)
      float v = ac[lag - 30];
      if (lag * 2 <= 100) v += 0.5f * ac[lag * 2 - 30];                 // le double du battement confirme
      v *= poids;
      if (v > meilleur) { meilleur = v; lagB = lag; }
    }
    if (lagB <= 30 || lagB >= 100) { confiance = std::max(0.f, ac[lagB - 30]); return 6000.f / lagB; }
    float a = ac[lagB - 31], b = ac[lagB - 30], c = ac[lagB - 29], den = a - 2 * b + c;
    float lf = lagB + (fabsf(den) > 1e-6f ? 0.5f * (a - c) / den : 0);
    confiance = std::min(1.f, std::max(0.f, b * 2.5f));
    // phase : où tombe le temps dans la dernière période
    double meilleurP = -1; int pB = 0;
    for (int p = 0; p < lagB; p++) { double s = 0; for (int i = n - 1 - p; i >= 0; i -= lagB) s += o[i]; if (s > meilleurP) { meilleurP = s; pB = p; } }
    phase = pB / (float)lagB;   // en périodes depuis la fin
    return 6000.f / lf;
  }
};
