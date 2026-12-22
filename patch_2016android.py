#!/usr/bin/env python3
"""Patch the shipped 2016 Android APK for a local WayBack server.

Changes:
  * every "roblox.com" host literal -> "wayback.ll" (same length)
  * Roblox's 272-byte PEM public key -> WayBack's 272-byte PEM public key
  * Android native input flag and Topbar core-script bytecode updates
  * 2016 Topbar Lua source inside the embedded OBB (unused on Android, kept
    in sync with the canonical 2016L source)

DEX string tables must stay lexicographically sorted, so DEX files are
decompiled with baksmali, edited as smali, and reassembled with smali rather
than having bytes swapped in place. Native libraries are patched in place
because their string table has no such ordering requirement.

The output is an unsigned, unaligned APK. Run zipalign and apksigner after
this script, for example:
  zipalign -f -p 4 out-unsigned.apk out-aligned.apk
  java -jar apksigner.jar sign --ks ... --out out.apk out-aligned.apk
"""
import argparse
import base64
import hashlib
import io
import os
import re
import shutil
import struct
import subprocess
import tempfile
import textwrap
import zipfile

OLD_PEM_RE = re.compile(
    rb"-----BEGIN PUBLIC KEY-----\r?\nMIGf[^\x00]+?-----END PUBLIC KEY-----\r?\n"
)
OLD_HOST = b"roblox.com"
NEW_HOST = b"wayback.ll"
OLD_HOST_TEXT = "roblox.com"
NEW_HOST_TEXT = "wayback.ll"

# The shipped 2016 shell calls getCookie("wayback.ll") during native startup.
# Android 5's WebView wants a URL, returns null for the bare host, and the
# native setCookiesForDomain JNI call then passes null to strlen and SIGSEGVs.
OLD_GET_SIMPLE_COOKIE = """    .registers 3
    .param p1, "url"    # Ljava/lang/String;

    .prologue
    .line 118
    iget-object v0, p0, Lcom/roblox/client/http/WebkitCookieManagerProxy;->webkitCookieManager:Landroid/webkit/CookieManager;

    invoke-virtual {v0, p1}, Landroid/webkit/CookieManager;->getCookie(Ljava/lang/String;)Ljava/lang/String;

    move-result-object v0

    return-object v0"""
NEW_GET_SIMPLE_COOKIE = """    .registers 5
    .param p1, "url"    # Ljava/lang/String;

    .prologue
    iget-object v0, p0, Lcom/roblox/client/http/WebkitCookieManagerProxy;->webkitCookieManager:Landroid/webkit/CookieManager;

    invoke-virtual {v0, p1}, Landroid/webkit/CookieManager;->getCookie(Ljava/lang/String;)Ljava/lang/String;

    move-result-object v0

    if-nez v0, :cond_cookie_done

    new-instance v1, Ljava/lang/StringBuilder;

    invoke-direct {v1}, Ljava/lang/StringBuilder;-><init>()V

    const-string v2, "https://"

    invoke-virtual {v1, v2}, Ljava/lang/StringBuilder;->append(Ljava/lang/String;)Ljava/lang/StringBuilder;

    invoke-virtual {v1, p1}, Ljava/lang/StringBuilder;->append(Ljava/lang/String;)Ljava/lang/StringBuilder;

    invoke-virtual {v1}, Ljava/lang/StringBuilder;->toString()Ljava/lang/String;

    move-result-object v1

    iget-object v2, p0, Lcom/roblox/client/http/WebkitCookieManagerProxy;->webkitCookieManager:Landroid/webkit/CookieManager;

    invoke-virtual {v2, v1}, Landroid/webkit/CookieManager;->getCookie(Ljava/lang/String;)Ljava/lang/String;

    move-result-object v0

    :cond_cookie_done
    return-object v0"""

OLD_COOKIE_JNI = """    move-result-object v4

    invoke-static {v0, v4}, Lcom/roblox/client/RobloxSettings;->nativeSetCookiesForDomain(Ljava/lang/String;Ljava/lang/String;)V"""
NEW_COOKIE_JNI = """    move-result-object v4

    if-nez v4, :cond_cookie_jni_ready

    const-string v4, ""

    :cond_cookie_jni_ready
    invoke-static {v0, v4}, Lcom/roblox/client/RobloxSettings;->nativeSetCookiesForDomain(Ljava/lang/String;Ljava/lang/String;)V"""

