#!/usr/bin/env python3
"""Démon du plugin Jeedom « Ezviz Portail ».

Il garde UNE session Ezviz ouverte pour tout le plugin et assure :
  * l'ouverture / le verrouillage des relais et la capture photo (API locale) ;
  * la détection des appels (sonnette), des passages et des ouvertures, par
    notifications push Ezviz (instantanées) et par sondage de l'historique ;
  * le téléchargement des photos des événements ;
  * la vidéo en direct de la platine (flux cloud Ezviz) en MPEG-TS et en MJPEG.

Jeedom le pilote ainsi :
  * au démarrage, le démon demande sa configuration au callback PHP ;
  * il renvoie au callback les événements, le jeton rafraîchi et son état ;
  * PHP appelle l'API HTTP locale du démon (127.0.0.1 uniquement, clé API).

Aucun mot de passe ni jeton n'est écrit dans les logs.
"""

from __future__ import annotations

import argparse
from collections import deque
from datetime import datetime
import http.server
import json
import logging
import os
import queue
import signal
import socketserver
import subprocess
import sys
import threading
import time
from typing import Any
import urllib.parse
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
if HERE not in sys.path:
    sys.path.insert(0, HERE)

import ezviz_bridge as bridge  # noqa: E402  (même dossier)

LOG = logging.getLogger("ezvizd")

RING_CODES = {2701}
UNLOCK_CODES = {10242, 10243}
METHODS = {
    "ezviz app": "appli Ezviz",
    "card": "badge",
    "monitor": "moniteur",
    "password": "code",
    "fingerprint": "empreinte",
}
DEDUP_SECONDS = 45


# --------------------------------------------------------------------------- #
# Outils
# --------------------------------------------------------------------------- #
def to_int(value: Any) -> int | None:
    if isinstance(value, bool):
        return None
    if isinstance(value, int):
        return value
    if isinstance(value, str) and value.strip().lstrip("-").isdigit():
        try:
            return int(value.strip())
        except ValueError:
            return None
    return None


def event_epoch(item: dict[str, Any]) -> float:
    """Horodatage (secondes) d'un événement Ezviz, à défaut l'heure actuelle."""
    ext = item.get("ext") if isinstance(item.get("ext"), dict) else {}
    for value in (item.get("alarmStartTime"), item.get("time"), ext.get("time"), ext.get("alarmStartTime")):
        number = to_int(value)
        if number and number > 0:
            return number / 1000 if number >= 10**12 else float(number)
        if isinstance(value, str) and value.strip():
            text = value.strip().replace("+", " ").replace("T", " ")
            for fmt in ("%Y-%m-%d %H:%M:%S", "%Y-%m-%d %H:%M:%S.%f"):
                try:
                    return datetime.strptime(text[:26], fmt).timestamp()  # heure locale
                except ValueError:
                    continue
    text = item.get("alarmStartTimeStr")
    if isinstance(text, str):
        try:
            return datetime.strptime(text.strip(), "%Y-%m-%d %H:%M:%S").timestamp()
        except ValueError:
            pass
    return time.time()


def classify(item: dict[str, Any]) -> tuple[str, int | None, str]:
    """Renvoie (type, code, libellé) : ring, unlock, motion ou other."""
    ext = item.get("ext") if isinstance(item.get("ext"), dict) else {}
    code = to_int(item.get("alarmType", ext.get("alert_type_code", ext.get("alarmType"))))
    sub = to_int(item.get("subType", ext.get("subType")))
    name = str(item.get("sampleName") or item.get("alarmName") or item.get("title") or ext.get("alarm_name") or "")
    lowered = name.lower()
    if code in RING_CODES or ((code in (None, 0)) and sub in RING_CODES) or "call" in lowered or "ring" in lowered:
        return "ring", code or 2701, name
    if code in UNLOCK_CODES or "open the" in lowered or "unlock" in lowered:
        return "unlock", code, name
    if code is not None and 10000 <= code < 10200 or any(
        word in lowered for word in ("detect", "motion", "human", "person", "pir")
    ):
        return "motion", code, name
    return "other", code, name


def method_label(item: dict[str, Any]) -> str:
    ext = item.get("ext") if isinstance(item.get("ext"), dict) else {}
    raw = str(item.get("customerType") or ext.get("customerType") or "").strip()
    return METHODS.get(raw.lower(), raw)


def relay_of(code: int | None, name: str) -> str:
    lowered = name.lower()
    if code == 10243 or "gate" in lowered:
        return "gate"
    if code == 10242 or "door" in lowered or "lock" in lowered:
        return "door"
    return "gate"


def atomic_write(path: str, data: bytes) -> None:
    tmp = f"{path}.tmp{os.getpid()}"
    with open(tmp, "wb") as stream:
        stream.write(data)
    os.chmod(tmp, 0o640)
    os.replace(tmp, path)


def is_jpeg(data: bytes | None) -> bool:
    return bool(data) and data[:3] == b"\xff\xd8\xff"


