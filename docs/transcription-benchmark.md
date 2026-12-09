# Benchmark de transcription Whisper.cpp

Le job `TranscribeVideo` utilise le modèle `ggml-small.bin` sur CPU, après extraction
de l'audio en WAV mono 16 kHz par ffmpeg. Chaque vidéo est traitée par un seul
worker sur la file `transcription`.

## Méthode et environnement

Le benchmark courant est mesuré depuis la création des lignes de morceaux jusqu'à la
finalisation du WebVTT et des segments. Il inclut l'attente des jobs dans la file et le
traitement Whisper ; il exclut le téléchargement de la vidéo source et la préparation
des fichiers audio. Le ratio est `transcription_seconds / video_seconds`.

Chaque morceau journalise `whisper_seconds`, qui mesure uniquement l'appel à
whisper.cpp. À la fin, l'événement `video transcription completed` journalise
`video_seconds`, `transcription_seconds`, `ratio` et `segment_count`.

## Résultats

**Aucune mesure représentative du workflow actuel n'est disponible.** La machine locale
de l'auteure ne permet pas de produire un benchmark suffisamment fiable. La mesure doit
être réalisée sur le VPS de production par un membre de l'équipe qui y a accès.

Les anciennes mesures locales (deux vidéos de 50 secondes, modèle `ggml-small.bin`,
4 threads, Intel Core i5-8250U x86) correspondent à l'ancienne exécution monolithique,
pas au traitement actuel en morceaux de 2 minutes. Elles ne sont pas un benchmark
valide pour la configuration de production ARM à 2 threads / 2 CPU et ne doivent pas
être utilisées pour en déduire le temps de traitement.

## Traitement des vidéos longues

Il n'y a pas de durée maximale imposée par la transcription. L'audio est découpé
techniquement en morceaux indépendants de **2 minutes**. Chaque morceau dispose de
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
   `docker compose -f compose.prod.yml logs --since=2h queue-transcription | grep -E 'video transcription chunk Whisper attempt|video transcription completed'`.
   Les événements par morceau contiennent `whisper_seconds` et `chunk_index` ;
   l'événement final contient `video_seconds`, `transcription_seconds` et `ratio`.
5. Répéter idéalement trois fois chaque durée et calculer la médiane des ratios.
   Pour convertir un ratio en durée estimée par heure de vidéo : `ratio × 3600` secondes.

Ne pas présenter une projection locale comme une mesure VPS. Conserver les sorties
anonymisées des logs, les caractéristiques matérielles et les médianes dans cette
section lors de la mesure de production.

## Mesure de production à compléter

Le VPS de production n'a pas encore été mesuré : l'auteure de cette branche n'y a pas
accès. La procédure ci-dessus permet à un membre de l'équipe disposant de cet accès de
compléter la validation sans modifier le code.
