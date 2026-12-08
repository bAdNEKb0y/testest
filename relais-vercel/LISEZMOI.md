# Relais Komi sur Vercel

Ce dossier est déployé automatiquement par Vercel à chaque mise à jour du dépôt.
`api/relay.php` est le même relais que pour un hébergement classique.

Adresse à mettre dans le boîtier : `https://<ton-projet>.vercel.app/relay.php`

## Clés : il n'y en a presque plus

Sur Vercel, le relais passe par la **passerelle d'IA de Vercel** (AI Gateway). Le projet s'identifie tout seul,
donc **ni clé Anthropic ni clé Azure à chercher** :

- **Voix et écoute** : modèles gratuits de la passerelle (`fish-audio/s3-pro-free` et `fish-audio/transcribe-2-pro`).
- **Cerveau** : Claude Haiku 5.5 si ton compte Vercel y a droit (crédits AI Gateway). Sinon, le relais bascule tout seul
  sur un modèle gratuit (`nvidia/nemotron-3.5-lightning-free`) : moins malin que Claude, sans recherche web,
  et le fournisseur peut garder les questions pour améliorer son modèle.
- **Abonnement Claude Max ou Team** : il inclut des crédits d'API chaque mois (claude.ai → Réglages → Facturation → « API credits »,
  à lier à une organisation de la Console). Crée une clé d'API dans cette organisation et mets-la dans `ANTHROPIC_KEY` :
  Claude répond alors avec ces crédits inclus. L'offre Pro n'y a pas droit.

Si la page « Diagnostic » dit que le jeton est refusé : Vercel → projet → Settings → Security →
active « Secure backend access with OIDC federation », puis redéploie. Ouvre aussi une fois l'onglet « AI Gateway » du compte.

## Réglages (Vercel → projet → Settings → Environment Variables)

| Variable | À quoi ça sert |
|---|---|
| `CODE_APPAREIL` | code du boîtier, 12 caractères ou plus — **la seule obligatoire** |
| `PHRASE_SECRETE` | phrase pour déverrouiller la page web |
| `ANTHROPIC_KEY` | facultatif : ta propre clé d'API Claude (`sk-ant-api03-…`), prioritaire sur la passerelle |
| `AZURE_KEY`, `AZURE_REGION` | facultatif : voix Azure à la place de la voix gratuite |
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
