"""Read a local Lutron XML project or a semicolon-separated commissioning list."""
import csv
import io
import json
import sys
import xml.etree.ElementTree as ET

from model import mapped, MAX_POINTS

MAX_BYTES = 2 * 1024 * 1024


def xml_points(text):
    if "<!DOCTYPE" in text.upper() or "<!ENTITY" in text.upper():
        raise ValueError("Les déclarations DTD et entités sont exclues.")
    root = ET.fromstring(text)
    for node in root.iter():
        node.tag = node.tag.rsplit("}", 1)[-1]
    groups = {node.get("OccupancyGroupNumber") for node in root.iter("OccupancyGroup")}
    for area in root.iter("Area"):
        room = area.get("Name", "")
        aid = area.get("IntegrationID", "0")
        assigned = area.get("OccupancyGroupAssignedToID")
        if aid != "0" and assigned and assigned != "0" and assigned in groups:
            yield mapped("group", aid, None, "Présence", room)
        for out in area.findall("./Outputs/Output"):
            if out.get("IntegrationID") in (None, "", "0"):
                continue
            typ = out.get("OutputType", "").upper()
            role = "observe"
            if typ in ("SYSTEM_SHADE", "SHADE"):
                role = "shade"
            elif typ in ("CCO_MAINTAINED", "NON_DIM", "NON_DIMMED", "SWITCHED", "NON_DIM_LIGHT", "NON_DIM_MOTOR"):
                role = "switch"
            elif typ in ("INC", "INCANDESCENT", "MLV", "ELV", "AUTO_DETECT", "DIMMED",
                         "INCANDESCENT_DIMMED", "FLUORESCENT_DIMMED", "LED", "0-10V"):
                role = "dimmer"
            yield mapped(role, out.get("IntegrationID"), None, out.get("Name"), room, typ)
        for device in area.findall("./DeviceGroups//Device"):
            if device.get("IntegrationID") in (None, "", "0"):
                continue
            for comp in device.findall("./Components/Component"):
                kind = comp.get("ComponentType")
                if kind not in ("BUTTON", "LED"):
                    continue
                number = comp.get("ComponentNumber")
                button = comp.find("Button")
                engraving = button.get("Engraving") if button is not None else ""
                name = (device.get("Name") or "Clavier") + " · " + (engraving or kind + " " + str(number))
                yield mapped("button" if kind == "BUTTON" else "led", device.get("IntegrationID"),
                             number, name, room, device.get("DeviceType"))


def json_points(text):
    report = json.loads(text)
    if not isinstance(report, dict):
        raise ValueError("Rapport JSON Lutron invalide.")
    body = report.get("Body", report)
    entries = body.get("LIPIdList", body) if isinstance(body, dict) else {}
    if not isinstance(entries, dict):
        raise ValueError("Liste LIPIdList absente.")
    def area(item):
        val = item.get("Area", "")
        return val.get("Name", "") if isinstance(val, dict) else val
    for zone in entries.get("Zones", []):
        if not isinstance(zone, dict):
            raise ValueError("Zone JSON invalide.")
        # An integration report may omit the load type. Never infer it from its name.
        yield mapped("observe", zone.get("ID"), None, zone.get("Name"), area(zone))
    for device in entries.get("Devices", []):
        if not isinstance(device, dict):
            raise ValueError("Appareil JSON invalide.")
        for button in device.get("Buttons", []):
            if not isinstance(button, dict):
                raise ValueError("Bouton JSON invalide.")
            number = button.get("Number")
            title = (device.get("Name") or "Clavier") + " · " + (button.get("Name") or ("Touche " + str(number)))
            yield mapped("button", device.get("ID"), number, title, area(device))


def csv_points(text):
    rows = csv.DictReader(io.StringIO(text), delimiter=";")
    if not {"type", "id", "composant", "nom", "piece"}.issubset(rows.fieldnames or []):
        raise ValueError("En-tête CSV attendu : type;id;composant;nom;piece")
    for idx, row in enumerate(rows, 2):
        try:
            yield mapped(row["type"].strip(), row["id"], row["composant"], row["nom"], row["piece"])
        except (ValueError, AttributeError) as error:
            raise ValueError(f"Ligne {idx} : {error}") from None


def parse(raw):
    if len(raw) > MAX_BYTES:
        raise ValueError("Rapport trop volumineux (2 Mio maximum).")
    # Decode before checking declarations, including exports in UTF-16.
    if raw.startswith((b"\xff\xfe", b"\xfe\xff")):
        text = raw.decode("utf-16")
    else:
        try:
            text = raw.decode("utf-8-sig")
        except UnicodeDecodeError:
            text = raw.decode("cp1252")
    if "\x00" in text:
        raise ValueError("Encodage du rapport non reconnu.")
    rows = {}
    first = text.lstrip()[:1]
    parser = {"<": xml_points, "{": json_points}.get(first, csv_points)
    for item in parser(text):
        if item["key"] in rows and item != rows[item["key"]]:
            raise ValueError("Définition en double pour " + item["key"])
        rows[item["key"]] = item
        if len(rows) > MAX_POINTS:
            raise ValueError("Limite de 2 000 points par installation.")
    if not rows:
        raise ValueError("Aucun point reconnu. Utilisez la saisie manuelle ou le CSV.")
    return list(rows.values())


if __name__ == "__main__":
    try:
        print(json.dumps({"points": parse(sys.stdin.buffer.read(MAX_BYTES + 1))}, ensure_ascii=False))
    except (ValueError, ET.ParseError, csv.Error, TypeError, RecursionError) as exc:
        print(json.dumps({"error": str(exc)[:240]}, ensure_ascii=False))
        sys.exit(1)
