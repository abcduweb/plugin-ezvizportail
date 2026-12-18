#!/bin/bash
# Installation des dépendances du plugin Ezviz Portail.
# Crée resources/venv avec Python >= 3.12 (requis par pyezvizapi) :
#  - Python système si assez récent ;
#  - sinon Python 3.12 autonome téléchargé via « uv ».
# Nécessite un système 64 bits et un accès Internet (PyPI, GitHub).

PROGRESS_FILE="$1"
HERE="$(cd "$(dirname "$0")" && pwd)"
VENV="$HERE/venv"
UV_HOME="$HERE/.uv"
PACKAGE='pyezvizapi>=2.9.1,<3'

progress() {
	[ -n "$PROGRESS_FILE" ] && echo "$1" > "$PROGRESS_FILE"
}

fail() {
	echo "*** ERREUR : $1"
	progress 100
	[ -n "$PROGRESS_FILE" ] && rm -f "$PROGRESS_FILE"
	exit 1
}

SUDO=""
if [ "$(id -u)" != "0" ]; then
	SUDO="sudo -n"
fi

echo "== Installation des dépendances Ezviz Portail =="
date
progress 0

if [ "$(uname -m)" = "armv7l" ] || [ "$(getconf LONG_BIT 2>/dev/null)" = "32" ]; then
	echo "*** Système 32 bits détecté : pyezvizapi (cryptographie) ne s'installera probablement pas."
	echo "*** Utilisez un système 64 bits (Raspberry Pi OS 64 bits, Debian 12 arm64/amd64)."
fi

echo "-- Paquets système"
progress 10
$SUDO apt-get update -y
progress 20
$SUDO apt-get install -y python3 python3-venv python3-pip ca-certificates curl ffmpeg \
	|| fail "installation des paquets système impossible (sudo/apt)."
command -v ffmpeg >/dev/null 2>&1 || fail "ffmpeg introuvable après installation (nécessaire pour la vidéo)."

# Environnement Python déjà fonctionnel : simple mise à jour de la librairie.
if [ -x "$VENV/bin/python" ] && "$VENV/bin/python" "$HERE/ezviz_bridge.py" selftest < /dev/null >/dev/null 2>&1; then
	echo "-- Environnement Python existant valide : mise à jour de pyezvizapi"
	progress 60
	if [ -x "$VENV/bin/pip" ]; then
		"$VENV/bin/pip" install --upgrade "$PACKAGE" || echo "*** Mise à jour de pyezvizapi impossible, version actuelle conservée."
	elif command -v uv >/dev/null 2>&1; then
		uv pip install --python "$VENV/bin/python" --upgrade "$PACKAGE" || true
	else
		echo "-- pip absent du venv (créé par uv) : version actuelle conservée."
	fi
	progress 90
	echo "-- Vérification"
	"$VENV/bin/python" "$HERE/ezviz_bridge.py" selftest < /dev/null || fail "la vérification finale a échoué."
	progress 100
	[ -n "$PROGRESS_FILE" ] && rm -f "$PROGRESS_FILE"
	echo "== Dépendances installées =="
	exit 0
fi

rm -rf "$VENV" "$UV_HOME"
progress 35

if python3 -c 'import sys; sys.exit(0 if sys.version_info >= (3, 12) else 1)'; then
	echo "-- Python système $(python3 --version) suffisant"
	python3 -m venv "$VENV" || fail "création du venv impossible."
	progress 55
	"$VENV/bin/python" -m pip install --upgrade pip || fail "mise à jour de pip impossible."
	progress 70
	"$VENV/bin/python" -m pip install "$PACKAGE" || fail "installation de pyezvizapi impossible."
else
	echo "-- Python système $(python3 --version) trop ancien : installation de Python 3.12 via uv"
	python3 -m venv "$UV_HOME" || fail "création du venv d'amorçage impossible."
	progress 45
	"$UV_HOME/bin/python" -m pip install --upgrade pip uv || fail "installation de uv impossible."
	progress 55
	UV_PYTHON_INSTALL_DIR="$HERE/.python" "$UV_HOME/bin/uv" venv --python 3.12 "$VENV" \
		|| fail "téléchargement de Python 3.12 impossible (accès GitHub ? système 64 bits ?)."
	progress 70
	"$UV_HOME/bin/uv" pip install --python "$VENV/bin/python" "$PACKAGE" \
		|| fail "installation de pyezvizapi impossible."
fi

progress 90
echo "-- Vérification"
"$VENV/bin/python" "$HERE/ezviz_bridge.py" selftest < /dev/null || fail "la vérification finale a échoué."

rm -rf "$UV_HOME"
progress 100
[ -n "$PROGRESS_FILE" ] && rm -f "$PROGRESS_FILE"
echo "== Dépendances installées =="
exit 0
