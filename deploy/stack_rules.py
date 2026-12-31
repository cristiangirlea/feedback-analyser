#!/usr/bin/env python3
"""The rules scripts/check_deploy.sh holds the Compose files to, and its small helpers.

    stack_rules.py rules [--production]     read `docker compose config --format json` on stdin
    stack_rules.py variables COMPOSE... -- TEMPLATE...
                                            every ${NAME} the Compose files read is in a template
    stack_rules.py subnet                   a /24 in 10.x that no Docker network uses (used ones on stdin)
    stack_rules.py ports COUNT              COUNT local ports free for TCP and UDP, one per line

Each command exits 0 when it is satisfied, 1 with its findings on stderr, 2 on a bad call.
"""
import ipaddress
import json
import posixpath
import random
import re
import socket
import sys

# The only service with published ports.
PROXY = "proxy"
# Steps that run to the end and are not restarted; they need no health check.
ONE_OFFS = {"migrate", "db-init", "models", "llm-model"}
# The only services that may sit on a network with a route out: the proxy for the published ports, and
# one fetch of model files for each model.
ROUTES_OUT = {PROXY, "models", "llm-model"}
# The network of the model server's profile, who may be on it, and the services the profile adds.
LLM_NET = "llm_net"
LLM_NET_MEMBERS = {"llm", "app", "worker", "analyst"}  # kept equal to LLM_CALLERS plus llm
LLM_PROFILE = {"llm", "llm-model"}
# The services that call a model server.
LLM_CALLERS = {"app", "worker", "analyst"}
# Where each secret may be: the owning role's password, the two model tokens and the model server's key.
SECRET_HOLDERS = {
    "DB_MIGRATION_PASSWORD": {"migrate", "db-init"},
    "BRIDGE_TOKEN": {"app", "worker", "bridge"},
    "ANALYST_TOKEN": {"app", "worker", "analyst", "db-init"},
    "LLM_API_KEY": {"llm"} | LLM_CALLERS,
    # The installation's key for dedup keys and file fingerprints.
    "IMPORT_DEDUP_KEY": {"app", "worker"},
}
# The uploads volume, its mount point and the only services that may mount it: all three must.
UPLOADS_VOLUME = "uploads"
UPLOADS_TARGET = "/srv/uploads"
UPLOADS_USERS = {"app", "worker", "scheduler"}
# The services that refuse a placeholder key or equal tokens before they start, and the script that does it.
GUARDED = {"app", "worker"}
GUARD = "docker/settings-guard.sh"
# The bridge worker's admission (results kept / seconds kept), docs/design.md, "Bridge additions": the
# product's worker keeps results a shorter time and more of them than the bridge's defaults (300 s, 384).
BRIDGE_ADMISSION = {"BRIDGE_RETENTION_SECONDS": "120", "BRIDGE_RESULT_CAPACITY": "1024"}
# The model files: written by the fetch alone, read by the bridge and, for their manifests, by the worker.
MODELS_VOLUME = "bridge_models"
MODELS_WRITER = "models"
# The masking worker reads the manifests at this setting, which must lie inside its read-only mount of the volume.
MODELS_READER = "worker"
MANIFEST_SETTING = "MASK_MODEL_MANIFEST_DIR"
# The web framework's development server traces each request with its address, which can carry search
# words, to a file in this folder, and rotates it there; the development stack keeps the folder in a
# capped tmpfs in a container without swap, so nothing of it reaches a volume or the host's swap.
WEB_DEV_TRACE_DIR = "/app/.next/dev"


def _positive(value):
    """True for a limit that is a number above zero (-1 and 0 mean unlimited), as a string or a number."""
    try:
        return int(str(value)) > 0
    except ValueError:
        return False


def _memory_limit(service):
    if _positive(service.get("mem_limit", 0)):
        return True
    limits = ((service.get("deploy") or {}).get("resources") or {}).get("limits") or {}
    return bool(limits.get("memory")) and str(limits["memory"]) not in ("0", "-1")


def _health_check(service):
    """A health check that is there and not switched off."""
    check = service.get("healthcheck")
    if not check or check.get("disable"):
        return False
    test = check.get("test") or []
    words = [test] if isinstance(test, str) else test
    return [str(word).upper() for word in words][:1] != ["NONE"]


def _runs_as_root(service):
    user = str(service.get("user", "")).split(":")[0].strip()
    # "00" is UID 0 as well: Docker parses the number.
    return user in ("", "root") or (user.isdigit() and int(user) == 0)


