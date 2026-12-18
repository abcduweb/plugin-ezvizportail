#!/usr/bin/env python3
"""Pont entre le plugin Jeedom « Ezviz Portail » et le cloud Ezviz.

Commandes (argv[1]) :
  selftest   vérifie que la librairie pyezvizapi est importable
  devices    liste les appareils du compte
  unlock     ouvre un relais (portail ou porte) de l'interphone
  lock       envoie la commande de verrouillage (optionnelle, non vérifiée)
  login      connexion interactive (CAPTCHA / code MFA) — processus de fond

Les commandes ponctuelles lisent un JSON sur stdin et écrivent UN SEUL objet
JSON sur stdout. Le mot de passe ne passe jamais par la ligne de commande.
`login` lit son JSON dans <state-dir>/params.json (supprimé aussitôt lu) et
dialogue avec PHP par <state-dir>/state.json et <state-dir>/answer.json.
"""

from __future__ import annotations

import base64
import builtins
import json
import logging
import os
import sys
import tempfile
import time
from typing import Any

LOGIN_WAIT_SECONDS = 300
INTERCOM_CATEGORIES = ("BDoorBell", "DBScreen")

# Messages lisibles pour les erreurs de connexion les plus courantes.
LOGIN_MESSAGES = {
    "incorrect_username": "Identifiant Ezviz incorrect.",
    "incorrect_password": "Mot de passe Ezviz incorrect.",
    "incorrect_credentials": "Identifiant ou mot de passe Ezviz incorrect.",
    "captcha_required": "Ezviz demande une vérification par image (CAPTCHA).",
    "captcha_incorrect": "Le CAPTCHA saisi est incorrect.",
    "terminal_limit": (
        "Nombre maximum de terminaux atteint : supprimez un appareil connecté "
        "dans l'application Ezviz (Compte > Paramètres > Appareils connectés)."
    ),
    "region_selection_required": "Choisissez d'abord la région du compte dans l'application Ezviz.",
    "clock_incorrect": "L'heure du système Jeedom est incorrecte : corrigez-la puis réessayez.",
    "account_locked": "Compte temporairement verrouillé par Ezviz : patientez avant de réessayer.",
    "verification_incorrect": "Le code de vérification est incorrect.",
    "verification_expired": "Le code de vérification a expiré : relancez la connexion.",
    "verification_rate_limited": "Trop de demandes de code : patientez quelques minutes.",
    "verification_attempts_exceeded": "Trop de codes erronés : patientez avant de réessayer.",
    "verification_phone_unavailable": (
        "Aucun téléphone validé sur ce compte : choisissez le canal e-mail "
        "ou validez un téléphone dans l'application Ezviz."
    ),
    "verification_contact_required": (
        "Aucun e-mail validé n'a été trouvé : renseignez le contact MFA "
        "ou validez-le dans l'application Ezviz."
    ),
    "security_verification_required": (
        "Ezviz exige une vérification de sécurité depuis son application mobile : "
        "validez-la dans l'application Ezviz puis réessayez."
    ),
}


def log() -> logging.Logger:
    return logging.getLogger("ezviz_bridge")


def emit(obj: dict[str, Any]) -> None:
    """Écrit l'unique réponse JSON sur stdout."""
    sys.stdout.write(json.dumps(obj, ensure_ascii=False) + "\n")
    sys.stdout.flush()


def error_result(message: str, **extra: Any) -> dict[str, Any]:
    return {"status": "error", "message": message, **extra}


