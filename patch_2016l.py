#!/usr/bin/env python3
"""Patch the bundled 2016L Windows client for the local WayBack server.

The Roblox 0.271.1 binaries hardcode roblox.com hostnames and Roblox's RSA
signing key. Both are fixed-size strings, so they can be swapped in place:

  * roblox.com       -> wayback.ll       (same length)
  * Roblox public key blob -> WayBack's public key blob (200-char base64)

AppSettings.xml's BaseUrl is also pointed at www.wayback.ll. Original files
are kept as *.orig next to each executable; the script is idempotent.
"""

import base64
import os
import re
import struct
import subprocess
import sys

ROOT = os.path.dirname(os.path.abspath(__file__))
CLIENT = os.path.join(ROOT, "dist", "clients", "2016l")
PRIVATE_KEY = os.path.join(ROOT, "dist", "secret", "PrivateKey.pem")

BINARIES = [
    os.path.join("player", "RobloxPlayerBeta.exe"),
    os.path.join("rcc", "RCCService.exe"),
    os.path.join("studio", "RobloxStudioBeta.exe"),
]

SETTINGS = [
    os.path.join("player", "AppSettings.xml"),
    os.path.join("rcc", "AppSettings.xml"),
    os.path.join("studio", "AppSettings.xml"),
]


def public_key_blob(pem_path):
    """CryptoAPI PUBLICKEYBLOB for a 1024-bit RSA key, base64 encoded."""
    output = subprocess.check_output(
        ["openssl", "rsa", "-in", pem_path, "-noout", "-modulus"]
    ).decode("ascii")
    modulus = bytes.fromhex(output.strip().split("=", 1)[1])
    if len(modulus) != 128:
        raise SystemExit("PrivateKey.pem must be a 1024-bit RSA key")
    little_endian = modulus[::-1]
    blob = bytearray(20 + len(little_endian))
    blob[0] = 6  # PUBLICKEYBLOB
    blob[1] = 2  # CUR_BLOB_VERSION
    struct.pack_into("<I", blob, 4, 0xA400)  # CALG_RSA_SIGN
    blob[8:12] = b"RSA1"
    struct.pack_into("<I", blob, 12, len(little_endian) * 8)
    struct.pack_into("<I", blob, 16, 65537)
    blob[20:] = little_endian
    return base64.b64encode(blob)


def backup(path):
    original = path + ".orig"
    if not os.path.exists(original):
        with open(path, "rb") as src, open(original, "wb") as dst:
            dst.write(src.read())


def patch_binary(path, key_b64):
    backup(path)
    data = open(path, "rb").read()
    notes = []

    if key_b64 not in data:
        # Find the 200-character base64 CryptoAPI blob for an RSA1 key.
        starts = [m.start() for m in re.finditer(rb"BgIAAACk", data)]
        candidates = []
        for start in starts:
            candidate = data[start:start + 200]
            try:
                raw = base64.b64decode(candidate, validate=True)
            except Exception:
                continue
            if len(raw) == 148 and raw[8:12] == b"RSA1":
                candidates.append(candidate)
        if len(candidates) != 1:
            raise SystemExit(
                "%s: expected one Roblox public key blob, found %d"
                % (path, len(candidates))
            )
        old = candidates[0]
        if len(old) != len(key_b64):
            raise SystemExit("%s: public key blob length changed" % path)
        data = data.replace(old, key_b64)
        notes.append("key")

    count = data.count(b"roblox.com")
    if count:
        data = data.replace(b"roblox.com", b"wayback.ll")
        notes.append("domains=%d" % count)

    if notes:
        tmp = path + ".tmp"
        with open(tmp, "wb") as out:
            out.write(data)
        os.replace(tmp, path)
    print("patched %s (%s)" % (os.path.relpath(path, ROOT), ", ".join(notes) or "already done"))


def patch_settings(path):
    data = open(path, "rb").read()
    new = data.replace(b"http://www.gametest2.robloxlabs.com", b"http://www.wayback.ll")
    new = new.replace(b"http://www.roblox.com", b"http://www.wayback.ll")
    if new != data:
        with open(path, "wb") as out:
            out.write(new)
        print("patched %s" % os.path.relpath(path, ROOT))
    else:
        print("unchanged %s" % os.path.relpath(path, ROOT))


def main():
    if not os.path.isdir(CLIENT):
        raise SystemExit("missing client folder: " + CLIENT)
    key_b64 = public_key_blob(PRIVATE_KEY)
    for rel in BINARIES:
        patch_binary(os.path.join(CLIENT, rel), key_b64)
    for rel in SETTINGS:
        path = os.path.join(CLIENT, rel)
        if os.path.isfile(path):
            patch_settings(path)


if __name__ == "__main__":
    main()