# --------------------------------------------------------------------------- #
# Dialogue avec Jeedom
# --------------------------------------------------------------------------- #
class Jeedom:
    def __init__(self, url: str, apikey: str) -> None:
        self.url = url
        self.apikey = apikey
        # Jamais de proxy pour le callback local.
        self._opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))

    def send(self, payload: dict[str, Any], timeout: float = 15) -> dict[str, Any]:
        separator = "&" if "?" in self.url else "?"
        url = f"{self.url}{separator}apikey={urllib.parse.quote(self.apikey)}"
        request = urllib.request.Request(
            url,
            data=json.dumps(payload, ensure_ascii=False).encode("utf-8"),
            headers={"Content-Type": "application/json"},
            method="POST",
        )
        with self._opener.open(request, timeout=timeout) as response:
            body = response.read()
        if not body:
            return {}
        data = json.loads(body.decode("utf-8"))
        return data if isinstance(data, dict) else {}

    def notify(self, payload: dict[str, Any]) -> None:
        try:
            self.send(payload)
        except Exception as err:  # noqa: BLE001
            LOG.error("Callback Jeedom en échec (%s) : %s", payload.get("action"), err)


# --------------------------------------------------------------------------- #
# Session Ezviz partagée
# --------------------------------------------------------------------------- #
class Session:
    def __init__(self, cfg: dict[str, Any], jeedom: Jeedom, datadir: str) -> None:
        from pyezvizapi import EzvizClient

        self.cfg = cfg
        self.jeedom = jeedom
        self.datadir = datadir
        self.lock = threading.RLock()
        self.need_login = False
        self.client = EzvizClient(
            cfg.get("account") or None,
            cfg.get("password") or None,
            cfg.get("url") or "apiieu.ezvizlife.com",
            token=cfg.get("token") or None,
            on_token_updated=self._save_token,
            feature_code=cfg.get("feature_code") or None,
            login_api="v5" if cfg.get("login_api") == "v5" else "v6",
        )
        self._last_capture: dict[str, float] = {}

    # Le jeton doit être enregistré de façon durable avant de rendre la main
    # (exigence de la librairie pour les notifications push).
    def _save_token(self, token: dict[str, Any]) -> None:
        try:
            self.jeedom.send({"action": "token", "token": token})
        except Exception as err:  # noqa: BLE001
            LOG.error("Impossible d'enregistrer le jeton dans Jeedom : %s", err)

    def ensure(self) -> None:
        with self.lock:
            token = self.client._token  # noqa: SLF001 - lecture seule
            if not token.get("session_id"):
                self.client.login()

    def call(self, func, *args, **kwargs):
        """Appel cloud sérialisé ; signale à Jeedom une session à refaire."""
        from pyezvizapi.exceptions import EzvizAuthTokenExpired, EzvizAuthVerificationCode, EzvizLoginError

        with self.lock:
            try:
                self.ensure()
                result = func(*args, **kwargs)
                self.need_login = False
                return result
            except (EzvizAuthTokenExpired, EzvizAuthVerificationCode, EzvizLoginError) as err:
                described = bridge.describe_exception(err)
                if described.get("need_login") and not self.need_login:
                    self.need_login = True
                    self.jeedom.notify({"action": "need_login", "message": described.get("message")})
                raise

    # -- Photos -----------------------------------------------------------
    def image_path(self, eq_id: int | str, name: str) -> str:
        return os.path.join(self.datadir, f"{eq_id}_{name}.jpg")

    def download(self, url: str, serial: str) -> bytes | None:
        if not url:
            return None
        try:
            data = self.call(self.client.download_alarm_image, url, serial)
        except Exception as err:  # noqa: BLE001
            LOG.warning("Photo d'événement non téléchargée : %s", err)
            return None
        return data if is_jpeg(data) else None

    def capture(self, eq_id: int | str, serial: str, min_interval: float = 8) -> str | None:
        """Déclenche une photo sur la platine ; renvoie le chemin du fichier."""
        now = time.monotonic()
        path = self.image_path(eq_id, "capture")
        if now - self._last_capture.get(serial, 0) < min_interval and os.path.exists(path):
            return path
        self._last_capture[serial] = now
        out = self.call(self.client.capture_picture, serial, 1)
        url = bridge._find_url(out)  # noqa: SLF001
        data = self.download(url or "", serial)
        if not data:
            return None
        atomic_write(path, data)
        atomic_write(self.image_path(eq_id, "last"), data)
        return path