def describe_exception(err: BaseException) -> dict[str, Any]:
    """Transforme une exception de pyezvizapi en réponse exploitable côté PHP."""
    from pyezvizapi.exceptions import (
        EzvizAuthTokenExpired,
        EzvizAuthVerificationCode,
        EzvizLoginError,
        HTTPError,
        InvalidURL,
        PyEzvizError,
    )

    if isinstance(err, (EzvizAuthVerificationCode, EzvizAuthTokenExpired)):
        reason = getattr(err, "reason", "") or "security_verification_required"
        return error_result(
            LOGIN_MESSAGES.get(
                reason,
                "La session Ezviz a expiré : reconnectez-vous dans la configuration du plugin.",
            ),
            need_login=True,
            reason=reason,
        )
    if isinstance(err, EzvizLoginError):
        reason = getattr(err, "reason", "") or "login_error"
        extra: dict[str, Any] = {"reason": reason}
        code = getattr(err, "code", None)
        if code is not None:
            extra["code"] = code
        if reason in ("incorrect_username", "incorrect_password", "incorrect_credentials", "account_locked"):
            extra["need_login"] = True
        message = LOGIN_MESSAGES.get(reason) or f"Connexion Ezviz refusée ({err})."
        if code is not None:
            message += f" (code Ezviz {code})"
        return error_result(message, **extra)
    if isinstance(err, (InvalidURL, HTTPError)):
        return error_result("Impossible de joindre le cloud Ezviz (réseau, proxy ou serveur).")
    if isinstance(err, PyEzvizError):
        return error_result(f"Erreur Ezviz : {err}")
    return error_result(f"Erreur inattendue : {type(err).__name__}: {err}")


def read_stdin_json() -> dict[str, Any]:
    raw = sys.stdin.read()
    if not raw.strip():
        return {}
    data = json.loads(raw)
    if not isinstance(data, dict):
        raise ValueError("JSON d'entrée invalide")
    return data


def build_client(params: dict[str, Any], *, use_token: bool = True):
    """Construit le client Ezviz ; le jeton rafraîchi est renvoyé via `holder`."""
    from pyezvizapi import EzvizClient

    holder: dict[str, Any] = {"token": None}

    def on_token_updated(token: dict[str, Any]) -> None:
        holder["token"] = token

    token = params.get("token") if use_token else None
    client = EzvizClient(
        params.get("account") or None,
        params.get("password") or None,
        params.get("url") or "apiieu.ezvizlife.com",
        token=token or None,
        on_token_updated=on_token_updated,
        feature_code=params.get("feature_code") or None,
        login_api="v5" if params.get("login_api") == "v5" else "v6",
    )
    return client, holder


def ensure_session(client, params: dict[str, Any]) -> None:
    token = params.get("token") or {}
    if token.get("session_id"):
        return
    client.login()


def final_token(client, holder: dict[str, Any]) -> dict[str, Any] | None:
    """Jeton à persister côté PHP (None si rien de nouveau)."""
    try:
        token = client.export_token()
    except Exception:  # pragma: no cover - défensif
        token = holder.get("token")
    return token or None


def find_serial(client, wanted: str | None) -> str:
    """Renvoie le numéro de série demandé, ou détecte la platine extérieure."""
    if wanted:
        return wanted
    candidates = [d for d in list_devices(client) if d["category"] == "BDoorBell"]
    if len(candidates) == 1:
        return candidates[0]["serial"]
    if not candidates:
        raise LookupError("Aucune platine extérieure (BDoorBell) trouvée sur ce compte.")
    raise LookupError(
        "Plusieurs platines extérieures trouvées : choisissez le numéro de série dans l'équipement."
    )


def list_devices(client) -> list[dict[str, Any]]:
    devices = []
    infos = client.get_device_infos()
    for serial, payload in (infos or {}).items():
        if not isinstance(payload, dict):
            continue
        device_info = payload.get("deviceInfos") if isinstance(payload.get("deviceInfos"), dict) else {}
        category = device_info.get("deviceCategory") or payload.get("deviceCategory") or ""
        devices.append(
            {
                "serial": str(serial),
                "name": str(device_info.get("name") or payload.get("name") or serial),
                "category": str(category),
                "sub_category": str(
                    device_info.get("deviceSubCategory") or payload.get("deviceSubCategory") or ""
                ),
                "model": str(device_info.get("fullSerial") or device_info.get("deviceType") or ""),
                "intercom": category in INTERCOM_CATEGORIES,
            }
        )
    devices.sort(key=lambda d: (not d["intercom"], d["name"].lower()))
    return devices


