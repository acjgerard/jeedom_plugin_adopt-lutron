"""Local daemon. stdin/stdout are private pipes to Jeedom; RPC is a private Unix socket."""
import asyncio
import errno
import secrets
import json
import logging
import os
import signal
import sys
import time
from collections import deque
from pathlib import Path

from model import endpoint, ROLES, SCHEMA, SPEEDS, MAX_POINTS, percent


class Demo:
    def __init__(self, service):
        self.s = service

    async def session(self):
        for key, role, name in (("out:1", "dimmer", "Plafonnier"), ("out:2", "switch", "Applique"),
                               ("out:3", "shade", "Store"), ("device:4:1", "button", "Clavier · Touche 1"),
                               ("group:5", "group", "Présence"), ("scene:6", "scene", "Accueil")):
            self.s.register(endpoint(key, role, name, "Atelier démo"))
        for key, cmd, value in (("out:1","level",30),("out:2","state",0),("out:3","position",25),
                                ("group:5","occupancy","Libre")):
            self.s.value(key, cmd, value)
        self.s.status(True, "Démonstration locale. Six points fictifs.")
        await asyncio.Future()

    async def action(self, item, cmd, val):
        key = item["key"]
        if cmd == "tap":
            for event in ("Appui", "Relâchement"):
                self.s.value(key, "event", event)
        elif cmd == "activate":
            self.s.value("out:1","level",65)
        elif cmd in ("setposition", "close", "open"):
            self.s.value(key, "position", val if cmd == "setposition" else int(cmd == "close") * 100)
        elif cmd != "stop":
            dimmer = item["role"] == "dimmer"
            self.s.value(key, "level" if dimmer else "state", val if cmd == "setlevel" else int(cmd == "on") * (100 if dimmer else 1))
        return "Commande simulée."


class Service:
    def __init__(self, cfg):
        self.cfg = cfg
        self.points = {}
        self.live = False
        self.message = "Démarrage."
        self.events = deque(maxlen=30)
        self.samples = deque(maxlen=16)
        self.active = set()
        self.stopping = asyncio.Event()
        self.wake = asyncio.Event()
        self.adapter = None
        self.pair_task = None
        self.action_lock = asyncio.Lock()
        self.token = None
        self.supervisor = None
        self.pair_saved = None
        self.incoming = b""

    def emit(self, kind, **data):
        print(json.dumps(dict(kind=kind, **data), ensure_ascii=True), flush=True)

    def note(self, message):
        self.events.append({"time": int(time.time()), "text": str(message)[:230]})

    def status(self, live, message):
        self.live, self.message = bool(live), message
        self.note(message)
        self.emit("status", online=int(live), message=message)

    def register(self, item):
        key = item["key"]
        if key not in self.points and len(self.points) >= MAX_POINTS:
            raise ValueError("Limite de 2 000 points atteinte.")
        if item != self.points.get(key):
            self.emit("point", point=item)
        self.points[key] = item
        self.active.add(key)

    def value(self, key, cmd, value):
        self.samples.append({"time":int(time.time()), "key":key, "cmd":cmd, "value":value})
        self.emit("value", key=key, cmd=cmd, value=value)

    @staticmethod
    def explain(exc):
        if isinstance(exc, asyncio.TimeoutError):
            return "Délai dépassé. Vérifiez l’adresse, le port et l’accès au processeur."
        return (str(exc) or type(exc).__name__)[:250]

    async def supervise(self):
        delay = 3
        while True:
            self.active.clear()
            mode = self.cfg["mode"]
            try:
                if mode == "demo":
                    self.adapter = Demo(self)
                elif mode == "lip":
                    from lip import Lip
                    self.adapter = Lip(self)
                    for item in self.cfg["points"]:
                        self.register(item)
                else:
                    from leap_client import Leap, dependency
                    dependency()
                    if not self.cfg.get("pairing"):
                        self.status(False, "Appairage LEAP requis.")
                        await self.wake.wait()
                        self.wake.clear()
                        continue
                    self.adapter = Leap(self)
                await self.adapter.session()
            except Exception as exc:
                if self.live:
                    delay = 3
                self.status(False, self.explain(exc))
            self.adapter = None
            try:
                await asyncio.wait_for(self.wake.wait(), delay)
            except asyncio.TimeoutError:
                pass
            self.wake.clear()
            delay = min(delay * 2, 45)

    def read_parent(self):
        data = os.read(sys.stdin.fileno(), 4096)
        if not data:
            self.stopping.set()
            return
        self.incoming += data
        while b"\n" in self.incoming:
            line, self.incoming = self.incoming.split(b"\n", 1)
            if line == b"pair-saved" and self.pair_saved is not None and not self.pair_saved.done():
                self.pair_saved.set_result(True)

    async def pairing(self):
        from leap_client import pair
        try:
            self.status(False, "Ouverture de la session d’appairage.")
            credentials = await pair(self.cfg["host"], lambda: self.status(False, "Appuyez brièvement sur le bouton d’appairage du processeur."))
            self.pair_saved = asyncio.get_running_loop().create_future()
            self.emit("paired", credentials=credentials)
            try:
                await asyncio.wait_for(self.pair_saved, 12)
            except asyncio.TimeoutError:
                raise RuntimeError("Jeedom n’a pas confirmé la sauvegarde du certificat.") from None
            self.cfg["pairing"] = credentials
            self.note("Certificat d’appairage enregistré dans Jeedom.")
            self.supervisor.cancel()
            await asyncio.gather(self.supervisor, return_exceptions=True)
            self.supervisor = asyncio.create_task(self.supervise())
        except Exception as exc:
            self.status(False, "Appairage : " + self.explain(exc))

    async def request(self, req):
        op = req.get("op")
        if op == "status":
            return {"online":self.live, "message":self.message, "mode":self.cfg["mode"],
                    "points":len(self.active), "events":list(self.events), "samples":list(self.samples), "profile":self.cfg["profile"]}
        if op == "stop":
            self.stopping.set()
            return True
        if req.get("profile") != self.cfg["profile"]:
            raise ValueError("La configuration a changé. Rechargez la page.")
        if op == "pair":
            if self.cfg["mode"] != "leap":
                raise ValueError("Sélectionnez le protocole LEAP.")
            if self.live:
                return "Le certificat est déjà accepté et la passerelle est en ligne."
            from leap_client import dependency
            dependency()
            if self.pair_task and not self.pair_task.done():
                return "Appairage déjà en cours."
            self.pair_task = asyncio.create_task(self.pairing())
            return "Appairage lancé. Suivez le diagnostic."
        if op != "action":
            raise ValueError("Opération inconnue.")
        async with self.action_lock:
            if not self.live or self.adapter is None:
                raise RuntimeError("Passerelle hors ligne.")
            if not self.cfg.get("write") and self.cfg["mode"] != "demo":
                raise PermissionError("Lecture seule. Autorisez les commandes dans la configuration.")
            key, cmd = req.get("key"), req.get("cmd")
            item = self.points.get(key)
            if key not in self.active or not item or cmd not in ROLES[item["role"]][1:] or SCHEMA["commands"][cmd][1] != "action":
                raise ValueError("Commande indisponible sur ce point.")
            value = req.get("value")
            subtype = SCHEMA["commands"][cmd][2]
            if subtype == "slider":
                value = percent(value)
            if subtype == "select" and value not in SPEEDS:
                raise ValueError("Vitesse inconnue.")
            return await asyncio.wait_for(self.adapter.action(item,cmd,value), 8)

    async def handle(self, reader, writer):
        try:
            req = json.loads(await asyncio.wait_for(reader.readline(), 3))
            if self.token and not secrets.compare_digest(self.token, str(req.get("token", ""))):
                raise PermissionError("Accès au démon refusé.")
            resp = {"ok": True, "result": await self.request(req)}
        except Exception as exc:
            resp = {"ok": False, "error": self.explain(exc)}
        try:
            writer.write((json.dumps(resp) + "\n").encode())
            await writer.drain()
        except (ConnectionError, OSError):
            pass
        finally:
            writer.close()


