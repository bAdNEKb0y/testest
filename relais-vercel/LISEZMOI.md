# Relais Komi sur Vercel

Ce dossier est déployé automatiquement par Vercel à chaque mise à jour du dépôt.
`api/relay.php` est le même relais que pour un hébergement classique.

Adresse à mettre dans le boîtier : `https://<ton-projet>.vercel.app/relay.php`

## Clés : il n'y en a presque plus

**Voix et écoute : calculées sur Vercel même** (`api/voix.py`), sans clé, sans compte, sans carte :

- **Voix** : Piper, voix françaises `fr_FR-siwis-medium` (féminine) et `fr_FR-tom-medium` (masculine, choisie si la voix réglée est Rémy ou Henri).
- **Écoute** : Vosk (`vosk-model-small-fr-0.22`). Pour une écoute plus précise, crée une clé **gratuite et sans carte**
  sur console.groq.com et mets-la dans `GROQ_KEY` : le relais utilise alors Whisper chez Groq, et Vosk seulement en secours.
- Les modèles (≈ 100 Mo) sont téléchargés au premier appel : la toute première phrase peut prendre quelques secondes de plus.
- Il faut que `CODE_APPAREIL` soit réglé : il sert aussi à protéger `api/voix.py`.

**Cerveau** : passerelle d'IA de Vercel (AI Gateway), sans clé. Vercel demande d'ajouter une carte dans l'onglet
AI Gateway pour l'activer. Claude n'est pas dans l'offre gratuite : sans crédits achetés, le relais bascule tout seul
sur un modèle gratuit (`nvidia/nemotron-3.5-lightning-free`). Avec un abonnement Claude **Max ou Team**, les crédits d'API
inclus (claude.ai → Réglages → Facturation → « API credits ») donnent une clé à mettre dans `ANTHROPIC_KEY`.

Vérification sans rien déverrouiller : `https://<ton-projet>.vercel.app/relay.php?a=sante` (aucun secret affiché ;
un vrai essai voix → écoute toutes les 10 minutes au plus).

## Réglages (Vercel → projet → Settings → Environment Variables)

| Variable | À quoi ça sert |
|---|---|
| `CODE_APPAREIL` | code du boîtier, 12 caractères ou plus — **la seule obligatoire** |
| `PHRASE_SECRETE` | phrase pour déverrouiller la page web |
| `ANTHROPIC_KEY` | facultatif : ta propre clé d'API Claude (`sk-ant-api03-…`), prioritaire sur la passerelle |
| `GROQ_KEY` | facultatif : écoute plus précise (Whisper chez Groq, gratuit sans carte) |
| `GROQ_CERVEAU_KEY` | facultatif : cerveau de secours chez Groq quand Claude n'est pas disponible (sinon `GROQ_KEY` sert aussi pour ça) |
| `MODELE_GROQ` | facultatif : modèle Groq du cerveau de secours (`openai/gpt-oss-20b` par défaut : petit, rapide, offre gratuite) |
| `AZURE_KEY`, `AZURE_REGION` | facultatif : Azure à la place (prioritaire s'il est rempli) |
| `VOIX_LOCALE` | `0` pour couper la voix et l'écoute calculées sur Vercel |
| `MODELE_SECOURS`, `VOIX_PASSERELLE`, `ECOUTE_PASSERELLE` | facultatif : autres modèles de la passerelle |
| `SPOTIFY_ID`, `SPOTIFY_SECRET`, `PRIM_KEY`, `LAPOSTE_KEY`, `TMDB_KEY` | facultatifs |
| `TON_PRENOM`, `TA_VILLE`, `QUOTA_JOUR` | facultatifs |

## Stockage

Branche une base **Upstash Redis** (Vercel → Storage → Upstash → Redis, offre gratuite) et relie-la au projet :
les variables `KV_REST_API_URL` et `KV_REST_API_TOKEN` sont ajoutées toutes seules.
Sans elle, l'agenda, les rappels, les souvenirs et Spotify s'effaceraient régulièrement.

Après avoir changé une variable, redéploie (Deployments → … → Redeploy).

Limite sur Vercel : les cartes de trajet dessinées ne sont pas disponibles (pas d'extension d'images GD).
Les autres images passent par images.weserv.nl.