# --------------------------------------------------------------------------- #
# Événements (push + sondage)
# --------------------------------------------------------------------------- #
class Events:
    def __init__(self, session: Session) -> None:
        self.session = session
        self.equipments: list[dict[str, Any]] = list(session.cfg.get("equipments") or [])
        self.seen: dict[str, deque] = {}
        self.primed: set[str] = set()
        self.recent: dict[tuple[str, str], float] = {}
        self.stop = threading.Event()
        self.push_state = "inactive"
        self.push_error = ""
        self.last_poll = 0.0
        self.last_poll_error = ""
        self._mqtt = None
        # Rappel posé par le démon : enregistrement d'un clip à chaque sonnerie.
        self.on_ring = None

    # -- Correspondance n° de série → équipement -------------------------
    def equipment_for(self, serial: str | None) -> dict[str, Any] | None:
        if not serial:
            return None
        serial = str(serial).upper()
        for eq in self.equipments:
            mine = str(eq.get("serial") or "").upper()
            if not mine:
                continue
            if serial == mine or serial in mine.split("-") or mine in serial.split("-"):
                return eq
        return self.equipments[0] if len(self.equipments) == 1 and not self.equipments[0].get("serial") else None

    def _duplicate(self, serial: str, kind: str, epoch: float) -> bool:
        key = (serial, kind)
        last = self.recent.get(key)
        if last is not None and abs(epoch - last) < DEDUP_SECONDS:
            return True
        self.recent[key] = epoch
        return False

    def emit(self, eq: dict[str, Any], item: dict[str, Any], source: str, image_url: str | None) -> None:
        kind, code, name = classify(item)
        epoch = event_epoch(item)
        serial = str(eq.get("serial") or "")
        duplicate = self._duplicate(serial, kind, epoch) if kind in ("ring", "motion", "unlock") else False
        if kind == "ring" and not duplicate and self.on_ring is not None and abs(time.time() - epoch) < 180:
            # Le clip démarre avant le téléchargement de la photo : chaque seconde compte.
            threading.Thread(target=self.on_ring, args=(eq, epoch), name=f"clip-{eq['id']}", daemon=True).start()
        image_name = None
        data = self.session.download(image_url or "", serial) if image_url else None
        if data is None and kind == "ring" and not duplicate:
            # Pas de photo jointe à l'appel : on en prend une tout de suite.
            try:
                path = self.session.capture(eq["id"], serial, min_interval=0)
                if path:
                    with open(path, "rb") as stream:
                        data = stream.read()
            except Exception as err:  # noqa: BLE001
                LOG.warning("Capture à l'appel impossible : %s", err)
        if data:
            atomic_write(self.session.image_path(eq["id"], "last"), data)
            if kind in ("ring", "motion"):
                atomic_write(self.session.image_path(eq["id"], kind), data)
            image_name = "last"
        if duplicate and not image_name:
            return
        payload = {
            "action": "event",
            "eqLogic_id": eq["id"],
            "kind": kind,
            "code": code,
            "name": name,
            "method": method_label(item),
            "relay": relay_of(code, name) if kind == "unlock" else None,
            "time": int(epoch),
            "image": image_name,
            "duplicate": duplicate,
            "source": source,
        }
        LOG.info("Événement %s (%s, code %s, %s)%s", kind, source, code, payload["method"] or "-",
                 " – photo mise à jour" if duplicate else "")
        self.session.jeedom.notify(payload)

    # -- Sondage ----------------------------------------------------------
    def _remember(self, serial: str, event_id: str) -> bool:
        seen = self.seen.setdefault(serial, deque(maxlen=300))
        if event_id in seen:
            return False
        seen.append(event_id)
        return True

    def poll_once(self) -> None:
        client = self.session.client
        for eq in self.equipments:
            serial = str(eq.get("serial") or "")
            if not serial:
                continue
            items: list[dict[str, Any]] = []
            try:
                alarms = self.session.call(client.get_alarminfo, serial, limit=8)
                items += [a for a in (alarms.get("alarms") or []) if isinstance(a, dict)]
            except Exception as err:  # noqa: BLE001
                self.last_poll_error = f"historique : {err}"[:200]
                LOG.warning("Lecture de l'historique impossible : %s", err)
            try:
                serials = ",".join(dict.fromkeys([serial] + serial.split("-")))
                messages = self.session.call(
                    client.get_device_messages_list, serials=serials, s_type="2701", limit=8, date="", end_time=""
                )
                for message in messages.get("message") or messages.get("messages") or []:
                    if isinstance(message, dict):
                        message.setdefault("subType", 2701)
                        items.append(message)
            except Exception as err:  # noqa: BLE001
                LOG.debug("Lecture des appels (messages) impossible : %s", err)

            fresh = []
            for item in items:
                event_id = str(item.get("alarmId") or item.get("msgId") or "")
                if not event_id:
                    continue
                if self._remember(serial, event_id):
                    fresh.append(item)
            if serial not in self.primed:
                # Premier passage : on mémorise l'existant sans rien déclencher,
                # mais on transmet le dernier événement pour l'affichage.
                self.primed.add(serial)
                if items:
                    latest = max(items, key=event_epoch)
                    kind, code, name = classify(latest)
                    self.session.jeedom.notify({
                        "action": "last_event", "eqLogic_id": eq["id"], "kind": kind, "code": code,
                        "name": name, "method": method_label(latest), "time": int(event_epoch(latest)),
                    })
                continue
            max_age = float(self.session.cfg.get("max_event_age", 600))
            for item in sorted(fresh, key=event_epoch):
                if time.time() - event_epoch(item) > max_age:
                    continue  # trop ancien (rattrapage après coupure) : pas d'alerte
                self.emit(eq, item, "sondage", item.get("picUrl") or bridge._find_url(item.get("picUrlGroup")))  # noqa: SLF001
        self.last_poll = time.time()

    def poll_loop(self) -> None:
        last_status = 0.0
        while not self.stop.is_set():
            interval = int(self.session.cfg.get("poll_push" if self.push_state == "active" else "poll_nopush", 20))
            if not self.session.need_login:
                try:
                    self.poll_once()
                    self.last_poll_error = ""
                except Exception as err:  # noqa: BLE001
                    self.last_poll_error = str(err)[:200]
                    LOG.warning("Sondage en échec : %s", err)
                if time.time() - last_status > 300:
                    last_status = time.time()
                    self.refresh_status()
            self.stop.wait(max(5, interval))

    def refresh_status(self) -> None:
        from pyezvizapi import EzvizCamera

        for eq in self.equipments:
            serial = str(eq.get("serial") or "")
            if not serial:
                continue
            try:
                status = self.session.call(lambda s=serial: EzvizCamera(self.session.client, s).status(refresh=False))
                online = status.get("status") == 1
            except Exception as err:  # noqa: BLE001
                LOG.debug("État en ligne illisible : %s", err)
                continue
            self.session.jeedom.notify({"action": "status", "eqLogic_id": eq["id"], "online": online})

    # -- Notifications push ----------------------------------------------
    def on_push(self, message: dict[str, Any]) -> None:
        try:
            ext = message.get("ext") if isinstance(message.get("ext"), dict) else {}
            channel_type = to_int(ext.get("channel_type"))
            serial = ext.get("device_serial") or message.get("deviceSerial")
            LOG.debug("Push reçu : type %s, appareil %s", channel_type, serial)
            eq = self.equipment_for(serial)
            if eq is None:
                return
            if channel_type == 14:  # appel entrant
                item = {"subType": 2701, "alarmType": 2701, "time": ext.get("time"), "sampleName": "call"}
                self.emit(eq, item, "push", bridge._find_url(ext.get("image")))  # noqa: SLF001
            elif channel_type == 1:
                item = dict(ext)
                item["alarmType"] = ext.get("alert_type_code")
                url = ext.get("default_pic_url") or ext.get("image")
                self.emit(eq, item, "push", bridge._find_url(url))  # noqa: SLF001
            if message.get("msgId") or ext.get("msgId"):
                self._remember(str(eq.get("serial")), str(message.get("msgId") or ext.get("msgId")))
        except Exception as err:  # noqa: BLE001
            LOG.warning("Notification push non traitée : %s", err)

    def push_loop(self) -> None:
        from pyezvizapi.cloud.identity import has_channel99_login

        if not self.session.cfg.get("push", True):
            self.push_state = "disabled"
            return
        backoff = 30
        while not self.stop.is_set():
            token = self.session.client._token  # noqa: SLF001
            if not has_channel99_login(token):
                self.push_state = "inactive"
                self.push_error = "Reconnectez le compte Ezviz pour activer les notifications instantanées."
                self.session.jeedom.notify({"action": "push_state", "state": self.push_state, "message": self.push_error})
                return
            try:
                with self.session.lock:
                    self.session.ensure()
                    mqtt = self.session.client.get_mqtt_client(on_message_callback=self.on_push)
                mqtt.connect()
                self._mqtt = mqtt
                self.push_state = "active"
                self.push_error = ""
                self.session.jeedom.notify({"action": "push_state", "state": "active", "message": ""})
                LOG.info("Notifications push Ezviz actives")
                backoff = 30
                while not self.stop.is_set():
                    mqtt.raise_if_failed()
                    self.stop.wait(2)
            except Exception as err:  # noqa: BLE001
                self.push_state = "error"
                self.push_error = str(err)[:200]
                LOG.warning("Notifications push indisponibles : %s (nouvel essai dans %s s)", err, backoff)
                self.session.jeedom.notify({"action": "push_state", "state": "error", "message": self.push_error})
            finally:
                self._stop_mqtt()
            self.stop.wait(backoff)
            backoff = min(backoff * 2, 900)

    def _stop_mqtt(self) -> None:
        mqtt, self._mqtt = self._mqtt, None
        if mqtt is not None:
            try:
                mqtt.stop()
            except Exception:  # noqa: BLE001
                pass
            try:
                self.session.client.mqtt_client = None
            except Exception:  # noqa: BLE001
                pass


