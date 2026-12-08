# Benchmark de transcription Whisper.cpp

Le job `TranscribeVideo` utilise le modèle `ggml-small.bin` sur CPU, après extraction
de l'audio en WAV mono 16 kHz par ffmpeg. Chaque vidéo est traitée par un seul
worker sur la file `transcription`.

## Méthode et environnement

Le temps est mesuré depuis le début du job jusqu'à la fin de l'écriture des segments
et du WebVTT. Il couvre donc le téléchargement de la source, ffprobe, l'extraction
audio, Whisper, la persistance et l'envoi du sous-titre — pas uniquement l'inférence
du modèle. Le ratio est le temps total du job divisé par la durée vidéo. La projection
pour une heure est une normalisation linéaire de ce ratio, pas une mesure sur une
vidéo d'une heure.

Les mesures ci-dessous ont été réalisées localement avec le modèle `ggml-small.bin`,
4 threads Whisper, sur un Intel Core i5-8250U (4 cœurs / 8 processeurs logiques) et
environ 7,5 Gio de RAM. Chaque échantillon ne dure que 50 secondes et a été exécuté
une fois : ces chiffres sont indicatifs et ne représentent pas un benchmark de charge
ou de production.

## Résultats locaux

| Échantillon | Durée vidéo | Temps total observé | Ratio job/vidéo | Projection pour 1 h de vidéo |
|---|---:|---:|---:|---:|
| A | 50 s | 286,963 s | 5,739× | 20 661 s (5 h 44 min) |
| B | 50 s | 276,691 s | 5,534× | 19 922 s (5 h 32 min) |
| Moyenne des deux échantillons | 50 s | 281,827 s | 5,637× | 20 292 s (5 h 38 min) |

Les deux transcriptions ont produit 7 segments chacune. La moyenne indique environ
5 h 38 min de traitement par heure de vidéo sur cette machine. Elle ne doit pas être
extrapolée comme une garantie : les échantillons courts ne représentent pas les
variations de débit, de contenu ou de charge sur une longue vidéo. Le benchmark a été
fait avec 4 threads sur x86 ; la production est un VPS ARM 4 vCPU et le worker utilise
2 threads avec une limite CPU de 2.0. Ces chiffres ne prédisent donc pas les performances
sur le VPS.

## Traitement des vidéos longues

Il n'y a pas de durée maximale imposée par la transcription. L'audio est découpé
techniquement en morceaux indépendants de **5 minutes**. Chaque morceau dispose de
son propre job, timeout et tentatives : un échec ne relance pas les morceaux déjà
terminés. Les timestamps locaux de Whisper sont décalés de la position réelle du
morceau dans la vidéo. Le WebVTT final n'est publié qu'après la réussite de tous les
morceaux. Le worker utilise 2 threads et est limité à 2 CPU en production.

La durée totale reste naturellement soumise à l'espace disque disponible, à la durée
de vie des workers, à la disponibilité du stockage et au temps global de traitement.

## Procédure de mesure sur le VPS

Cette mesure nécessite un accès au VPS et doit être faite après déploiement de cette
branche. Elle n'a pas été simulée ni extrapolée à partir des résultats locaux.

1. Vérifier qu'un seul worker de transcription tourne :
   `docker compose -f compose.prod.yml ps queue-transcription`.
2. Relever le CPU et la mémoire du VPS (`lscpu`, `free -h`) ainsi que la valeur de
   `WHISPER_THREADS` et le modèle utilisé (`WHISPER_MODEL`).
3. Depuis l'interface, faire transcoder des vidéos représentatives d'environ 5, 15 et
   60 minutes. Attendre la fin de chaque job avant de lancer l'échantillon suivant.
4. Récupérer les mesures du worker :
   `docker compose -f compose.prod.yml logs --since=2h queue-transcription | grep 'video transcription benchmark'`.
   Chaque entrée contient `video_seconds`, `transcription_seconds` et `ratio`.
5. Répéter idéalement trois fois chaque durée et calculer la médiane des ratios.
   Pour convertir un ratio en durée estimée par heure de vidéo : `ratio × 3600` secondes.

Ne pas présenter une projection locale comme une mesure VPS. Conserver les sorties
anonymisées des logs, les caractéristiques matérielles et les médianes dans cette
section lors de la mesure de production.

## Mesure de production à compléter

Le VPS de production n'a pas été mesuré car l'accès au serveur n'est pas disponible
pour l'auteure de cette branche. Les mesures locales ci-dessus documentent le coût
CPU de Whisper ; la procédure ci-dessus permet à un membre de l'équipe ayant accès au
VPS de compléter la validation de production sans modifier le code.