def _networks(service):
    networks = service.get("networks") or {}
    return set(networks if isinstance(networks, (dict, list)) else [])


def _routes_out(config, service):
    """The networks of a service that have a route out; a network the file does not define is not judged."""
    defined = config.get("networks") or {}
    return {net for net in _networks(service) if net in defined and not (defined[net] or {}).get("internal")}


def _subnets(config, network):
    entries = (((config.get("networks") or {}).get(network) or {}).get("ipam") or {}).get("config") or []
    return {entry["subnet"] for entry in entries if entry.get("subnet")}


def findings(config, production):
    """What a merged Compose configuration breaks of the stack's rules."""
    found = []
    services = config.get("services") or {}
    if not services:
        return ["no services"]
    for name, service in sorted(services.items()):
        one_off = name in ONE_OFFS
        if one_off and service.get("restart") != "no":
            found.append(f"{name}: a one-off step must have restart: \"no\"")
        if not one_off and not _health_check(service):
            found.append(f"{name}: no health check")
        if not _memory_limit(service):
            found.append(f"{name}: no memory limit")
        if service.get("ports") and name != PROXY:
            found.append(f"{name}: publishes a port; only {PROXY} may")
        environment = service.get("environment") or {}
        for secret, holders in SECRET_HOLDERS.items():
            if secret in environment and name not in holders:
                found.append(f"{name}: holds {secret}, which only {', '.join(sorted(holders))} may")
        if service.get("network_mode"):
            found.append(f"{name}: sets a network mode ({service['network_mode']}), which skips the stack's networks")
        if service.get("privileged"):
            found.append(f"{name}: is privileged")
        if service.get("cap_add"):
            found.append(f"{name}: adds capabilities ({', '.join(sorted(service['cap_add']))})")
        image = service.get("image")
        if image and not service.get("build") and "@sha256:" not in image:
            found.append(f"{name}: its image is not pinned by digest")
        routes = _routes_out(config, service)
        if routes and name not in ROUTES_OUT:
            found.append(f"{name}: has a route out through {', '.join(sorted(routes))}; only {', '.join(sorted(ROUTES_OUT))} may")
        if not production:
            continue
        if not one_off and service.get("restart") != "unless-stopped":
            found.append(f"{name}: restart is not unless-stopped")
        if "no-new-privileges:true" not in (service.get("security_opt") or []):
            found.append(f"{name}: no-new-privileges is not set")
        if [cap.upper() for cap in service.get("cap_drop") or []] != ["ALL"]:
            found.append(f"{name}: capabilities are not all dropped")
        if not service.get("read_only"):
            found.append(f"{name}: the root file system is not read-only")
        if not _positive(service.get("pids_limit", 0)):
            found.append(f"{name}: no process limit")
        options = (service.get("logging") or {}).get("options") or {}
        if "max-size" not in options:
            found.append(f"{name}: no log size limit")
    found.extend(_filled_once(services))
    found.extend(_uploads(services))
    found.extend(_socket_mounts(services))
    found.extend(_guarded(services))
    found.extend(_web_dev_trace(services))
    if PROXY in services and not services[PROXY].get("ports"):
        found.append(f"{PROXY}: publishes nothing")
    found.extend(_isolation(config, services))
    found.extend(_models_volume(services))
    if production:
        found.extend(_admission(services))
    return found


def _admission(services):
    """The bridge holds the stack's admission settings, as strings with exactly those values."""
    if "bridge" not in services:
        return []
    environment = services["bridge"].get("environment") or {}
    return [f"bridge: {name} is not {value}" for name, value in BRIDGE_ADMISSION.items() if str(environment.get(name, "")) != value]


def _models_volume(services):
    """Only the fetch writes the model files; every other mount of them is read-only."""
    found = []
    for name, service in sorted(services.items()):
        for mount in service.get("volumes") or []:
            if isinstance(mount, dict) and mount.get("source") == MODELS_VOLUME and name != MODELS_WRITER and not mount.get("read_only"):
                found.append(f"{name}: mounts the {MODELS_VOLUME} volume writable, which only {MODELS_WRITER} may")
    if MODELS_READER in services:
        found.extend(_manifest_mount(services[MODELS_READER]))
    return found


