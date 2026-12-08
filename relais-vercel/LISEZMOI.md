# Relais Komi sur Vercel

Ce dossier est déployé automatiquement par Vercel à chaque mise à jour du dépôt.
`api/relay.php` est le même relais que pour un hébergement classique.

Adresse à mettre dans le boîtier : `https://<ton-projet>.vercel.app/relay.php`

## Réglages (Vercel → projet → Settings → Environment Variables)

| Variable | À quoi ça sert |
|---|---|
| `ANTHROPIC_KEY` | clé d'API Claude (commence par `sk-ant-api03-`) — obligatoire |
| `AZURE_KEY`, `AZURE_REGION` | voix et écoute (Azure Speech, offre gratuite F0) — obligatoire |
| `CODE_APPAREIL` | code du boîtier, 12 caractères ou plus — obligatoire |
| `PHRASE_SECRETE` | phrase pour déverrouiller la page web |
| `SPOTIFY_ID`, `SPOTIFY_SECRET`, `PRIM_KEY`, `LAPOSTE_KEY`, `TMDB_KEY` | facultatifs |
| `TON_PRENOM`, `TA_VILLE`, `QUOTA_JOUR` | facultatifs |

## Stockage

Branche une base **Upstash Redis** (Vercel → Storage → Upstash → Redis, offre gratuite) et relie-la au projet :
les variables `KV_REST_API_URL` et `KV_REST_API_TOKEN` sont ajoutées toutes seules.
Sans elle, l'agenda, les rappels, les souvenirs et Spotify s'effaceraient régulièrement.

Après avoir changé une variable, redéploie (Deployments → … → Redeploy).

Limite sur Vercel : les cartes de trajet dessinées ne sont pas disponibles (pas d'extension d'images GD).
Les autres images passent par images.weserv.nl.
