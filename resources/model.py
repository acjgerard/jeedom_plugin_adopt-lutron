"""Common endpoint model used by the Jeedom service and the report importer."""
import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parent
SCHEMA = json.loads((ROOT / "profiles.json").read_text(encoding="utf-8"))
ROLES = SCHEMA["roles"]
SPEEDS = ("Off", "Low", "Medium", "MediumHigh", "High")
MAX_POINTS = 2000


def identifier(value):
    text = str(value).strip()
    if not re.fullmatch(r"[1-9][0-9]{0,8}", text):
        raise ValueError("Identifiant Lutron invalide.")
    return text


def label(value):
    return " ".join(str(value or "").split())[:110]


def endpoint(key, role, name, area="", model=""):
    return {"key": key, "role": role, "name": label(name) or key,
            "area": label(area), "model": label(model)}


def mapped(role, number, component, name, area="", model=""):
    number = identifier(number)
    if role in ("dimmer", "switch", "shade", "observe"):
        key = "out:" + number
    elif role in ("button", "contact", "led"):
        key = "device:" + number + ":" + identifier(component)
    elif role == "group":
        key = "group:" + number
    else:
        raise ValueError("Type LIP inconnu.")
    return endpoint(key, role, name, area, model)


def percent(value):
    if isinstance(value, bool):
        raise ValueError("Pourcentage attendu entre 0 et 100.")
    try:
        number = float(value)
    except (TypeError, ValueError):
        number = -1
    if not 0 <= number <= 100:
        raise ValueError("Pourcentage attendu entre 0 et 100.")
    return round(number, 2)


def level_info(role, level):
    level = percent(level)
    if role == "shade":
        return "position", round(100 - level, 2)
    if role in ("switch", "led"):
        return "state", int(level > 0)
    return "level", level