# --------------------------------------------------------------------------- #
# Commandes ponctuelles
# --------------------------------------------------------------------------- #
def cmd_selftest(_params: dict[str, Any]) -> dict[str, Any]:
    import importlib.metadata as metadata

    import pyezvizapi  # noqa: F401  (vérifie l'import)

    return {"status": "ok", "version": metadata.version("pyezvizapi"), "python": sys.version.split()[0]}


def cmd_devices(params: dict[str, Any]) -> dict[str, Any]:
    client, holder = build_client(params)
    try:
        ensure_session(client, params)
        return {"status": "ok", "devices": list_devices(client), "token": final_token(client, holder)}
    finally:
        client.close_session()


def _find_url(value: Any) -> str | None:
    """Première URL http(s) trouvée dans une réponse Ezviz."""
    if isinstance(value, str):
        for part in value.split(";"):
            part = part.strip()
            if part.startswith(("http://", "https://")):
                return part
        return None
    if isinstance(value, dict):
        for key in ("picUrl", "captureUrl", "url", "imageUrl", "pic"):
            found = _find_url(value.get(key))
            if found:
                return found
        value = list(value.values())
    if isinstance(value, list):
        for item in value:
            found = _find_url(item)
            if found:
                return found
    return None


def _tcp_open(host: str, port: int, timeout: float = 1.5) -> bool:
    import socket

    try:
        with socket.create_connection((host, port), timeout=timeout):
            return True
    except OSError:
        return False


def cmd_probe(params: dict[str, Any]) -> dict[str, Any]:
    """Diagnostic en lecture seule des capacités de l'interphone (aucun secret renvoyé)."""
    from pyezvizapi import EzvizCamera

    client, holder = build_client(params)
    report: dict[str, Any] = {"status": "ok", "devices": []}
    try:
        ensure_session(client, params)
        for dev in list_devices(client):
            if dev["category"] not in INTERCOM_CATEGORIES:
                continue
            serial = dev["serial"]
            entry: dict[str, Any] = {"serial": serial, "category": dev["category"], "model": dev["model"]}
            try:
                st = EzvizCamera(client, serial).status(refresh=True)
                for key in (
                    "status", "version", "local_ip", "local_rtsp_port", "reported_local_rtsp_port",
                    "encrypted", "supported_channels", "last_alarm_time", "last_alarm_type_code",
                    "last_alarm_type_name", "push_notify_call", "push_notify_alarm",
                ):
                    entry[key] = st.get(key)
                entry["has_last_alarm_pic"] = bool(st.get("last_alarm_pic"))
                entry["switches"] = sorted(str(k) for k in (st.get("switches") or {}))[:40]
            except Exception as err:  # noqa: BLE001
                entry["status_error"] = f"{type(err).__name__}: {err}"[:200]
            try:
                alarms = client.get_alarminfo(serial, limit=10)
                items = alarms.get("alarms") or alarms.get("alarmLogs") or []
                entry["alarms"] = [
                    {
                        "type": a.get("alarmType"),
                        "name": a.get("sampleName"),
                        "time": a.get("alarmStartTimeStr") or a.get("alarmTime"),
                        "customer": a.get("customerType"),
                        "pic": bool(a.get("picUrl") or a.get("picUrlGroup")),
                        "encrypted": a.get("isEncrypt"),
                    }
                    for a in items[:10]
                ]
                entry["alarm_keys"] = sorted(items[0].keys())[:40] if items else []
            except Exception as err:  # noqa: BLE001
                entry["alarms_error"] = f"{type(err).__name__}: {err}"[:200]
            ip = entry.get("local_ip")
            if ip and isinstance(ip, str) and ip not in ("0.0.0.0", ""):
                entry["lan_ports"] = {p: _tcp_open(ip, p) for p in (554, 8000, 80, 443, 9010)}
            report["devices"].append(entry)

        if params.get("capture"):
            target = find_serial(client, params.get("serial"))
            cap: dict[str, Any] = {"serial": target}
            try:
                out = client.capture_picture(target, 1)
                url = _find_url(out)
                cap["capture_info"] = _trim(out.get("captureInfo")) if isinstance(out, dict) else None
                cap["ok"] = True
                cap["has_url"] = bool(url)
                cap["response_keys"] = sorted(out.keys())[:20] if isinstance(out, dict) else []
                if url:
                    try:
                        data = client.download_alarm_image(url, target)
                        cap["image_bytes"] = len(data)
                        cap["jpeg"] = data[:3] == b"\xff\xd8\xff"
                    except Exception as err:  # noqa: BLE001
                        cap["download_error"] = f"{type(err).__name__}: {err}"[:200]
            except Exception as err:  # noqa: BLE001
                cap["ok"] = False
                cap["error"] = f"{type(err).__name__}: {err}"[:200]
            report["capture"] = cap
        report["token"] = final_token(client, holder)
        return report
    finally:
        client.close_session()