# The shipped login dialog pre-fills the username with the last saved name.
# Typing a different name then appends to the old one (e.g. "tester" + "poop"
# -> "testerpoop") and that concatenated string is what gets submitted.
# Start the username box empty so the typed name is exactly what is sent.
OLD_LOGIN_USERNAME_PREFILL = """    .line 86
    iget-object v9, p0, Lcom/roblox/client/FragmentLogin;->mUsernameEditText:Landroid/widget/EditText;

    invoke-virtual {v6}, Lcom/roblox/client/manager/SessionManager;->getUsername()Ljava/lang/String;

    move-result-object v10

    invoke-virtual {v9, v10}, Landroid/widget/EditText;->setText(Ljava/lang/CharSequence;)V"""
NEW_LOGIN_USERNAME_PREFILL = """    .line 86
    iget-object v9, p0, Lcom/roblox/client/FragmentLogin;->mUsernameEditText:Landroid/widget/EditText;

    const-string v10, ""

    invoke-virtual {v9, v10}, Landroid/widget/EditText;->setText(Ljava/lang/CharSequence;)V"""


OLD_TOPBAR_PARENT = b"""\t\tTextXAlignment = Enum.TextXAlignment.Left;
\t\tParent = container;
\t};

\tlocal healthContainer = Util.Create'Frame'{
"""
NEW_TOPBAR_PARENT = b"""\t\tTextXAlignment = Enum.TextXAlignment.Left;
\t\tParent = container;
\t};

\tPlayer.Changed:connect(function(property)
\t\tif property == "Name" then
\t\t\tusername.Text = Player.Name
\t\tend
\tend)

\tlocal healthContainer = Util.Create'Frame'{
"""

# Android runs CoreScripts from encrypted Lua bytecode embedded in
# libroblox.so, not from the .lua sources in the OBB. Replace the Topbar
# bytecode slot in place and update the gCoreScripts table size.
TOPBAR_BYTECODE_OFFSET = 0x10FE0FF
TOPBAR_BYTECODE_SLOT = 39269
TOPBAR_TABLE_ENTRY = 0x13C5914
TOPBAR_OLD_SHA256 = "83c841a571e82fef22c4939e1c37900aee8a6809a77458cb0634ff0958dbf582"
TOPBAR_EXPECTED_NAME_PTR = 0xFF388F


def patch_topbar_lua(data):
    """Refresh the Topbar health-bar name after the join renames LocalPlayer."""
    for old, new in ((OLD_TOPBAR_PARENT, NEW_TOPBAR_PARENT),):
        if data.count(old) != 1:
            raise RuntimeError(
                "unexpected Topbar.lua layout; expected exactly one match for %r"
                % old[:60]
            )
        data = data.replace(old, new)
    return data


def patch_obb(data):
    """Patch the CoreScripts copy inside the OBB embedded as an APK asset."""
    entries = []
    patched = 0
    with zipfile.ZipFile(io.BytesIO(data), "r") as zin:
        for item in zin.infolist():
            content = zin.read(item.filename)
            if item.filename == "content/scripts/CoreScripts/Topbar.lua":
                content = patch_topbar_lua(content)
                patched += 1
            entries.append((item, content))
    if patched != 1:
        raise RuntimeError(
            "expected Topbar.lua exactly once in the OBB, found %d" % patched
        )
    out = io.BytesIO()
    with zipfile.ZipFile(out, "w") as zout:
        for item, content in entries:
            info = zipfile.ZipInfo(item.filename, date_time=item.date_time)
            info.compress_type = item.compress_type
            info.external_attr = item.external_attr
            info.internal_attr = item.internal_attr
            info.flag_bits = item.flag_bits
            info.create_system = item.create_system
            info.comment = item.comment
            info.extra = item.extra
            zout.writestr(info, content)
    return out.getvalue(), patched


def wayback_public_key_pem(private_key_path):
    der = subprocess.check_output(
        ["openssl", "rsa", "-in", private_key_path, "-pubout", "-outform", "DER"]
    )
    b64 = base64.b64encode(der).decode("ascii")
    pem = (
        "-----BEGIN PUBLIC KEY-----\n"
        + "\n".join(textwrap.wrap(b64, 64))
        + "\n-----END PUBLIC KEY-----\n"
    )
    return pem.encode("ascii")