def _manifest_mount(service):
    """The worker's manifest folder is set, a normalised absolute path, and inside a read-only mount of the models volume."""
    folder = str((service.get("environment") or {}).get(MANIFEST_SETTING, ""))
    # No ".." or "." segment, so a folder that starts with the mount's path is inside it.
    if not folder.startswith("/") or folder.startswith("//") or posixpath.normpath(folder) != folder:
        return [f"{MODELS_READER}: {MANIFEST_SETTING} is not a normalised absolute path"]
    mounts = [m for m in service.get("volumes") or [] if isinstance(m, dict) and m.get("source") == MODELS_VOLUME]
    target = lambda m: str(m.get("target", "")).rstrip("/")
    inside = [m for m in mounts if target(m) and (folder == target(m) or folder.startswith(target(m) + "/"))]
    if not inside:
        return [f"{MODELS_READER}: {MANIFEST_SETTING} is not inside a mount of the {MODELS_VOLUME} volume"]
    if not all(m.get("read_only") for m in inside):
        return [f"{MODELS_READER}: the {MODELS_VOLUME} mount at {MANIFEST_SETTING} is not read-only"]
    return []


def _filled_once(services):
    """One service fills each named volume from its image: two that do so at once can collide on a first start."""
    fillers = {}
    for name, service in sorted(services.items()):
        for mount in service.get("volumes") or []:
            if isinstance(mount, dict) and mount.get("type") == "volume" and mount.get("source"):
                names = fillers.setdefault(mount["source"], set())
                if not (mount.get("volume") or {}).get("nocopy"):
                    names.add(name)
    return [
        f"{volume}: {', '.join(sorted(names)) if names else 'no service'} may fill this volume; exactly one must, and the others mount it with nocopy"
        for volume, names in sorted(fillers.items())
        if len(names) != 1
    ]


def _uploads(services):
    """The uploads volume is shared by the API's services that read or delete uploads, and no other."""
    found = []
    for name, service in sorted(services.items()):
        mounts = [m for m in service.get("volumes") or [] if isinstance(m, dict) and m.get("source") == UPLOADS_VOLUME]
        if name not in UPLOADS_USERS:
            if mounts:
                found.append(f"{name}: mounts the {UPLOADS_VOLUME} volume, which only {', '.join(sorted(UPLOADS_USERS))} may")
            continue
        root = str((service.get("environment") or {}).get("UPLOAD_ROOT", ""))
        if not any(m.get("target") == root == UPLOADS_TARGET for m in mounts):
            found.append(f"{name}: does not mount the {UPLOADS_VOLUME} volume at UPLOAD_ROOT ({UPLOADS_TARGET})")
        if any(m.get("target") != UPLOADS_TARGET for m in mounts):
            found.append(f"{name}: mounts the {UPLOADS_VOLUME} volume somewhere other than {UPLOADS_TARGET}")
        if any(m.get("read_only") for m in mounts):
            found.append(f"{name}: mounts the {UPLOADS_VOLUME} volume read-only, so uploads cannot be stored or removed")
    return found


def _socket_mounts(services):
    """The API fills the socket volume. Only its two proxies share it."""
    expected = {"app", "proxy", "tools"}
    found = []
    for name in sorted(set(services) | expected):
        mounts = [m for m in services.get(name, {}).get("volumes") or [] if isinstance(m, dict) and m.get("source") == "fpm_socket"]
        if name not in expected:
            if mounts:
                found.append(f"{name}: must not mount fpm_socket")
            continue
        if len(mounts) != 1 or mounts[0].get("type") != "volume" or mounts[0].get("target") != "/run/fpm":
            found.append(f"{name}: must mount fpm_socket once at /run/fpm")
        elif bool((mounts[0].get("volume") or {}).get("nocopy")) != (name != "app"):
            found.append(f"{name}: only app may fill fpm_socket")
    return found


def _guarded(services):
    """The app and the worker start through the settings guard, whatever command a file gives them."""
    found = []
    for name in sorted(GUARDED & set(services)):
        command = services[name].get("command") or []
        words = command if isinstance(command, list) else [command]
        if not any(GUARD in str(word) for word in words):
            found.append(f"{name}: does not start through {GUARD}")
    return found