def _trim(value: Any, depth: int = 0) -> Any:
    """Réduit un résultat de diagnostic (pas de clés, tokens ni mots de passe)."""
    secret = ("key", "token", "pass", "pwd", "session", "secret", "code", "ticket", "sign")
    if depth > 4:
        return "…"
    if isinstance(value, dict):
        return {
            str(k): ("<masqué>" if any(w in str(k).lower() for w in secret) else _trim(v, depth + 1))
            for k, v in list(value.items())[:40]
        }
    if isinstance(value, (list, tuple)):
        return [_trim(v, depth + 1) for v in list(value)[:15]]
    if isinstance(value, (bytes, bytearray)):
        return f"<{len(value)} octets>"
    if isinstance(value, str):
        return value[:160]
    if isinstance(value, (int, float, bool)) or value is None:
        return value
    return str(value)[:160]


def _stream_attempt(client, serial: str, channel: int | None, mode: str, seconds: float = 8) -> dict[str, Any]:
    from pyezvizapi import AutoClipSource

    attempt: dict[str, Any] = {"serial": serial, "channel": channel, "mode": mode}
    started = time.monotonic()
    count = size = 0
    sources: set[str] = set()
    try:
        source = AutoClipSource(mode=mode, timeout=8.0)
        with client.open_stream(serial, source=source, channel=channel) as stream:
            for packet in stream.iter_media_packets():
                count += 1
                size += len(getattr(packet, "payload", b"") or b"")
                meta = getattr(packet, "metadata", None)
                if meta is not None:
                    sources.add(str(getattr(meta, "source", "")))
                if count >= 300 or time.monotonic() - started > seconds:
                    break
            attempt["result"] = _trim(stream.capture_result)
    except Exception as err:  # noqa: BLE001
        attempt["error"] = f"{type(err).__name__}: {err}"[:300]
    attempt.update(packets=count, bytes=size, sources=sorted(sources), seconds=round(time.monotonic() - started, 1))
    return attempt


def cmd_streamtest(params: dict[str, Any]) -> dict[str, Any]:
    """Diagnostic vidéo : plusieurs voies (platine / moniteur, auto / cloud)."""
    client, holder = build_client(params)
    out: dict[str, Any] = {"status": "ok", "attempts": []}
    try:
        ensure_session(client, params)
        devices = list_devices(client)
        outdoor = [d["serial"] for d in devices if d["category"] == "BDoorBell"]
        monitor = [d["serial"] for d in devices if d["category"] == "DBScreen"]
        plan: list[tuple[str, int | None, str]] = []
        for serial in outdoor[:1]:
            plan.append((serial, None, "cloud"))
        for serial in monitor[:1]:
            plan += [(serial, None, "auto"), (serial, None, "cloud"), (serial, 1, "cloud")]
        for serial, channel, mode in plan:
            out["attempts"].append(_stream_attempt(client, serial, channel, mode))
            if out["attempts"][-1]["packets"]:
                break
        out["token"] = final_token(client, holder)
        return out
    finally:
        client.close_session()