def patch_dex(name, data, workdir):
    """Decompile, replace host literals, reassemble, return (bytes, count)."""
    base = os.path.join(workdir, name.replace("/", "_"))
    smali_dir = base + ".smali"
    out_dex = base + ".dex"
    if os.path.exists(smali_dir):
        shutil.rmtree(smali_dir)
    if os.path.exists(out_dex):
        os.unlink(out_dex)
    in_dex = base + ".in.dex"
    with open(in_dex, "wb") as f:
        f.write(data)
    subprocess.check_call(
        ["baksmali", "d", in_dex, "-o", smali_dir],
        stdout=subprocess.DEVNULL,
    )
    changed = 0
    for root, _dirs, files in os.walk(smali_dir):
        for fname in files:
            if not fname.endswith(".smali"):
                continue
            path = os.path.join(root, fname)
            with open(path, "r", encoding="utf-8") as f:
                text = f.read()
            count = text.count(OLD_HOST_TEXT)
            if count:
                changed += count
                text = text.replace(OLD_HOST_TEXT, NEW_HOST_TEXT)
            # Native libcurl in this APK does not trust the Android system CA
            # store, and the local server speaks plain HTTP on the LAN as the
            # 2014 client does. Keep every Java/WebView/native URL on HTTP.
            text = text.replace("https://", "http://")
            if fname == "WebkitCookieManagerProxy.smali":
                if OLD_GET_SIMPLE_COOKIE not in text:
                    raise RuntimeError(
                        "unexpected WebkitCookieManagerProxy.getSimpleCookie; "
                        "the APK may be a different build"
                    )
                text = text.replace(OLD_GET_SIMPLE_COOKIE, NEW_GET_SIMPLE_COOKIE)
            if fname == "FragmentLogin.smali":
                if OLD_LOGIN_USERNAME_PREFILL not in text:
                    raise RuntimeError(
                        "unexpected FragmentLogin username prefill; "
                        "the APK may be a different build"
                    )
                text = text.replace(OLD_LOGIN_USERNAME_PREFILL, NEW_LOGIN_USERNAME_PREFILL)
            if fname == "RobloxSettings.smali":
                if OLD_COOKIE_JNI not in text:
                    raise RuntimeError(
                        "unexpected RobloxSettings nativeSetCookiesForDomain call; "
                        "the APK may be a different build"
                    )
                text = text.replace(OLD_COOKIE_JNI, NEW_COOKIE_JNI)
            with open(path, "w", encoding="utf-8") as f:
                f.write(text)
    subprocess.check_call(
        ["smali", "a", smali_dir, "-o", out_dex],
        stdout=subprocess.DEVNULL,
    )
    with open(out_dex, "rb") as f:
        return f.read(), changed


