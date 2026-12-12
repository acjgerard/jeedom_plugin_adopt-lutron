"""Adapter from the authenticated LEAP session to Jeedom's point model."""
import asyncio
import sys
import tempfile
from pathlib import Path
from functools import partial

from model import ROOT, endpoint, level_info, percent

WHEEL = ROOT / "vendor" / "pylutron_caseta-0.30.1-py3-none-any.whl"
sys.path.insert(0, str(WHEEL))


def dependency():
    if sys.version_info < (3, 11):
        raise RuntimeError("LEAP demande Python 3.11 ou supérieur dans ce plugin.")
    try:
        from pylutron_caseta import pairing, smartbridge
    except ImportError as exc:
        raise RuntimeError("Installez les dépendances LEAP depuis la configuration du plugin.") from exc
    return pairing, smartbridge.Smartbridge


async def pair(host, ready):
    pairing, _ = dependency()
    return await asyncio.wait_for(pairing.async_pair(host, ready), 110)


class Leap:
    def __init__(self, service):
        self.s = service
        self.bridge = None

    async def session(self):
        _, implementation = dependency()
        certs = self.s.cfg.get("pairing") or {}
        if not all(certs.get(k) for k in ("cert", "ca", "key")):
            raise RuntimeError("Appairage LEAP requis.")
        disconnected = asyncio.Event()
        with tempfile.TemporaryDirectory(prefix="lutron-tls-") as directory:
            paths = [Path(directory, k + ".pem") for k in ("key", "cert", "ca")]
            for key, path in zip(("key", "cert", "ca"), paths):
                path.write_text(certs[key], encoding="ascii")
            self.bridge = implementation.create_tls(self.s.cfg["host"], *(str(p) for p in paths),
                                                    port=self.s.cfg["port"], on_disconnect_callback=disconnected.set)
            try:
                await asyncio.wait_for(self.bridge.connect(), 120)
                self.inventory()
                self.s.status(True, "Session LEAP authentifiée. Inventaire reçu.")
                await disconnected.wait()
                raise ConnectionError("Session LEAP interrompue.")
            finally:
                await self.bridge.close()

    def inventory(self):
        b = self.bridge
        supported = set()
        processor = b.get_devices().get("1", {})
        processor_taps = processor.get("type") in ("RadioRa3Processor", "HWQSProcessor", "AthenaProcessor")
        if processor.get("model"):
            self.s.note("Passerelle détectée : " + str(processor["model"]))
        for domain, role in (("light", "dimmer"), ("switch", "switch"), ("cover", "shade"), ("fan", "fan")):
            for d in b.get_devices_by_domain(domain):
                idx = str(d["device_id"])
                kind = d["type"]
                actual = role
                if kind == "KeypadLED":
                    actual = "led"
                elif not d.get("zone"):
                    continue
                elif kind == "OpenCloseStop":
                    actual = "motor"
                elif "TiltOnly" in kind or kind == "Tilt":
                    actual = "tilt"
                key = "device:" + idx
                parent = b.devices.get(d.get("parent_device"), {})
                area = b.areas.get(d.get("area") or parent.get("area"), {}).get("name", "")
                name = d.get("device_name") or d.get("name")
                if parent and actual == "led":
                    name = (parent.get("device_name") or parent.get("name", "")) + " · " + str(name)
                self.s.register(endpoint(key, actual, name, area, d.get("model") or kind))
                supported.add(idx)
                callback = partial(self.device_value, key, idx, actual)
                b.add_subscriber(idx, callback)
                callback()
        for idx, btn in b.get_buttons().items():
            parent = b.devices.get(btn.get("parent_device"), {})
            area = b.areas.get(parent.get("area"), {}).get("name", "")
            title = parent.get("device_name") or parent.get("name") or "Clavier"
            name = btn.get("button_name") or ("Touche " + str(btn.get("button_number", idx)))
            key = "button:" + idx
            role = "button" if processor_taps or btn.get("type") == "PhantomKeypad" else "buttonInfo"
            self.s.register(endpoint(key, role, title + " · " + name, area, btn.get("model")))
            b.add_button_subscriber(idx, partial(self.button_value, key))
        for idx, scene in b.get_scenes().items():
            self.s.register(endpoint("scene:" + idx, "scene", scene["name"]))
        for idx, group in b.occupancy_groups.items():
            key = "group:" + idx
            area = b.areas.get(group.get("area"), {}).get("name", "")
            self.s.register(endpoint(key, "group", "Présence", area))
            callback = partial(self.group_value, key, idx)
            b.add_occupancy_subscriber(idx, callback)
            callback()
        unknown = {d.get("type") or "?" for i, d in b.get_devices().items()
                   if i != "1" and i not in supported and d.get("zone")}
        if unknown:
            self.s.note("Types de zones sans profil : " + ", ".join(sorted(unknown)))

    def group_value(self, key, idx):
        status = self.bridge.occupancy_groups[idx].get("status")
        self.s.value(key, "occupancy", {"Occupied": "Occupé", "Unoccupied": "Libre"}.get(status, "Inconnu"))

    def button_value(self, key, status):
        names = {"Press": "Appui", "Release": "Relâchement", "MultiTap": "Appui multiple", "LongHold": "Maintien"}
        self.s.value(key, "event", names.get(status, str(status)))

    def device_value(self, key, idx, role):
        d = self.bridge.get_device_by_id(idx)
        if role == "fan":
            if d.get("fan_speed"):
                self.s.value(key, "speed", d["fan_speed"])
        elif role == "tilt":
            if d.get("tilt") is not None and d["tilt"] >= 0:
                self.s.value(key, "tilt", d["tilt"])
        elif role != "motor" and d.get("current_state") is not None and d["current_state"] >= 0:
            cmd, value = level_info(role, d["current_state"])
            self.s.value(key, cmd, value)

    async def action(self, item, command, value):
        idx = item["key"].split(":")[1]
        b = self.bridge
        if command in ("on", "off", "setlevel", "setposition"):
            level = {"on": 100, "off": 0}.get(command)
            if level is None:
                level = round(percent(value))
                if command == "setposition":
                    level = 100 - level
            await b.set_value(idx, level)
        elif command in ("open", "close"):
            if item["role"] == "motor":
                await (b.raise_cover(idx) if command == "open" else b.lower_cover(idx))
            else:
                await b.set_value(idx, 100 if command == "open" else 0)
        elif command == "stop":
            await b.stop_cover(idx)
        elif command == "settilt":
            await b.set_tilt(idx, round(percent(value)))
        elif command == "setspeed":
            await b.set_fan(idx, value)
        elif command == "activate":
            await b.activate_scene(idx)
        elif command == "tap":
            await b.tap_button(idx)
        else:
            raise ValueError("Action LEAP inconnue.")
        return "Ordre accepté par la passerelle LEAP."