def cmd_livediag(params: dict[str, Any]) -> dict[str, Any]:
    """Diagnostic du flux cloud : en-têtes RTP, clé de chiffrement, essais de lecture."""
    from pyezvizapi import AutoClipSource
    from pyezvizapi.streaming.cloud.bootstrap import _parse_cloud_rtp_packet
    from pyezvizapi.streaming.live import open_live_mpegts_stream

    client, holder = build_client(params)
    out: dict[str, Any] = {"status": "ok"}
    try:
        ensure_session(client, params)
        serial = find_serial(client, params.get("serial"))
        out["serial"] = serial
        # 1) Échantillon de paquets RTP
        sample = []
        types: dict[str, int] = {}
        try:
            started = time.monotonic()
            with client.open_stream(serial, source=AutoClipSource(mode="cloud", timeout=10.0)) as stream:
                for packet in stream.iter_media_packets():
                    body = getattr(packet, "body", b"") or b""
                    meta = getattr(packet, "metadata", None)
                    if len(out.setdefault("packets", [])) < 12:
                        out["packets"].append({
                            "len": len(body),
                            "dec": " ".join(str(b) for b in body[:16]),
                            "enc": getattr(meta, "encrypted", None),
                            "src": getattr(meta, "source", None),
                            "msg": getattr(meta, "message_code", None),
                            "dtype": getattr(meta, "data_type", None),
                            "attrs": sorted(str(k) for k in (getattr(meta, "attributes", {}) or {}))[:12],
                            "imkh": b"IMKH" in body,
                            "ps": b"\x00\x00\x01\xba" in body,
                            "nal": b"\x00\x00\x00\x01" in body,
                        })
                    rtp = _parse_cloud_rtp_packet(body)
                    if rtp is None:
                        key = "non-rtp"
                        if len(sample) < 6:
                            sample.append({"raw": body[:12].hex(), "len": len(body)})
                    else:
                        key = f"pt{rtp.payload_type}"
                        if len(sample) < 40:
                            sample.append({
                                "pt": rtp.payload_type, "m": rtp.marker, "len": len(rtp.payload),
                                "head": rtp.payload[:6].hex(), "ext": rtp.extension_profile,
                                "extd": rtp.extension_data[:4].hex(),
                            })
                    types[key] = types.get(key, 0) + 1
                    if sum(types.values()) >= 400 or time.monotonic() - started > 8:
                        break
        except Exception as err:  # noqa: BLE001
            out["sample_error"] = f"{type(err).__name__}: {err}"[:300]
        out["types"] = types
        out["sample"] = sample
        # 1b) Flux brut → ffmpeg (MPEG-PS)
        try:
            import subprocess
            import tempfile as _tf

            raw = bytearray()
            started = time.monotonic()
            with client.open_stream(serial, source=AutoClipSource(mode="cloud", timeout=10.0)) as stream:
                for packet in stream.iter_media_packets():
                    raw += getattr(packet, "body", b"") or b""
                    if len(raw) > 3_000_000 or time.monotonic() - started > 7:
                        break
            work = _tf.mkdtemp(prefix="ezvizraw")
            src = os.path.join(work, "raw.ps")
            with open(src, "wb") as fh:
                fh.write(raw)
            ffmpeg = params.get("ffmpeg") or "ffmpeg"
            ffprobe = os.path.join(os.path.dirname(ffmpeg), "ffprobe") if os.path.dirname(ffmpeg) else "ffprobe"
            probe = subprocess.run([ffprobe, "-v", "error", "-show_entries", "stream=codec_name,codec_type,width,height,r_frame_rate",
                                    "-of", "json", "-f", "mpeg", src], capture_output=True, text=True, timeout=30)
            ts = os.path.join(work, "out.ts")
            conv = subprocess.run([ffmpeg, "-v", "error", "-y", "-f", "mpeg", "-i", src, "-map", "0:v", "-c", "copy", "-f", "mpegts", ts],
                                  capture_output=True, text=True, timeout=60)
            jpg = os.path.join(work, "snap.jpg")
            snap = subprocess.run([ffmpeg, "-v", "error", "-y", "-f", "mpeg", "-i", src, "-frames:v", "1", jpg],
                                  capture_output=True, text=True, timeout=60)
            out["raw"] = {
                "bytes": len(raw), "seconds": round(time.monotonic() - started, 1),
                "ps_headers": raw.count(b"\x00\x00\x01\xba"),
                "probe": (probe.stdout or probe.stderr)[:600],
                "ts_bytes": os.path.getsize(ts) if os.path.exists(ts) else 0,
                "ts_err": conv.stderr[-300:],
                "jpg_bytes": os.path.getsize(jpg) if os.path.exists(jpg) else 0,
                "jpg_err": snap.stderr[-300:],
            }
            if os.path.exists(jpg) and params.get("eq_media_dir"):
                import shutil
                shutil.copy(jpg, os.path.join(params["eq_media_dir"], "diag.jpg"))
        except Exception as err:  # noqa: BLE001
            out["raw_error"] = f"{type(err).__name__}: {err}"[:300]
        # 2) Clé de chiffrement du flux (jamais renvoyée, seulement sa présence)
        key = None
        try:
            resp = client.get_cam_key(serial)
            key = resp.get("encryptkey") if isinstance(resp, dict) else (resp if isinstance(resp, str) else None)
            out["cam_key"] = {"ok": bool(key), "len": len(key) if key else 0, "keys": sorted(resp.keys())[:10] if isinstance(resp, dict) else str(type(resp))}
        except Exception as err:  # noqa: BLE001
            out["cam_key_error"] = f"{type(err).__name__}: {err}"[:300]
        # 3) Essais de lecture MPEG-TS
        trials = []
        variants: list[tuple[str, dict[str, Any]]] = []
        if key and params.get("with_key"):
            variants.append(("principal+clé", {"media_key": key}))
        for label, extra in variants:
            trial: dict[str, Any] = {"essai": label}
            started = time.monotonic()
            size = 0
            try:
                live = open_live_mpegts_stream(
                    client, serial, ffmpeg_path=params.get("ffmpeg") or "ffmpeg",
                    source=AutoClipSource(mode="cloud", timeout=12.0), **extra,
                )
                try:
                    while time.monotonic() - started < 8:
                        chunk = live.read(65536)
                        if not chunk:
                            break
                        size += len(chunk)
                finally:
                    live.close()
            except Exception as err:  # noqa: BLE001
                trial["error"] = f"{type(err).__name__}: {err}"[:300]
            trial["bytes"] = size
            trial["seconds"] = round(time.monotonic() - started, 1)
            trials.append(trial)
            if size > 50000:
                break
        out["trials"] = trials
        out["token"] = final_token(client, holder)
        return out
    finally:
        client.close_session()


