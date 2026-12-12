"""One persistent authenticated LIP connection to the nominated processor."""
import asyncio
import contextlib
import re
import time

from model import endpoint, identifier, level_info, percent

PROMPT = re.compile(rb"(?:GNET|QNET|QSE|LNET|QNWK|TNET)>\s*", re.I)
GESTURES = {"3": "Appui", "4": "Relâchement", "5": "Maintien", "6": "Double appui",
            "32": "Fin de maintien"}
OCCUPANCY = {"3": "Occupé", "4": "Libre", "255": "Inconnu"}


class TelnetText:
    """Strip Telnet negotiation, including commands split across TCP packets."""
    def __init__(self):
        self.state = "text"
        self.option = 0

    def decode(self, raw):
        text = bytearray()
        replies = bytearray()
        for b in raw:
            if self.state == "text":
                if b == 255:
                    self.state = "iac"
                else:
                    text.append(b)
            elif self.state == "iac":
                if b in (251, 252, 253, 254):
                    self.option = b
                    self.state = "option"
                elif b == 250:
                    self.state = "sub"
                else:
                    if b == 255:
                        text.append(b)
                    self.state = "text"
            elif self.state == "option":
                if self.option in (251, 253):
                    replies.extend((255, 254 if self.option == 251 else 252, b))
                self.state = "text"
            elif self.state == "sub":
                if b == 255:
                    self.state = "subiac"
            elif self.state == "subiac":
                self.state = "text" if b == 240 else "sub"
        return bytes(text), bytes(replies)


