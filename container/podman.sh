#!/bin/sh
# Raccourcis pour tester le registre avec Podman.
#   ./container/podman.sh up       construit l'image et lance le conteneur (http://localhost:8080)
#   ./container/podman.sh dev      idem, mais le code est lu depuis votre dossier : vos modifications sont visibles sans reconstruire
#   ./container/podman.sh logs     affiche les journaux Apache/PHP
#   ./container/podman.sh down     arrête et supprime le conteneur (les données sont conservées)
#   ./container/podman.sh reset    supprime aussi les données (base SQLite) pour repartir de zéro
set -e
cd "$(dirname "$0")/.."
NAME=aviron
PORT="${PORT:-8080}"

case "${1:-up}" in
  up)
    podman build -t "$NAME" .
    podman rm -f "$NAME" >/dev/null 2>&1 || true
    podman run -d --name "$NAME" -p "$PORT:80" -v aviron-data:/var/www/html/data "$NAME"
    echo "Registre disponible sur http://localhost:$PORT  (première fois : http://localhost:$PORT/install.php)"
    ;;
  dev)
    podman build -t "$NAME" .
    podman rm -f "$NAME" >/dev/null 2>&1 || true
    podman run -d --name "$NAME" -p "$PORT:80" \
      -v "$PWD:/var/www/html:ro" \
      -v aviron-data:/var/www/html/data \
      "$NAME"
    echo "Mode développement sur http://localhost:$PORT : rechargez la page après chaque modification."
    ;;
  logs)  podman logs -f "$NAME" ;;
  down)  podman rm -f "$NAME" ;;
  reset)
    podman rm -f "$NAME" >/dev/null 2>&1 || true
    podman volume rm -f aviron-data
    echo "Conteneur et données supprimés."
    ;;
  *) echo "Usage : $0 {up|dev|logs|down|reset}"; exit 1 ;;
esac