def _relay_action(params: dict[str, Any], action: str) -> dict[str, Any]:
    from pyezvizapi import EzvizCamera

    relay = params.get("relay") or "gate"
    if relay not in ("gate", "door"):
        return error_result("Relais inconnu : choisissez « gate » (portail) ou « door » (porte).")
    client, holder = build_client(params)
    try:
        ensure_session(client, params)
        serial = find_serial(client, params.get("serial"))
        camera = EzvizCamera(client, serial)
        method = getattr(camera, f"{relay}_{action}", None)
        if method is None:
            return error_result("Cette version de pyezvizapi ne gère pas cette commande.")
        method()
        return {"status": "ok", "serial": serial, "relay": relay, "token": final_token(client, holder)}
    except LookupError as err:
        return error_result(str(err))
    finally:
        client.close_session()


def cmd_unlock(params: dict[str, Any]) -> dict[str, Any]:
    return _relay_action(params, "unlock")


def cmd_lock(params: dict[str, Any]) -> dict[str, Any]:
    return _relay_action(params, "lock")


# --------------------------------------------------------------------------- #
# Connexion interactive (processus de fond)
# --------------------------------------------------------------------------- #
class StateChannel:
    """Dialogue avec PHP par fichiers JSON (écritures atomiques)."""

    def __init__(self, directory: str) -> None:
        self.directory = directory
        self.state_path = os.path.join(directory, "state.json")
        self.answer_path = os.path.join(directory, "answer.json")

    def write(self, status: str, **fields: Any) -> None:
        payload = {"status": status, "ts": int(time.time()), **fields}
        handle = tempfile.NamedTemporaryFile(
            "w", encoding="utf-8", dir=self.directory, prefix=".state.", delete=False
        )
        try:
            json.dump(payload, handle, ensure_ascii=False)
            handle.flush()
            os.fsync(handle.fileno())
            handle.close()
            os.chmod(handle.name, 0o600)
            os.replace(handle.name, self.state_path)
        finally:
            if os.path.exists(handle.name):
                os.unlink(handle.name)

    def wait_answer(self) -> str:
        deadline = time.monotonic() + LOGIN_WAIT_SECONDS
        while time.monotonic() < deadline:
            if os.path.exists(self.answer_path):
                try:
                    with open(self.answer_path, encoding="utf-8") as stream:
                        data = json.load(stream)
                except (OSError, ValueError):
                    time.sleep(0.2)
                    continue
                os.unlink(self.answer_path)
                if data.get("cancel"):
                    raise InterruptedError("Connexion annulée.")
                return str(data.get("value", "")).strip()
            time.sleep(0.5)
        raise TimeoutError("Aucune réponse reçue dans les 5 minutes : relancez la connexion.")