async def write_events(queue):
    loop = asyncio.get_running_loop()
    transport, proto = await loop.connect_write_pipe(asyncio.streams.FlowControlMixin, sys.stdout.buffer)
    writer = asyncio.StreamWriter(transport, proto, None, loop)
    try:
        while True:
            msg = await queue.get()
            writer.write((json.dumps(msg, ensure_ascii=True) + "\n").encode("ascii"))
            await writer.drain()
            queue.task_done()
    finally:
        writer.close()


async def run(path):
    line = sys.stdin.buffer.readline()
    cfg = json.loads(line)
    os.umask(0o077)
    service = Service(cfg)
    # Large Lutron projects can enumerate faster than Jeedom creates SQL commands.
    # Keep socket polling and pairing responsive while the private pipe drains.
    events = asyncio.Queue()
    service.emit = lambda kind, **data: events.put_nowait(dict(kind=kind, **data))
    output = asyncio.create_task(write_events(events))
    output.add_done_callback(lambda _: service.stopping.set())
    loop = asyncio.get_running_loop()
    loop.add_reader(sys.stdin.fileno(), service.read_parent)
    for sig in (signal.SIGTERM, signal.SIGINT):
        loop.add_signal_handler(sig, service.stopping.set)
    descriptor = path.with_name("loopback.json")
    descriptor.unlink(missing_ok=True)
    path.unlink(missing_ok=True)
    # Some container policies permit loopback TCP but disable AF_UNIX.
    try:
        server = await asyncio.start_unix_server(service.handle, path=str(path), limit=8192)
    except OSError as exc:
        if exc.errno not in (errno.EPERM, errno.EACCES, errno.EAFNOSUPPORT, errno.ENAMETOOLONG) and "path too long" not in str(exc):
            raise
        service.token = secrets.token_hex(32)
        server = await asyncio.start_server(service.handle, "127.0.0.1", 0, limit=8192)
        port = server.sockets[0].getsockname()[1]
        temp = descriptor.with_suffix(".tmp")
        temp.write_text(json.dumps({"port":port, "token":service.token}), encoding="ascii")
        temp.replace(descriptor)
    try:
        async with server:
            service.supervisor = asyncio.create_task(service.supervise())
            await service.stopping.wait()
            service.supervisor.cancel()
            if service.pair_task:
                service.pair_task.cancel()
            await asyncio.gather(service.supervisor, *([service.pair_task] if service.pair_task else []), return_exceptions=True)
    finally:
        if not output.done():
            try:
                await asyncio.wait_for(events.join(), 1)
            except asyncio.TimeoutError:
                pass
        output.cancel()
        await asyncio.gather(output, return_exceptions=True)
        path.unlink(missing_ok=True)
        descriptor.unlink(missing_ok=True)


if __name__ == "__main__":
    logging.basicConfig(level=logging.CRITICAL)
    asyncio.run(run(Path(sys.argv[1])))
