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
variations de débit, de contenu ou de charge sur une longue vidéo.

## Mesure de production à compléter

Le VPS de production n'a pas été mesuré. Avant de conclure sur sa capacité, mesurer
des vidéos représentatives de 5, 15 et 60 minutes, avec un seul worker actif, idéalement
trois exécutions par durée et la médiane. Relever le modèle CPU, la RAM disponible,
le nombre de threads et la charge système. La durée du job et son ratio sont également
écrits dans le journal Laravel (`video_seconds`, `transcription_seconds`, `ratio`).