def cmd_login(state_dir: str) -> int:
    channel = StateChannel(state_dir)
    params_path = os.path.join(state_dir, "params.json")
    try:
        with open(params_path, encoding="utf-8") as stream:
            params = json.load(stream)
    except (OSError, ValueError) as err:
        channel.write("error", message=f"Paramètres de connexion illisibles : {err}")
        return 1
    finally:
        try:
            os.unlink(params_path)  # contient le mot de passe
        except OSError:
            pass

    trace: list[str] = [
        f"identifiant : {len(str(params.get('account') or ''))} caractères",
        f"mot de passe reçu : {len(str(params.get('password') or ''))} caractères",
        f"méthode : {'v5' if params.get('login_api') == 'v5' else 'v6'}",
        f"serveur : {params.get('url') or 'apiieu.ezvizlife.com'}",
    ]
    channel.write("running", message="Connexion à Ezviz en cours…")
    client = None
    try:
        from pyezvizapi.cli.auth import login_with_verification

        client, holder = build_client(params, use_token=False)
        use_push = params.get("push", True) is not False
        trace.append(f"notifications push : {'demandées' if use_push else 'désactivées'}")

        def traced_login(*args: Any, **kwargs: Any):
            if kwargs.get("captcha") is not None:
                step = "connexion avec CAPTCHA"
            elif args or kwargs.get("sms_code") is not None:
                step = "connexion avec code de vérification"
            else:
                step = "connexion initiale"
            authenticate = client.enable_channel99 if use_push else client.login
            try:
                result = authenticate(*args, **kwargs)
            except Exception as err:
                trace.append(
                    f"{step} → refus Ezviz code {getattr(err, 'code', '?')} "
                    f"({getattr(err, 'reason', '') or type(err).__name__}), "
                    f"serveur {client._token.get('api_url')}"
                )
                raise
            trace.append(f"{step} → OK, serveur {client._token.get('api_url')}")
            return result

        def answer_captcha(challenge) -> str:
            trace.append("CAPTCHA demandé")
            channel.write(
                "captcha",
                message="Recopiez les 4 caractères de l'image.",
                image=base64.b64encode(challenge.image).decode("ascii"),
                content_type=challenge.content_type,
            )
            return channel.wait_answer()

        def ask_code(_prompt: str = "") -> str:
            trace.append("code de vérification demandé")
            channel.write(
                "mfa",
                message=(
                    "Ezviz a envoyé un code de vérification (e-mail ou SMS). "
                    "Saisissez-le ci-dessous."
                ),
            )
            return channel.wait_answer()

        builtins.input = ask_code  # le helper de la librairie lit le code via input()

        def run_login() -> None:
            login_with_verification(
                traced_login,
                mfa_channel=params.get("mfa_channel") or None,
                mfa_account=params.get("mfa_account") or None,
                fetch_captcha=client.get_captcha,
                send_mfa=client.send_mfa_code,
                answer_captcha=answer_captcha,
                cancel_captcha=client.cancel_captcha,
            )

        from pyezvizapi.exceptions import EzvizLoginError

        try:
            run_login()
        except (EzvizLoginError, InterruptedError, TimeoutError):
            raise
        except Exception as err:  # profil push refusé : connexion classique
            if not use_push:
                raise
            trace.append(f"profil push refusé ({type(err).__name__}) : connexion classique")
            client.close_session()
            client, holder = build_client(params, use_token=False)
            use_push = False
            run_login()
        token = final_token(client, holder)
        if not token or not token.get("session_id"):
            channel.write("error", message="Connexion terminée sans session valide.", trace=trace)
            return 1
        channel.write("done", message="Connecté à Ezviz.", token=token, trace=trace)
        return 0
    except InterruptedError as err:
        channel.write("error", message=str(err), cancelled=True, trace=trace)
        return 1
    except TimeoutError as err:
        channel.write("error", message=str(err), trace=trace)
        return 1
    except Exception as err:  # noqa: BLE001 - tout est renvoyé à l'utilisateur
        result = describe_exception(err)
        trace.append(f"erreur finale : {type(err).__name__}")
        channel.write(
            "error",
            message=result["message"],
            reason=result.get("reason"),
            code=result.get("code"),
            trace=trace,
        )
        return 1
    finally:
        if client is not None:
            client.close_session()