def _web_dev_trace(services):
    """A web service that runs the framework's development server keeps its trace folder in a capped
    tmpfs, mounts nothing else on it or inside it, and cannot swap."""
    web = services.get("web") or {}
    command = web.get("command") or []
    words = command.split() if isinstance(command, str) else [str(word) for word in command]
    if "dev" not in words:
        return []
    capped = []
    for entry in web.get("tmpfs") or []:
        path, _, options = str(entry).partition(":")
        if path.rstrip("/") == WEB_DEV_TRACE_DIR:
            capped.append(any(option.startswith("size=") and _size(option[5:]) for option in options.split(",")))
    # A mount on the folder or in it would put the trace, or part of the folder, back on disk.
    targets = [str(m.get("target") or "").rstrip("/") for m in web.get("volumes") or [] if isinstance(m, dict)]
    inside = [t for t in targets if t == WEB_DEV_TRACE_DIR or t.startswith(WEB_DEV_TRACE_DIR + "/")]
    found = []
    if capped != [True] or inside:
        found.append(f"web: the development server's trace folder ({WEB_DEV_TRACE_DIR}) is not one capped tmpfs, so request addresses would be kept")
    # A tmpfs page can be swapped out to the host's disk unless the container has no swap at all.
    memory = _effective_memory(web)
    if memory is None or _bytes(web.get("memswap_limit")) != memory:
        found.append("web: the development server can swap (memswap_limit is not its memory limit), so its trace could reach the host's disk")
    return found


def _effective_memory(service):
    """The memory limit the engine gets, in bytes: Compose lets deploy.resources.limits.memory win over mem_limit."""
    limits = ((service.get("deploy") or {}).get("resources") or {}).get("limits") or {}
    deployed = _bytes(limits.get("memory"))
    return deployed if deployed is not None else _bytes(service.get("mem_limit"))


def _bytes(value):
    """A memory limit as a number of bytes, from a number or a string with an optional b, k, m or g; None when unset or unlimited."""
    match = re.fullmatch(r"([0-9]+)([bkmg]?)b?", str(value).strip().lower()) if value is not None else None
    if not match or int(match.group(1)) <= 0:
        return None
    return int(match.group(1)) * 1024 ** "bkmg".index(match.group(2) or "b")


def _size(value):
    """A tmpfs size Docker reads as a positive number of bytes, with an optional k, m or g."""
    return re.fullmatch(r"[1-9][0-9]*[kmg]?", value.lower()) is not None


def _isolation(config, services):
    found = []
    if _networks(services.get("tools", {})) != {"analyst_net"} or not ((config.get("networks") or {}).get("analyst_net") or {}).get("internal"):
        found.append("tools: must be on the internal analyst_net alone")
    if "analyst" in services and _networks(services["analyst"]) != {"analyst_net", "data", LLM_NET}:
        found.append("analyst: must join only analyst_net, data and llm_net")
    if "bridge" in services and "db" in services and _networks(services["bridge"]) & _networks(services["db"]):
        found.append("bridge and database share a network")
    if "bridge" in services and "analyst" in services:
        shared = _networks(services["bridge"]) & _networks(services["analyst"])
        if shared:
            found.append(f"bridge and analyst share a network: {', '.join(sorted(shared))}")
    found.extend(_model_server(config, services))
    # The API trusts a forwarded address only from the range of a private network the proxy is on.
    if PROXY in services and "app" in services:
        trusted = str((services["app"].get("environment") or {}).get("TRUSTED_PROXIES", "")).split(",")
        private = {net for net in _networks(services[PROXY]) if _subnets(config, net)}
        allowed = set()
        for net in private:
            allowed |= _subnets(config, net)
        for entry in trusted:
            if entry and entry not in allowed:
                found.append(f"app: TRUSTED_PROXIES has {entry}, which is no network the proxy shares")
        if not any(entry in allowed for entry in trusted):
            found.append("app: TRUSTED_PROXIES names none of the proxy's private networks")
    return found


def _model_server(config, services):
    found = []
    for name in sorted(LLM_PROFILE & set(services)):
        if services[name].get("profiles") != ["llm"]:
            found.append(f"{name}: must be in the llm profile and no other, so the stack starts without it")
    for name, service in sorted(services.items()):
        if LLM_NET in _networks(service) and name not in LLM_NET_MEMBERS:
            found.append(f"{name}: is on {LLM_NET}, which only {', '.join(sorted(LLM_NET_MEMBERS))} may join")
    if "llm" in services:
        if _networks(services["llm"]) != {LLM_NET}:
            found.append(f"llm: must be on {LLM_NET} and no other network")
        if _runs_as_root(services["llm"]):
            found.append("llm: must run as a user that is not root")
    if "llm-model" in services:
        if _networks(services["llm-model"]) != {"fetch"}:
            found.append("llm-model: must be on the fetch network and no other, which is its one route out")
        if not _routes_out(config, services["llm-model"]):
            found.append("llm-model: has no route out to fetch the model with")
    if LLM_NET in (config.get("networks") or {}):
        if not ((config["networks"][LLM_NET] or {}).get("internal")):
            found.append(f"{LLM_NET}: must be internal, with no route out")
        # Every caller can reach the server it is told to use, and holds the key it needs.
        for name in sorted(LLM_CALLERS & set(services)):
            if LLM_NET not in _networks(services[name]):
                found.append(f"{name}: must be on {LLM_NET}, or it cannot reach the model server")
            if "LLM_API_KEY" not in (services[name].get("environment") or {}):
                found.append(f"{name}: has no LLM_API_KEY, so the model server would refuse it")
    return found