class Lip:
    def __init__(self, service):
        self.s = service
        self.writer = None
        self.io_lock = asyncio.Lock()

    async def read(self):
        while True:
            raw = await self.reader.read(8192)
            if not raw:
                raise ConnectionError("Connexion fermée par la passerelle.")
            text, reply = self.telnet.decode(raw)
            if reply:
                self.writer.write(reply)
                await self.writer.drain()
            if text:
                return text

    async def login(self):
        buffer = b""
        sent_login = sent_password = False
        while True:
            buffer = (buffer + await self.read())[-16384:]
            lower = buffer.lower()
            prompt = PROMPT.search(buffer)
            if prompt:
                return buffer[prompt.end():]
            if b"incorrect" in lower or b"denied" in lower or b"invalid login" in lower:
                raise PermissionError("Compte d’intégration LIP refusé.")
            if re.search(rb"(login|username):\s*$", lower):
                if sent_login:
                    raise PermissionError("Compte d’intégration LIP refusé.")
                await self.send(self.s.cfg["user"])
                sent_login = True
                buffer = b""
            elif re.search(rb"password:\s*$", lower):
                if sent_password:
                    raise PermissionError("Mot de passe LIP refusé.")
                await self.send(self.s.cfg["password"])
                sent_password = True
                buffer = b""

    async def send(self, line):
        if not self.writer or self.writer.is_closing():
            raise ConnectionError("Session LIP interrompue.")
        self.writer.write((line + "\r\n").encode("utf-8"))
        await asyncio.wait_for(self.writer.drain(), 5)

    async def initial_reads(self):
        for kind in (3, 4, 5, 13):
            await self.send(f"#MONITORING,{kind},1")
        await self.send("?SYSTEM,8")
        for item in list(self.s.points.values()):
            query = self.query(item)
            if query:
                await self.send(query)
                await asyncio.sleep(.06)

    @staticmethod
    def query(item):
        parts = item["key"].split(":")
        if parts[0] == "out":
            return f"?OUTPUT,{parts[1]},1"
        if parts[0] == "group":
            return f"?GROUP,{parts[1]},3"
        if item["role"] == "led":
            return f"?DEVICE,{parts[1]},{parts[2]},9"
        return None

    async def session(self):
        cfg = self.s.cfg
        self.telnet = TelnetText()
        self.reader, self.writer = await asyncio.wait_for(
            asyncio.open_connection(cfg["host"], cfg["port"]), 8)
        reads = None
        try:
            buffer = await asyncio.wait_for(self.login(), 15)
            self.s.status(True, "Session LIP authentifiée.")
            reads = asyncio.create_task(self.initial_reads())
            last_rx = time.monotonic()
            while True:
                while b"\n" in buffer or b"\r" in buffer:
                    line, buffer = re.split(rb"[\r\n]", buffer, maxsplit=1)
                    self.receive(line.decode("ascii", "ignore"))
                if len(buffer) > 16384:
                    raise ValueError("Trame LIP trop longue.")
                if reads.done() and not reads.cancelled():
                    reads.result()
                try:
                    data = await asyncio.wait_for(self.read(), 45)
                except asyncio.TimeoutError:
                    if time.monotonic() - last_rx >= 85:
                        raise ConnectionError("Aucune réponse au contrôle de liaison LIP.")
                    await self.send("?SYSTEM,1")
                    continue
                buffer += data
                last_rx = time.monotonic()
        finally:
            if reads:
                reads.cancel()
                await asyncio.gather(reads, return_exceptions=True)
            self.writer.close()
            with contextlib.suppress(OSError):
                await self.writer.wait_closed()
            self.writer = None

    def receive(self, line):
        i = line.find("~")
        if i < 0:
            return
        fields = [v.strip() for v in line[i + 1:].split(",")]
        family = fields[0].upper()
        if family == "SYSTEM" and len(fields) >= 3 and fields[1] == "8":
            self.s.note("Version annoncée : " + re.sub(r"[^a-zA-Z0-9._ -]", "", fields[2])[:65])
            return
        if family == "ERROR":
            self.s.note("Refus LIP, code " + (fields[1] if len(fields) > 1 and fields[1].isdigit() else "?"))
            return
        if family not in ("OUTPUT", "DEVICE", "GROUP") or len(fields) < 4:
            return
        try:
            number = identifier(fields[1])
            if family == "OUTPUT" and fields[2] == "1":
                key = "out:" + number
                value = percent(fields[3])
                if key not in self.s.active:
                    self.s.register(self.s.points.get(key) or endpoint(key, "observe", "Sortie " + number))
                item = self.s.points[key]
                info, value = level_info(item["role"], value)
                self.s.value(key, info, value)
            elif family == "GROUP" and fields[2] == "3" and fields[3] in OCCUPANCY:
                key = "group:" + number
                if key not in self.s.active:
                    self.s.register(self.s.points.get(key) or endpoint(key, "group", "Présence " + number))
                self.s.value(key, "occupancy", OCCUPANCY[fields[3]])
            elif family == "DEVICE":
                component = identifier(fields[2])
                key = "device:" + number + ":" + component
                action = fields[3]
                if key not in self.s.points:
                    self.s.note(f"DEVICE {number}, composant {component}, action {action[:4]}")
                    return
                role = self.s.points[key]["role"]
                if role == "button" and action in GESTURES:
                    self.s.value(key, "event", GESTURES[action])
                elif role == "contact" and action in ("3", "4"):
                    self.s.value(key, "state", int(action == "3"))
                elif role == "led" and action == "9" and len(fields) > 4 and fields[4] in ("0", "1", "2", "3"):
                    self.s.value(key, "state", int(fields[4] != "0"))
        except (ValueError, KeyError):
            self.s.note("Trame LIP non reconnue (" + family + ").")

    async def action(self, item, command, value):
        parts = item["key"].split(":")
        number = parts[1]
        async with self.io_lock:
            if command == "tap":
                base = f"#DEVICE,{number},{parts[2]},"
                await self.send(base + "3")
                await asyncio.sleep(.1)
                await self.send(base + "4")
            else:
                if command == "stop":
                    await self.send(f"#OUTPUT,{number},4")
                else:
                    if command in ("on", "open"):
                        level = 100
                    elif command in ("off", "close"):
                        level = 0
                    elif command == "setlevel":
                        level = percent(value)
                    elif command == "setposition":
                        level = 100 - percent(value)
                    else:
                        raise ValueError("Action LIP non disponible.")
                    await self.send(f"#OUTPUT,{number},1,{level:g}")
                await self.send(f"?OUTPUT,{number},1")
        return "Ordre LIP transmis. Le retour de la passerelle fait foi."