# --------------------------------------------------------------------------- #
COMMANDS = {
    "selftest": cmd_selftest,
    "devices": cmd_devices,
    "unlock": cmd_unlock,
    "lock": cmd_lock,
    "probe": cmd_probe,
    "streamtest": cmd_streamtest,
    "livediag": cmd_livediag,
}


def main(argv: list[str] | None = None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    logging.basicConfig(level=logging.WARNING, stream=sys.stderr, format="%(levelname)s %(message)s")
    if not argv:
        emit(error_result("Commande manquante."))
        return 2
    command = argv[0]

    if command == "login":
        if len(argv) < 3 or argv[1] != "--state-dir":
            emit(error_result("Usage : login --state-dir <dossier>"))
            return 2
        return cmd_login(argv[2])

    handler = COMMANDS.get(command)
    if handler is None:
        emit(error_result(f"Commande inconnue : {command}"))
        return 2
    try:
        params = read_stdin_json()
        result = handler(params)
    except Exception as err:  # noqa: BLE001
        try:
            result = describe_exception(err)
        except Exception:  # librairie absente
            result = error_result(f"Librairie pyezvizapi indisponible : {err}", dependency=True)
    emit(result)
    return 0 if result.get("status") == "ok" else 1


if __name__ == "__main__":
    sys.exit(main())