VARIABLE = re.compile(r"\$\{([A-Za-z_][A-Za-z0-9_]*)")
KEY = re.compile(r"^([A-Za-z_][A-Za-z0-9_]*)=", re.M)


def variables_read(text):
    """Names of the variables a Compose file reads; `$$` is an escaped dollar, not a variable."""
    return set(VARIABLE.findall(text.replace("$$", "")))


def template_keys(text):
    return set(KEY.findall(text))


def missing_from_templates(compose_texts, template_texts):
    read = set()
    for text in compose_texts:
        read |= variables_read(text)
    known = set()
    for text in template_texts:
        known |= template_keys(text)
    return sorted(read - known)


def pick_subnet(used, rng=random):
    """A /24 in 10.100.0.0 to 10.250.255.0 that overlaps none of the networks in use."""
    taken = []
    for item in used:
        item = item.strip()
        if not item:
            continue
        try:
            taken.append(ipaddress.ip_network(item, strict=False))
        except ValueError:
            continue
    candidates = [(second, third) for second in range(100, 251) for third in range(256)]
    rng.shuffle(candidates)
    for second, third in candidates:
        candidate = ipaddress.ip_network(f"10.{second}.{third}.0/24")
        if not any(candidate.overlaps(other) for other in taken if other.version == 4):
            return str(candidate)
    return None


def port_is_free(port):
    """True when this local port can be bound for TCP and for UDP, as the proxy publishes both."""
    tcp = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    udp = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    try:
        tcp.bind(("127.0.0.1", port))
        udp.bind(("127.0.0.1", port))
        return True
    except OSError:
        return False
    finally:
        tcp.close()
        udp.close()


def _os_chosen_ports():
    for _ in range(1000):
        probe = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        try:
            probe.bind(("127.0.0.1", 0))
            port = probe.getsockname()[1]
        finally:
            probe.close()
        yield port


def free_ports(count, candidates=None):
    """Distinct ports from candidates (the operating system's choices by default) that are free.

    Another process can still take one before it is used.
    """
    ports = []
    for port in candidates if candidates is not None else _os_chosen_ports():
        if len(ports) == count:
            break
        if port not in ports and port_is_free(port):
            ports.append(port)
    if len(ports) != count:
        raise RuntimeError("no free ports found")
    return ports


def main(argv):
    if len(argv) < 2:
        print(__doc__, file=sys.stderr)
        return 2
    command = argv[1]
    if command == "rules":
        config = json.load(sys.stdin)
        found = findings(config, "--production" in argv[2:])
        for line in found:
            print(line, file=sys.stderr)
        return 1 if found else 0
    if command == "variables":
        rest = argv[2:]
        if "--" not in rest or rest.index("--") == 0 or rest.index("--") == len(rest) - 1:
            return 2
        split = rest.index("--")
        texts = []
        for group in (rest[:split], rest[split + 1:]):
            texts.append([])
            for path in group:
                with open(path, encoding="utf-8") as handle:
                    texts[-1].append(handle.read())
        absent = missing_from_templates(texts[0], texts[1])
        for name in absent:
            print(f"{name}: read by a Compose file, missing from the settings templates", file=sys.stderr)
        return 1 if absent else 0
    if command == "subnet":
        subnet = pick_subnet(sys.stdin.read().split())
        if subnet is None:
            print("no free subnet found", file=sys.stderr)
            return 1
        print(subnet)
        return 0
    if command == "ports":
        try:
            count = int(argv[2])
        except (IndexError, ValueError):
            return 2
        print("\n".join(str(port) for port in free_ports(count)))
        return 0
    print(__doc__, file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv))