def patch_native(name, data, new_pem, topbar_blob):
    count = data.count(OLD_HOST)
    data = data.replace(OLD_HOST, NEW_HOST)
    if name == "lib/armeabi-v7a/libroblox.so":
        old = OLD_PEM_RE.search(data)
        if not old:
            raise RuntimeError("embedded Roblox public key not found in " + name)
        if len(old.group(0)) != len(new_pem):
            raise RuntimeError(
                "public key length mismatch: old=%d new=%d"
                % (len(old.group(0)), len(new_pem))
            )
        data = data[: old.start()] + new_pem + data[old.end() :]
        # There may be more than one copy in future builds; patch all exact
        # copies of the key blob.
        while True:
            m = OLD_PEM_RE.search(data, old.end() + len(new_pem))
            if not m:
                break
            if len(m.group(0)) != len(new_pem):
                raise RuntimeError("second public key has unexpected length")
            data = data[: m.start()] + new_pem + data[m.end() :]
        # 2.271 nativePassInput selects between two input pipelines using a BSS
        # boolean at +0x167376c (observed 0 on device). The flag==0 branch points
        # at a legacy pipeline whose getTouchService() never resolves the game
        # DataModel, so Android touches reach nativePassInput but never become
        # UserInputService events. Force the flag load to true by replacing
        # `ldrb r0,[r0]; cbz r0,...` with `movs r0,#1; cbz r0,...` (same size).
        flag_load = 0xAF4A88
        expected = bytes.fromhex("007830b1")
        if data[flag_load : flag_load + 4] != expected:
            raise RuntimeError(
                "unexpected 2.271 nativePassInput flag switch at 0x%x: %s"
                % (flag_load, data[flag_load : flag_load + 4].hex())
            )
        data = (
            data[:flag_load] + bytes.fromhex("0120") + data[flag_load + 2 :]
        )

        name_ptr, value_ptr, slot_size = struct.unpack_from(
            "<III", data, TOPBAR_TABLE_ENTRY
        )
        if (
            name_ptr != TOPBAR_EXPECTED_NAME_PTR
            or value_ptr != TOPBAR_BYTECODE_OFFSET
            or slot_size != TOPBAR_BYTECODE_SLOT
        ):
            raise RuntimeError(
                "unexpected Topbar entry in gCoreScripts at 0x%x: "
                "name=%#x value=%#x size=%d"
                % (TOPBAR_TABLE_ENTRY, name_ptr, value_ptr, slot_size)
            )
        old_blob = data[
            TOPBAR_BYTECODE_OFFSET : TOPBAR_BYTECODE_OFFSET + TOPBAR_BYTECODE_SLOT
        ]
        if hashlib.sha256(old_blob).hexdigest() != TOPBAR_OLD_SHA256:
            raise RuntimeError("unexpected shipped Topbar bytecode hash")
        if not topbar_blob or len(topbar_blob) > TOPBAR_BYTECODE_SLOT:
            raise RuntimeError(
                "patched Topbar bytecode is %d bytes; slot is %d"
                % (len(topbar_blob), TOPBAR_BYTECODE_SLOT)
            )
        padded = topbar_blob + b"\x00" * (TOPBAR_BYTECODE_SLOT - len(topbar_blob))
        data = (
            data[:TOPBAR_BYTECODE_OFFSET]
            + padded
            + data[TOPBAR_BYTECODE_OFFSET + TOPBAR_BYTECODE_SLOT :]
        )
        data = (
            data[: TOPBAR_TABLE_ENTRY + 8]
            + struct.pack("<I", len(topbar_blob))
            + data[TOPBAR_TABLE_ENTRY + 12 :]
        )
    return data, count


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("input_apk")
    parser.add_argument("output_apk")
    parser.add_argument(
        "--private-key", default="dist/secret/PrivateKey.pem",
        help="WayBack signing private key (default: dist/secret/PrivateKey.pem)",
    )
    parser.add_argument(
        "--topbar-blob",
        default=os.path.join(
            os.path.dirname(os.path.abspath(__file__)),
            "dist", "clients", "2016l", "android", "Topbar_bytecode.bin",
        ),
        help="patched Topbar core-script bytecode",
    )
    args = parser.parse_args()

    with open(args.topbar_blob, "rb") as f:
        topbar_blob = f.read()

    for tool in ("baksmali", "smali", "openssl"):
        if not shutil.which(tool):
            raise SystemExit("required tool not found on PATH: " + tool)

    new_pem = wayback_public_key_pem(args.private_key)
    if len(new_pem) != 272:
        raise SystemExit(
            "WayBack public key PEM is %d bytes; expected a 1024-bit RSA key "
            "(272-byte PEM)" % len(new_pem)
        )

    total_hosts = 0
    patched_entries = []
    with tempfile.TemporaryDirectory(prefix="wb2016apk-") as workdir:
        with zipfile.ZipFile(args.input_apk, "r") as zin, zipfile.ZipFile(
            args.output_apk, "w"
        ) as zout:
            for item in zin.infolist():
                name = item.filename
                # Old signatures were made for the unmodified bytes.
                if name.startswith("META-INF/") and name.upper().endswith(
                    (".RSA", ".DSA", ".EC", ".SF", ".MF")
                ):
                    continue
                data = zin.read(name)
                if name.endswith(".dex"):
                    data, count = patch_dex(name, data, workdir)
                elif name.endswith(".so"):
                    data, count = patch_native(
                        name, data, new_pem, topbar_blob
                    )
                elif name == "assets/main.1.com.roblox.client.obb":
                    data, count = patch_obb(data)
                else:
                    count = 0
                if count or name == "lib/armeabi-v7a/libroblox.so":
                    if name.endswith(".obb"):
                        patched_entries.append("%s (Topbar.lua)" % name)
                    elif name.endswith(".so"):
                        total_hosts += count
                        patched_entries.append(
                            "%s (%d host strings, Topbar bytecode)"
                            % (name, count)
                        )
                    else:
                        total_hosts += count
                        patched_entries.append(
                            "%s (%d host strings)" % (name, count)
                        )
                info = zipfile.ZipInfo(name, date_time=item.date_time)
                info.external_attr = item.external_attr
                info.internal_attr = item.internal_attr
                info.compress_type = item.compress_type
                info.flag_bits = item.flag_bits
                zout.writestr(info, data)

    print("Patched %s -> %s" % (args.input_apk, args.output_apk))
    for entry in patched_entries:
        print("  " + entry)
    print("Replaced %d host strings and the embedded public key." % total_hosts)


if __name__ == "__main__":
    main()