# --------------------------------------------------------------------------- #
# Vidéo en direct
# --------------------------------------------------------------------------- #
class LiveHub:
    """Une session vidéo cloud partagée entre tous les spectateurs d'une platine."""

    def __init__(self, session: Session, eq: dict[str, Any], ffmpeg: str) -> None:
        self.session = session
        self.eq = eq
        self.serial = str(eq.get("serial") or "")
        self.ffmpeg = ffmpeg
        self.max_seconds = int(session.cfg.get("live_max", 300))
        self.idle_seconds = int(session.cfg.get("live_idle", 15))
        self.lock = threading.Lock()
        self.ts_subs: set[queue.Queue] = set()
        self.jpeg_subs: set[queue.Queue] = set()
        self.thread: threading.Thread | None = None
        self.started = 0.0
        self.error = ""
        self.latest_jpeg: bytes | None = None
        self.latest_jpeg_at = 0.0
        self._want_jpeg = threading.Event()
        self._stop = threading.Event()

    @property
    def running(self) -> bool:
        return self.thread is not None and self.thread.is_alive()

    def subscribe(self, kind: str) -> queue.Queue:
        q: queue.Queue = queue.Queue(maxsize=200 if kind == "ts" else 4)
        with self.lock:
            (self.ts_subs if kind == "ts" else self.jpeg_subs).add(q)
            if kind == "jpeg":
                self._want_jpeg.set()
            if not self.running:
                self._stop.clear()
                self.error = ""
                self.thread = threading.Thread(target=self._run, name=f"live-{self.serial}", daemon=True)
                self.thread.start()
        return q

    def unsubscribe(self, q: queue.Queue) -> None:
        with self.lock:
            self.ts_subs.discard(q)
            self.jpeg_subs.discard(q)

    def stop(self) -> None:
        self._stop.set()

    @staticmethod
    def _offer(q: queue.Queue, item: Any) -> None:
        try:
            q.put_nowait(item)
        except queue.Full:
            try:
                q.get_nowait()
            except queue.Empty:
                pass
            try:
                q.put_nowait(item)
            except queue.Full:
                pass

    def _broadcast(self, subs: set[queue.Queue], item: Any) -> None:
        with self.lock:
            targets = list(subs)
        for q in targets:
            self._offer(q, item)

    def _run(self) -> None:
        """Flux cloud Ezviz (MPEG-PS Hikvision découpé en paquets) → ffmpeg → MPEG-TS."""
        from pyezvizapi import AutoClipSource

        self.started = time.monotonic()
        idle_since: float | None = None
        transcoder: subprocess.Popen | None = None
        feeder_q: queue.Queue = queue.Queue(maxsize=64)
        remux: subprocess.Popen | None = None
        stream = None
        got_output = threading.Event()
        LOG.info("Vidéo : ouverture du flux de %s", self.serial)
        try:
            with self.session.lock:
                self.session.ensure()
            remux = subprocess.Popen(
                [self.ffmpeg, "-loglevel", "error", "-fflags", "+genpts", "-probesize", "2000000",
                 "-analyzeduration", "2000000", "-f", "mpeg", "-i", "pipe:0",
                 "-map", "0:v:0", "-c:v", "copy", "-f", "mpegts", "pipe:1"],
                stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            )

            def pump_output() -> None:
                nonlocal transcoder
                try:
                    while True:
                        data = remux.stdout.read1(65536) if hasattr(remux.stdout, "read1") else remux.stdout.read(65536)
                        if not data:
                            break
                        got_output.set()
                        self._broadcast(self.ts_subs, data)
                        if transcoder is None and self._want_jpeg.is_set():
                            transcoder = self._start_transcoder(feeder_q)
                        if transcoder is not None:
                            self._offer(feeder_q, data)
                except Exception:  # noqa: BLE001
                    pass
                finally:
                    self._stop.set()

            reader = threading.Thread(target=pump_output, name=f"live-out-{self.serial}", daemon=True)
            reader.start()

            source = AutoClipSource(mode=self.session.cfg.get("live_mode", "cloud"), timeout=15.0)
            stream = self.session.client.open_stream(self.serial, source=source)
            with stream:
                for packet in stream.iter_media_packets():
                    if self._stop.is_set():
                        break
                    body = getattr(packet, "body", b"") or b""
                    if body:
                        remux.stdin.write(body)
                    now = time.monotonic()
                    if not got_output.is_set() and now - self.started > 25:
                        raise RuntimeError("le flux Ezviz n'a produit aucune image")
                    with self.lock:
                        watchers = len(self.ts_subs) + len(self.jpeg_subs)
                    if watchers == 0:
                        idle_since = idle_since or now
                        if now - idle_since > self.idle_seconds:
                            LOG.info("Vidéo : plus de spectateur, arrêt du flux")
                            break
                    else:
                        idle_since = None
                    if now - self.started > self.max_seconds:
                        LOG.info("Vidéo : durée maximale atteinte (%s s), arrêt du flux", self.max_seconds)
                        break
        except Exception as err:  # noqa: BLE001
            self.error = str(err)[:200]
            LOG.error("Vidéo indisponible : %s", err)
        finally:
            self._stop.set()
            self._offer(feeder_q, None)
            for proc in (remux, transcoder):
                if proc is None:
                    continue
                try:
                    if proc.stdin:
                        proc.stdin.close()
                except Exception:  # noqa: BLE001
                    pass
                try:
                    proc.kill()
                except Exception:  # noqa: BLE001
                    pass
            if stream is not None:
                try:
                    stream.close()
                except Exception:  # noqa: BLE001
                    pass
            self._want_jpeg.clear()
            self._broadcast(self.ts_subs, None)
            self._broadcast(self.jpeg_subs, None)
            LOG.info("Vidéo : flux fermé")

    def _start_transcoder(self, feeder_q: queue.Queue) -> subprocess.Popen | None:
        width = int(self.session.cfg.get("mjpeg_width", 960))
        fps = int(self.session.cfg.get("mjpeg_fps", 5))
        cmd = [
            self.ffmpeg, "-loglevel", "error", "-fflags", "nobuffer", "-f", "mpegts", "-i", "pipe:0",
            "-an", "-vf", f"fps={fps},scale={width}:-2", "-q:v", "7",
            "-f", "image2pipe", "-vcodec", "mjpeg", "pipe:1",
        ]
        try:
            proc = subprocess.Popen(cmd, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
        except OSError as err:
            LOG.error("ffmpeg introuvable pour le MJPEG : %s", err)
            self._want_jpeg.clear()
            return None

        def feed() -> None:
            try:
                while True:
                    chunk = feeder_q.get()
                    if chunk is None:
                        break
                    proc.stdin.write(chunk)
            except Exception:  # noqa: BLE001
                pass
            finally:
                try:
                    proc.stdin.close()
                except Exception:  # noqa: BLE001
                    pass

        def read() -> None:
            buffer = b""
            try:
                while True:
                    data = proc.stdout.read1(65536) if hasattr(proc.stdout, "read1") else proc.stdout.read(65536)
                    if not data:
                        break
                    buffer += data
                    while True:
                        start = buffer.find(b"\xff\xd8")
                        end = buffer.find(b"\xff\xd9", start + 2) if start >= 0 else -1
                        if start < 0 or end < 0:
                            if start > 0:
                                buffer = buffer[start:]
                            break
                        frame = buffer[start:end + 2]
                        buffer = buffer[end + 2:]
                        self.latest_jpeg = frame
                        self.latest_jpeg_at = time.monotonic()
                        self._broadcast(self.jpeg_subs, frame)
                    if len(buffer) > 8 * 1024 * 1024:
                        buffer = b""
            except Exception:  # noqa: BLE001
                pass

        threading.Thread(target=feed, name="mjpeg-feed", daemon=True).start()
        threading.Thread(target=read, name="mjpeg-read", daemon=True).start()
        return proc

    def snapshot(self, wait: float = 0) -> bytes | None:
        """Image la plus récente du flux (attend jusqu'à `wait` s si le flux démarre)."""
        deadline = time.monotonic() + wait
        while True:
            if self.latest_jpeg and time.monotonic() - self.latest_jpeg_at < 5:
                return self.latest_jpeg
            if time.monotonic() >= deadline or not self.running:
                return None
            time.sleep(0.2)


# --------------------------------------------------------------------------- #
# API HTTP locale
# --------------------------------------------------------------------------- #
class Daemon:
    def __init__(self, args: argparse.Namespace) -> None:
        self.args = args
        self.jeedom = Jeedom(args.callback, args.apikey)
        cfg = self.jeedom.send({"action": "config"}, timeout=20)
        if cfg.get("status") not in (None, "ok"):
            raise SystemExit(f"Configuration refusée par Jeedom : {cfg.get('message')}")
        os.makedirs(args.datadir, mode=0o750, exist_ok=True)
        self.session = Session(cfg, self.jeedom, args.datadir)
        self.events = Events(self.session)
        self.hubs: dict[str, LiveHub] = {}
        self.ffmpeg = cfg.get("ffmpeg") or "ffmpeg"
        self.server: socketserver.ThreadingMixIn | None = None
        self.clips_dir = cfg.get("clips_dir") or os.path.join(args.datadir, "clips")
        self._recording: set[str] = set()
        self._clip_lock = threading.Lock()
        self.events.on_ring = self.record_clip

    def equipment(self, eq_id: Any) -> dict[str, Any] | None:
        for eq in self.events.equipments:
            if str(eq.get("id")) == str(eq_id):
                return eq
        return self.events.equipments[0] if self.events.equipments and eq_id in (None, "") else None

    def hub(self, eq: dict[str, Any]) -> LiveHub:
        key = str(eq["id"])
        hub = self.hubs.get(key)
        if hub is None:
            hub = self.hubs[key] = LiveHub(self.session, eq, self.ffmpeg)
        return hub

    # -- Clips vidéo ------------------------------------------------------
    def record_clip(self, eq: dict[str, Any], epoch: float) -> str | None:
        """Enregistre `clip_seconds` secondes du flux de la platine dans un MP4."""
        seconds = int(eq.get("clip_seconds") or 0)
        if seconds <= 0:
            return None
        key = str(eq["id"])
        with self._clip_lock:
            if key in self._recording:
                return None
            self._recording.add(key)
        stamp = time.strftime("%Y%m%d-%H%M%S", time.localtime(epoch))
        base = f"{eq['id']}_{stamp}"
        tmp_ts = os.path.join(self.args.datadir, base + ".ts")
        out = os.path.join(self.clips_dir, base + ".mp4")
        hub = self.hub(eq)
        written = 0
        started: float | None = None
        try:
            os.makedirs(self.clips_dir, exist_ok=True)
            LOG.info("Clip : enregistrement de %s s pour l'équipement %s", seconds, eq["id"])
            q = hub.subscribe("ts")
            first_deadline = time.monotonic() + 30
            try:
                with open(tmp_ts, "wb") as handle:
                    while True:
                        try:
                            chunk = q.get(timeout=1)
                        except queue.Empty:
                            chunk = b""
                        now = time.monotonic()
                        if chunk is None:
                            break
                        if chunk:
                            if started is None:
                                started = now
                            handle.write(chunk)
                            written += len(chunk)
                        if started is None and now > first_deadline:
                            break
                        if started is not None and now - started >= seconds:
                            break
            finally:
                hub.unsubscribe(q)
            if written < 20000 or started is None:
                raise RuntimeError(hub.error or "le flux vidéo n'a rien envoyé")
            result = subprocess.run(
                [self.ffmpeg, "-loglevel", "error", "-y", "-f", "mpegts", "-i", tmp_ts,
                 "-c", "copy", "-movflags", "+faststart", out],
                stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, timeout=120, check=False,
            )
            if result.returncode != 0 or not os.path.exists(out) or os.path.getsize(out) < 1000:
                raise RuntimeError("conversion MP4 impossible : " + result.stderr.decode("utf-8", "replace")[-200:])
            duration = int(round(time.monotonic() - started))
            LOG.info("Clip : %s (%s Ko)", os.path.basename(out), os.path.getsize(out) // 1024)
            self.jeedom.notify({"action": "clip", "eqLogic_id": eq["id"], "file": os.path.basename(out),
                                "time": int(epoch), "duration": min(duration, seconds)})
            return out
        except Exception as err:  # noqa: BLE001
            LOG.warning("Clip non enregistré : %s", err)
            self.jeedom.notify({"action": "clip_error", "eqLogic_id": eq["id"], "message": str(err)[:200]})
            return None
        finally:
            try:
                os.remove(tmp_ts)
            except OSError:
                pass
            with self._clip_lock:
                self._recording.discard(key)

    # -- Commandes --------------------------------------------------------
    def command(self, body: dict[str, Any]) -> dict[str, Any]:
        from pyezvizapi import EzvizCamera

        action = body.get("action")
        try:
            if action == "health":
                return {"status": "ok", **self.health()}
            if action in ("unlock", "lock"):
                relay = body.get("relay") or "gate"
                if relay not in ("gate", "door"):
                    return bridge.error_result("Relais inconnu.")
                eq = self.equipment(body.get("eqLogic_id")) if body.get("eqLogic_id") else None
                serial = body.get("serial") or (eq or {}).get("serial") or self.session.call(
                    bridge.find_serial, self.session.client, None
                )

                def act() -> None:
                    camera = EzvizCamera(self.session.client, serial)
                    getattr(camera, f"{relay}_{action}")()

                self.session.call(act)
                return {"status": "ok", "serial": serial, "relay": relay}
            if action == "capture":
                eq = self.equipment(body.get("eqLogic_id"))
                if eq is None:
                    return bridge.error_result("Équipement inconnu du démon : relancez le démon.")
                path = self.session.capture(eq["id"], str(eq.get("serial") or ""), min_interval=float(body.get("min_interval", 5)))
                if not path:
                    return bridge.error_result("La platine n'a pas renvoyé de photo.")
                return {"status": "ok", "file": os.path.basename(path)}
            if action == "devices":
                return {"status": "ok", "devices": self.session.call(bridge.list_devices, self.session.client)}
            if action == "poll":
                self.events.poll_once()
                return {"status": "ok"}
            if action == "clip":
                eq = self.equipment(body.get("eqLogic_id"))
                if eq is None:
                    return bridge.error_result("Équipement inconnu du démon : relancez le démon.")
                eq = dict(eq, clip_seconds=int(body.get("seconds") or eq.get("clip_seconds") or 15))
                threading.Thread(target=self.record_clip, args=(eq, time.time()), daemon=True).start()
                return {"status": "ok"}
            return bridge.error_result(f"Action inconnue : {action}")
        except Exception as err:  # noqa: BLE001
            return bridge.describe_exception(err)

    def health(self) -> dict[str, Any]:
        return {
            "push": self.events.push_state,
            "push_message": self.events.push_error,
            "last_poll": int(self.events.last_poll),
            "poll_error": self.events.last_poll_error,
            "need_login": self.session.need_login,
            "live": {key: {"running": hub.running, "viewers": len(hub.ts_subs) + len(hub.jpeg_subs),
                           "error": hub.error} for key, hub in self.hubs.items()},
        }

    # -- Serveur ----------------------------------------------------------
    def make_handler(self):
        daemon = self

        class Handler(http.server.BaseHTTPRequestHandler):
            protocol_version = "HTTP/1.1"
            server_version = "ezvizd"

            def log_message(self, fmt: str, *args: Any) -> None:  # noqa: A003
                LOG.debug("HTTP %s", fmt % args)

            def _authorized(self, query: dict[str, list[str]]) -> bool:
                key = self.headers.get("X-Ezviz-Key") or (query.get("apikey") or [""])[0]
                return bool(key) and key == daemon.args.apikey

            def _json(self, code: int, payload: dict[str, Any]) -> None:
                body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
                self.send_response(code)
                self.send_header("Content-Type", "application/json; charset=utf-8")
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def _image(self, data: bytes) -> None:
                self.send_response(200)
                self.send_header("Content-Type", "image/jpeg")
                self.send_header("Content-Length", str(len(data)))
                self.send_header("Cache-Control", "no-store")
                self.end_headers()
                self.wfile.write(data)

            def do_POST(self) -> None:  # noqa: N802
                parsed = urllib.parse.urlparse(self.path)
                query = urllib.parse.parse_qs(parsed.query)
                if not self._authorized(query):
                    self._json(401, {"status": "error", "message": "Clé API invalide"})
                    return
                length = int(self.headers.get("Content-Length") or 0)
                try:
                    body = json.loads(self.rfile.read(length) or b"{}") if length else {}
                except ValueError:
                    body = {}
                if parsed.path != "/cmd" or not isinstance(body, dict):
                    self._json(404, {"status": "error", "message": "Introuvable"})
                    return
                self._json(200, daemon.command(body))

            def do_GET(self) -> None:  # noqa: N802
                parsed = urllib.parse.urlparse(self.path)
                query = urllib.parse.parse_qs(parsed.query)
                if not self._authorized(query):
                    self._json(401, {"status": "error", "message": "Clé API invalide"})
                    return
                eq = daemon.equipment((query.get("eq") or [""])[0])
                if eq is None:
                    self._json(404, {"status": "error", "message": "Équipement inconnu"})
                    return
                if parsed.path == "/snapshot.jpg":
                    self._snapshot(eq, query)
                elif parsed.path == "/live.ts":
                    self._live_ts(eq)
                elif parsed.path == "/live.mjpeg":
                    self._live_mjpeg(eq)
                elif parsed.path == "/health":
                    self._json(200, {"status": "ok", **daemon.health()})
                else:
                    self._json(404, {"status": "error", "message": "Introuvable"})

            def _snapshot(self, eq: dict[str, Any], query: dict[str, list[str]]) -> None:
                hub = daemon.hubs.get(str(eq["id"]))
                if hub is not None and hub.running:
                    hub._want_jpeg.set()  # noqa: SLF001
                    frame = hub.snapshot(wait=4)
                    if frame:
                        self._image(frame)
                        return
                if (query.get("fresh") or ["0"])[0] == "1":
                    try:
                        daemon.session.capture(eq["id"], str(eq.get("serial") or ""), min_interval=10)
                    except Exception as err:  # noqa: BLE001
                        LOG.warning("Capture impossible : %s", err)
                name = (query.get("img") or ["last"])[0]
                if name not in ("last", "ring", "motion", "capture"):
                    name = "last"
                path = daemon.session.image_path(eq["id"], name)
                if not os.path.exists(path):
                    path = daemon.session.image_path(eq["id"], "last")
                if os.path.exists(path):
                    with open(path, "rb") as stream:
                        self._image(stream.read())
                else:
                    self._json(404, {"status": "error", "message": "Aucune image disponible"})

            def _first(self, hub: LiveHub, q: queue.Queue) -> Any:
                """Attend la première donnée du flux ; répond 503 si le flux échoue."""
                try:
                    first = q.get(timeout=25)
                except queue.Empty:
                    first = None
                if first is None:
                    hub.unsubscribe(q)
                    self._json(503, {"status": "error", "message": hub.error or "Flux vidéo indisponible"})
                return first

            def _live_ts(self, eq: dict[str, Any]) -> None:
                hub = daemon.hub(eq)
                q = hub.subscribe("ts")
                first = self._first(hub, q)
                if first is None:
                    return
                try:
                    self.send_response(200)
                    self.send_header("Content-Type", "video/mpeg")
                    self.send_header("Cache-Control", "no-store")
                    self.send_header("Connection", "close")
                    self.end_headers()
                    self.wfile.write(first)
                    while True:
                        try:
                            chunk = q.get(timeout=30)
                        except queue.Empty:
                            break
                        if chunk is None:
                            break
                        self.wfile.write(chunk)
                except (BrokenPipeError, ConnectionResetError):
                    pass
                finally:
                    hub.unsubscribe(q)
                    self.close_connection = True

            def _live_mjpeg(self, eq: dict[str, Any]) -> None:
                hub = daemon.hub(eq)
                q = hub.subscribe("jpeg")
                first = self._first(hub, q)
                if first is None:
                    return
                try:
                    self.send_response(200)
                    self.send_header("Content-Type", "multipart/x-mixed-replace; boundary=ezvizframe")
                    self.send_header("Cache-Control", "no-store")
                    self.send_header("Connection", "close")
                    self.end_headers()
                    frame = first
                    while True:
                        if frame is None:
                            break
                        self.wfile.write(
                            b"--ezvizframe\r\nContent-Type: image/jpeg\r\nContent-Length: "
                            + str(len(frame)).encode() + b"\r\n\r\n" + frame + b"\r\n"
                        )
                        try:
                            frame = q.get(timeout=30)
                        except queue.Empty:
                            break
                except (BrokenPipeError, ConnectionResetError):
                    pass
                finally:
                    hub.unsubscribe(q)
                    self.close_connection = True

        return Handler

    def run(self) -> None:
        class Server(socketserver.ThreadingMixIn, http.server.HTTPServer):
            daemon_threads = True
            allow_reuse_address = True

        self.server = Server(("127.0.0.1", self.args.port), self.make_handler())
        threading.Thread(target=self.events.poll_loop, name="poll", daemon=True).start()
        threading.Thread(target=self.events.push_loop, name="push", daemon=True).start()
        self.jeedom.notify({"action": "started", "port": self.args.port})
        LOG.info("Démon prêt sur 127.0.0.1:%s (%s équipement(s))", self.args.port, len(self.events.equipments))
        try:
            self.server.serve_forever(poll_interval=0.5)
        finally:
            self.shutdown()

    def shutdown(self) -> None:
        self.events.stop.set()
        self.events._stop_mqtt()  # noqa: SLF001
        for hub in self.hubs.values():
            hub.stop()
        try:
            self.session.client.close_session()
        except Exception:  # noqa: BLE001
            pass


def main() -> int:
    parser = argparse.ArgumentParser(description="Démon Ezviz Portail")
    parser.add_argument("--port", type=int, default=55134)
    parser.add_argument("--callback", required=True)
    parser.add_argument("--apikey", required=True)
    parser.add_argument("--pid", required=True)
    parser.add_argument("--datadir", required=True)
    parser.add_argument("--loglevel", default="info")
    args = parser.parse_args()

    level = {"debug": logging.DEBUG, "info": logging.INFO, "warning": logging.WARNING,
             "error": logging.ERROR}.get(str(args.loglevel).lower(), logging.INFO)
    logging.basicConfig(level=level, stream=sys.stdout,
                        format="[%(asctime)s][%(levelname)s] %(message)s", datefmt="%Y-%m-%d %H:%M:%S")
    for noisy in ("urllib3", "paho", "pyezvizapi"):
        logging.getLogger(noisy).setLevel(max(level, logging.WARNING))

    with open(args.pid, "w", encoding="utf-8") as stream:
        stream.write(str(os.getpid()))

    daemon: Daemon | None = None

    def stop(_signum: int, _frame: Any) -> None:
        LOG.info("Arrêt du démon demandé")
        if daemon is not None and daemon.server is not None:
            threading.Thread(target=daemon.server.shutdown, daemon=True).start()
        else:
            raise SystemExit(0)

    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    try:
        daemon = Daemon(args)
        daemon.run()
    except SystemExit:
        raise
    except Exception as err:  # noqa: BLE001
        LOG.error("Arrêt du démon sur erreur : %s", err)
        return 1
    finally:
        try:
            os.unlink(args.pid)
        except OSError:
            pass
    return 0


if __name__ == "__main__":
    sys.exit(main())
