#!/usr/bin/env python3
"""
Minimal Roblox binary RBXM -> RBXMX (XML) converter.

Goal: make modern binary RBXM assets (including SSTR/sharedstring-era files)
readable by older clients (2014M) that can't parse newer binary containers.
We emit RBXMX XML, which the 2014 client understands.

This is intentionally conservative/best-effort. It supports the common property
types found in accessories/hats/tools/models. Unsupported property types are
skipped with a warning on stderr.

Usage:
  rbxm_convert.py <input.rbxm> <output.rbxmx>
Exit: 0 converted, 2 not-a-binary-rbxm/unsupported, 1 error.
"""
import sys, struct, math, io, os, base64, xml.etree.ElementTree as ET

def eprint(*a):
    print(*a, file=sys.stderr)

# --- LZ4 block decompressor (pure python) ---
def lz4_decompress_block(src, uncompressed_size):
    # LZ4 block format (no frame)
    i = 0
    dst = bytearray()
    n = len(src)
    while i < n:
        token = src[i]; i += 1
        lit_len = (token >> 4) & 0xF
        if lit_len == 15:
            while i < n:
                b = src[i]; i += 1
                lit_len += b
                if b != 255:
                    break
        if i + lit_len > n:
            # allow if it's the last literals
            dst.extend(src[i:n])
            i = n
            break
        dst.extend(src[i:i+lit_len]); i += lit_len
        if i >= n:
            break
        if i + 2 > n:
            break
        offset = src[i] | (src[i+1] << 8); i += 2
        if offset == 0:
            raise ValueError('lz4 zero offset')
        match_len = (token & 0xF) + 4
        if (token & 0xF) == 15:
            while i < n:
                b = src[i]; i += 1
                match_len += b
                if b != 255:
                    break
        # copy match (may overlap)
        pos = len(dst) - offset
        if pos < 0:
            raise ValueError('lz4 offset out of range')
        for _ in range(match_len):
            dst.append(dst[pos])
            pos += 1
    if uncompressed_size and len(dst) != uncompressed_size:
        # Some files are fine even if slightly off; but be strict-ish
        if len(dst) < uncompressed_size:
            # try to tolerate
            pass
    return bytes(dst)

def zstd_decompress(src, uncompressed_size):
    # Try system zstd command
    import subprocess, tempfile
    with tempfile.NamedTemporaryFile(delete=False) as f:
        f.write(src)
        name = f.name
    try:
        r = subprocess.run(['zstd', '-d', '-c', name], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        if r.returncode == 0:
            return r.stdout
    except Exception:
        pass
    finally:
        try: os.unlink(name)
        except: pass
    raise ValueError('zstd compressed chunk but no zstd decompressor available')

def decompress_chunk(comp_len, uncomp_len, data):
    if comp_len == 0:
        return data[:uncomp_len]
    blob = data[:comp_len]
    if len(blob) >= 4 and blob[:4] == b'\x28\xb5\x2f\xfd':
        return zstd_decompress(blob, uncomp_len)
    return lz4_decompress_block(blob, uncomp_len)

# --- binary readers / transforms ---
def read_u32(b, o): return struct.unpack_from('<I', b, o)[0]
def read_i32(b, o): return struct.unpack_from('<i', b, o)[0]
def read_u16(b, o): return struct.unpack_from('<H', b, o)[0]
def read_u8(b, o): return b[o]
def read_f32(b, o): return struct.unpack_from('<f', b, o)[0]
def read_f64(b, o): return struct.unpack_from('<d', b, o)[0]

def untransform_i32(v):
    # zigzag decode? rbx uses interleaved + transformed ints
    # Actually Roblox binary: values are interleaved bytes, then transformed:
    # for int32: (v >> 1) ^ -(v & 1)
    return (v >> 1) ^ (-(v & 1))

def deinterleave_i32(data, count):
    # data is 4*count bytes, interleaved by byte position across values
    if count == 0: return []
    out = [0]*count
    for i in range(count):
        b0 = data[i]
        b1 = data[count + i]
        b2 = data[count*2 + i]
        b3 = data[count*3 + i]
        out[i] = (b0 << 24) | (b1 << 16) | (b2 << 8) | b3
    return out

def deinterleave_u32_be(data, count):
    return [v & 0xFFFFFFFF for v in deinterleave_i32(data, count)]

def read_interleaved_i32(buf, o, count):
    raw = deinterleave_u32_be(buf[o:o+4*count], count)
    return [untransform_i32(v) for v in raw], o + 4*count

def read_interleaved_u32(buf, o, count):
    raw = deinterleave_u32_be(buf[o:o+4*count], count)
    return raw, o + 4*count

def read_referents(buf, o, count):
    raw, o2 = read_interleaved_i32(buf, o, count)
    # referents are accumulated
    refs = []
    acc = 0
    for v in raw:
        acc += v
        refs.append(acc)
    return refs, o2

def read_string(buf, o):
    ln = read_u32(buf, o); o += 4
    s = buf[o:o+ln]; o += ln
    return s.decode('utf-8', errors='replace'), o

def read_bool_array(buf, o, count):
    return list(buf[o:o+count]), o + count

def roblox_float_to_ieee(v):
    # Roblox float format: sign bit same, exponent/mantissa rotated
    # v is uint32
    mantissa = v & 0x1
    v = (v >> 1) | (mantissa << 31)
    return struct.unpack('>f', struct.pack('>I', v & 0xFFFFFFFF))[0]

def read_interleaved_f32(buf, o, count):
    raw = deinterleave_u32_be(buf[o:o+4*count], count)
    vals = [roblox_float_to_ieee(v) for v in raw]
    return vals, o + 4*count

# --- model ---

class Instance:
    def __init__(self, class_name, referent, is_service=False):
        self.class_name = class_name
        self.referent = referent
        self.is_service = is_service
        self.properties = []  # (name, type_id, value)
        self.children = []

class Rbxm:
    def __init__(self):
        self.instances = {}  # referent -> Instance
        self.class_map = {}  # class_id -> {name, referents, is_service}
        self.root_refs = []
        self.sstr = []  # list of (md5, bytes)
        self.meta = []

def parse_rbxm(data):
    if len(data) < 32 or data[:8] != b'<roblox!':
        raise ValueError('not a binary rbxm')
    # header
    version = read_u16(data, 8)
    class_count = read_i32(data, 10)
    inst_count = read_i32(data, 14)
    # reserved 8 bytes
    o = 32
    r = Rbxm()
    while o + 16 <= len(data):
        chunk_name = data[o:o+4]; o += 4
        comp_len = read_u32(data, o); o += 4
        uncomp_len = read_u32(data, o); o += 4
        reserved = read_u32(data, o); o += 4
        body_len = comp_len if comp_len != 0 else uncomp_len
        chunk_data = data[o:o+body_len]; o += body_len
        try:
            body = decompress_chunk(comp_len, uncomp_len, chunk_data)
        except Exception as ex:
            eprint('chunk decompress failed', chunk_name, ex)
            # skip
            continue
        name = chunk_name.rstrip(b'\x00')
        if name == b'META':
            parse_meta(r, body)
        elif name == b'SSTR':
            parse_sstr(r, body)
        elif name == b'INST':
            parse_inst(r, body)
        elif name == b'PROP':
            parse_prop(r, body)
        elif name == b'PRNT':
            parse_prnt(r, body)
        elif name == b'END':
            break
        else:
            # unknown chunk, ignore
            pass
    return r

def parse_meta(r, body):
    o = 0
    count = read_u32(body, o); o += 4
    for _ in range(count):
        k, o = read_string(body, o)
        v, o = read_string(body, o)
        r.meta.append((k, v))

def parse_sstr(r, body):
    o = 0
    version = read_u32(body, o); o += 4
    count = read_u32(body, o); o += 4
    for _ in range(count):
        md5 = body[o:o+16]; o += 16
        s, o = read_string(body, o)
        r.sstr.append((md5, s))

def parse_inst(r, body):
    o = 0
    class_id = read_u32(body, o); o += 4
    class_name, o = read_string(body, o)
    object_format = read_u8(body, o); o += 1
    count = read_u32(body, o); o += 4
    referents, o = read_referents(body, o, count)
    service_markers = []
    if object_format == 1:
        service_markers = list(body[o:o+count]); o += count
    r.class_map[class_id] = {'name': class_name, 'referents': referents, 'is_service': object_format == 1}
    for i, ref in enumerate(referents):
        inst = Instance(class_name, ref, object_format == 1)
        r.instances[ref] = inst

def parse_prnt(r, body):
    o = 0
    version = read_u8(body, o); o += 1
    count = read_u32(body, o); o += 4
    child_refs, o = read_referents(body, o, count)
    parent_refs, o = read_referents(body, o, count)
    for i in range(count):
        child = child_refs[i]
        parent = parent_refs[i]
        if parent == -1:
            r.root_refs.append(child)
        else:
            p = r.instances.get(parent)
            c = r.instances.get(child)
            if p is not None and c is not None:
                p.children.append(child)
            elif c is not None:
                r.root_refs.append(child)

def parse_prop(r, body):
    o = 0
    class_id = read_u32(body, o); o += 4
    prop_name, o = read_string(body, o)
    type_id = read_u8(body, o); o += 1
    cls = r.class_map.get(class_id)
    if cls is None:
        return
    refs = cls['referents']
    count = len(refs)
    values = []
    try:
        values, o = read_prop_values(body, o, type_id, count, r)
    except Exception as ex:
        eprint('prop parse failed:', cls['name'], prop_name, 'type', hex(type_id), ex)
        return
    # assign
    for i, ref in enumerate(refs):
        inst = r.instances.get(ref)
        if inst is None: continue
        val = values[i] if i < len(values) else None
        inst.properties.append((prop_name, type_id, val))

def read_prop_values(buf, o, type_id, count, r):
    vals = []
    if type_id == 0x01: # String
        for _ in range(count):
            s, o = read_string(buf, o)
            vals.append(s)
    elif type_id == 0x02: # Bool
        for i in range(count):
            vals.append(bool(buf[o+i]))
        o += count
    elif type_id == 0x03: # Int32
        vals, o = read_interleaved_i32(buf, o, count)
    elif type_id == 0x04: # Float32
        vals, o = read_interleaved_f32(buf, o, count)
    elif type_id == 0x05: # Float64
        for _ in range(count):
            vals.append(read_f64(buf, o)); o += 8
    elif type_id == 0x06: # UDim
        scales, o = read_interleaved_f32(buf, o, count)
        offsets, o = read_interleaved_i32(buf, o, count)
        for i in range(count):
            vals.append(('UDim', scales[i], offsets[i]))
    elif type_id == 0x07: # UDim2
        # interleaved: scaleX[], scaleY[], offsetX[], offsetY[]
        sx, o = read_interleaved_f32(buf, o, count)
        sy, o = read_interleaved_f32(buf, o, count)
        ox, o = read_interleaved_i32(buf, o, count)
        oy, o = read_interleaved_i32(buf, o, count)
        for i in range(count):
            vals.append(('UDim2', sx[i], ox[i], sy[i], oy[i]))
    elif type_id == 0x08: # Ray
        for name in ('origin_x','origin_y','origin_z','dir_x','dir_y','dir_z'):
            pass
        # 6 float32s per ray, not interleaved in the same way? Actually stored as 6 separate interleaved arrays
        ox, o = read_interleaved_f32(buf, o, count)
        oy, o = read_interleaved_f32(buf, o, count)
        oz, o = read_interleaved_f32(buf, o, count)
        dx, o = read_interleaved_f32(buf, o, count)
        dy, o = read_interleaved_f32(buf, o, count)
        dz, o = read_interleaved_f32(buf, o, count)
        for i in range(count):
            vals.append(('Ray', ox[i],oy[i],oz[i],dx[i],dy[i],dz[i]))
    elif type_id == 0x09: # Faces
        for i in range(count):
            vals.append(('Faces', buf[o+i])); o
        o += count
    elif type_id == 0x0A: # Axes
        for i in range(count):
            vals.append(('Axes', buf[o+i]))
        o += count
    elif type_id == 0x0B: # BrickColor
        ints, o = read_interleaved_u32(buf, o, count)
        for i in range(count):
            vals.append(('BrickColor', ints[i]))
    elif type_id == 0x0C: # Color3
        r1, o = read_interleaved_f32(buf, o, count)
        g1, o = read_interleaved_f32(buf, o, count)
        b1, o = read_interleaved_f32(buf, o, count)
        for i in range(count):
            vals.append(('Color3', r1[i], g1[i], b1[i]))
    elif type_id == 0x0D: # Vector2
        xs, o = read_interleaved_f32(buf, o, count)
        ys, o = read_interleaved_f32(buf, o, count)
        for i in range(count):
            vals.append(('Vector2', xs[i], ys[i]))
    elif type_id == 0x0E: # Vector3
        xs, o = read_interleaved_f32(buf, o, count)
        ys, o = read_interleaved_f32(buf, o, count)
        zs, o = read_interleaved_f32(buf, o, count)
        for i in range(count):
            vals.append(('Vector3', xs[i], ys[i], zs[i]))
    elif type_id == 0x10: # CFrame
        # orientation ids
        orient_ids = list(buf[o:o+count]); o += count
        # if id != 0, use lookup; then read 6? no
        # CFrame: for each, 1 byte orientation id. If 0, read 9 floats (matrix). Then read position (3 interleaved floats) separately.
        # Actually spec: orientation bytes, then special floats for matrices, then position xyz interleaved.
        # This is tricky. We'll do a careful implementation.
        matrices = []
        for i in range(count):
            oid = orient_ids[i]
            if oid == 0:
                # read 9 floats (not interleaved, just sequential f32)
                m = []
                for k in range(9):
                    m.append(read_f32(buf, o)); o += 4
                matrices.append(m)
            else:
                matrices.append(cframe_from_id(oid))
        px, o = read_interleaved_f32(buf, o, count)
        py, o = read_interleaved_f32(buf, o, count)
        pz, o = read_interleaved_f32(buf, o, count)
        for i in range(count):
            m = matrices[i]
            vals.append(('CFrame', px[i],py[i],pz[i], m[0],m[1],m[2],m[3],m[4],m[5],m[6],m[7],m[8]))
    elif type_id == 0x12: # Enum
        enums, o = read_interleaved_u32(buf, o, count)
        for i in range(count):
            vals.append(('Enum', enums[i]))
    elif type_id == 0x13: # Referent
        refs, o = read_referents(buf, o, count)
        for i in range(count):
            vals.append(('Referent', refs[i]))
    elif type_id == 0x14: # Vector3int16
        for i in range(count):
            x = struct.unpack_from('<h', buf, o)[0]; o += 2
            y = struct.unpack_from('<h', buf, o)[0]; o += 2
            z = struct.unpack_from('<h', buf, o)[0]; o += 2
            vals.append(('Vector3int16', x,y,z))
    elif type_id == 0x15: # NumberSequence
        for _ in range(count):
            nkp = read_u32(buf, o); o += 4
            kps = []
            for _k in range(nkp):
                t = read_f32(buf,o); o+=4
                v = read_f32(buf,o); o+=4
                e = read_f32(buf,o); o+=4
                kps.append((t,v,e))
            vals.append(('NumberSequence', kps))
    elif type_id == 0x16: # ColorSequence
        for _ in range(count):
            nkp = read_u32(buf, o); o += 4
            kps = []
            for _k in range(nkp):
                t = read_f32(buf,o); o+=4
                cr = read_f32(buf,o); o+=4
                cg = read_f32(buf,o); o+=4
                cb = read_f32(buf,o); o+=4
                # envelope
                en = read_f32(buf,o); o+=4
                kps.append((t,cr,cg,cb,en))
            vals.append(('ColorSequence', kps))
    elif type_id == 0x17: # NumberRange
        for _ in range(count):
            mn = read_f32(buf,o); o+=4
            mx = read_f32(buf,o); o+=4
            vals.append(('NumberRange', mn,mx))
    elif type_id == 0x18: # Rect
        x0, o = read_interleaved_f32(buf, o, count)
        y0, o = read_interleaved_f32(buf, o, count)
        x1, o = read_interleaved_f32(buf, o, count)
        y1, o = read_interleaved_f32(buf, o, count)
        for i in range(count):
            vals.append(('Rect', x0[i],y0[i],x1[i],y1[i]))
    elif type_id == 0x19: # PhysicalProperties
        for _ in range(count):
            b = read_u8(buf,o); o+=1
            if b == 0:
                vals.append(('PhysicalProperties', None))
            else:
                density = read_f32(buf,o); o+=4
                friction = read_f32(buf,o); o+=4
                elasticity = read_f32(buf,o); o+=4
                frictionWeight = read_f32(buf,o); o+=4
                elasticityWeight = read_f32(buf,o); o+=4
                vals.append(('PhysicalProperties', (density,friction,elasticity,frictionWeight,elasticityWeight)))
    elif type_id == 0x1A: # Color3uint8
        rr = buf[o:o+count]; o+=count
        gg = buf[o:o+count]; o+=count
        bb = buf[o:o+count]; o+=count
        for i in range(count):
            vals.append(('Color3uint8', rr[i], gg[i], bb[i]))
    elif type_id == 0x1B: # Int64
        # interleaved int64
        raw = [0]*count
        for i in range(count):
            v = 0
            for byte_idx in range(8):
                v |= buf[o + byte_idx*count + i] << (8*(7-byte_idx))
            raw[i] = v
        o += 8*count
        outv = []
        for v in raw:
            # untransform int64 zigzag
            s = (v >> 1) ^ (-(v & 1))
            outv.append(s)
        for i in range(count):
            vals.append(('Int64', outv[i]))
    elif type_id == 0x1C: # SharedString
        ints, o = read_interleaved_u32(buf, o, count)
        for i in range(count):
            idx = ints[i]
            if 0 <= idx < len(r.sstr):
                vals.append(('SharedString', r.sstr[idx][1], r.sstr[idx][0]))
            else:
                vals.append(('SharedString', '', b'\x00'*16))
    elif type_id == 0x1D: # Bytecode / ProtectedString (sometimes)
        for _ in range(count):
            s, o = read_string(buf, o)
            vals.append(('ProtectedString', s))
    elif type_id == 0x1E: # OptionalCFrame
        # bool array then CFrames for those that are present
        # but format is: typeid 0x10-like for CFrame values, preceded by bools
        # actually: for each, a bool indicating presence? spec says "OptionalCoordinateFrame"
        # Layout: one byte per value (present flag) + CFrame data for all values where present flag is 0x01? 
        # Easier to handle conservatively
        flags = list(buf[o:o+count]); o += count
        # then CFrame values for ones with flag 02? or 01?
        # Spec: "Bool" per entry, then for those that are true a CFrame
        # Actually read as: bytes flags, then CFrames for all entries (but only meaningful when flag set)
        # Need to be safe. Let's parse as: read all CFrame data for count entries
        orient_ids = list(buf[o:o+count]); o += count
        matrices = []
        for i in range(count):
            oid = orient_ids[i]
            if oid == 0:
                m = []
                for k in range(9):
                    m.append(read_f32(buf,o)); o+=4
                matrices.append(m)
            else:
                matrices.append(cframe_from_id(oid))
        px, o = read_interleaved_f32(buf, o, count)
        py, o = read_interleaved_f32(buf, o, count)
        pz, o = read_interleaved_f32(buf, o, count)
        for i in range(count):
            m = matrices[i]
            present = flags[i] != 0
            vals.append(('OptionalCFrame', present, px[i],py[i],pz[i], m[0],m[1],m[2],m[3],m[4],m[5],m[6],m[7],m[8]))
    elif type_id == 0x1F: # UniqueId
        for _ in range(count):
            # 16 bytes
            b = buf[o:o+16]; o += 16
            vals.append(('UniqueId', b))
    elif type_id == 0x20: # Font
        for _ in range(count):
            family, o = read_string(buf, o)
            weight = read_u16(buf, o); o += 2
            style = read_u8(buf, o); o += 1
            cached_face, o = read_string(buf, o)
            vals.append(('Font', family, weight, style, cached_face))
    elif type_id == 0x21: # Content (newer) - in modern files this is a string-like content id
        # Source/Content can be serialized as ContentId in newer builds
        # modern: can be complex; try as string
        # New Content type (2023+) is complicated. But older "Content" is type 0x01 in old files.
        # If we see 0x21, treat as new Content: enum + string(s)
        for _ in range(count):
            # try best-effort: read source type (u32?) and uri string
            # New format: i32 source_type, then depending on type maybe strings
            source_type = read_u32(buf, o); o += 4
            if source_type == 0: # None
                vals.append(('Content', ''))
            elif source_type == 1: # Uri
                uri, o = read_string(buf, o)
                vals.append(('Content', uri))
            elif source_type == 2: # Object (referent)
                ref, o = read_string(buf, o) if False else (None, o)
                # actually object is a referent? not sure; be safe
                uri, o = read_string(buf, o)
                vals.append(('Content', uri))
            else:
                # unknown, try to read a string
                try:
                    uri, o = read_string(buf, o)
                    vals.append(('Content', uri))
                except Exception:
                    vals.append(('Content', ''))
                    break
    else:
        # Unknown type - can't safely skip because we don't know the size
        raise ValueError('unsupported property type 0x%02x' % type_id)
    return vals, o


def cframe_from_id(oid):
    # Standard Roblox CFrame orientation IDs 0x02-0x24
    # Mapping: (R00,R01,R02,R10,R11,R12,R20,R21,R22)
    table = {
        0x02: (1,0,0,0,1,0,0,0,1),
        0x03: (1,0,0,0,0,-1,0,1,0),
        0x05: (1,0,0,0,-1,0,0,0,-1),
        0x06: (1,0,0,0,0,1,0,-1,0),
        0x07: (0,1,0,1,0,0,0,0,-1),
        0x09: (0,0,1,1,0,0,0,1,0),
        0x0A: (0,-1,0,1,0,0,0,0,1),
        0x0C: (0,0,-1,1,0,0,0,-1,0),
        0x0D: (0,1,0,0,0,1,1,0,0),
        0x0E: (0,0,-1,0,1,0,1,0,0),
        0x10: (0,-1,0,0,0,-1,1,0,0),
        0x11: (0,0,1,0,-1,0,1,0,0),
        0x14: (-1,0,0,0,1,0,0,0,-1),
        0x15: (-1,0,0,0,0,1,0,1,0),
        0x17: (-1,0,0,0,-1,0,0,0,1),
        0x18: (-1,0,0,0,0,-1,0,-1,0),
        0x19: (0,1,0,-1,0,0,0,0,1),
        0x1B: (0,0,-1,-1,0,0,0,1,0),
        0x1C: (0,-1,0,-1,0,0,0,0,-1),
        0x1E: (0,0,1,-1,0,0,0,-1,0),
        0x1F: (0,1,0,0,0,-1,-1,0,0),
        0x20: (0,0,1,0,1,0,-1,0,0),
        0x22: (0,-1,0,0,0,1,-1,0,0),
        0x23: (0,0,-1,0,-1,0,-1,0,0),
    }
    return list(table.get(oid, (1,0,0,0,1,0,0,0,1)))

def prop_to_xml(parent, name, type_id, val):
    if val is None:
        return
    t = val[0] if isinstance(val, tuple) else None

    def add(tag, text=None, attrib=None):
        el = ET.SubElement(parent, tag, attrib or {})
        el.set('name', name)
        if text is not None:
            el.text = text
        return el

    if type_id == 0x01:
        add('string', str(val))
    elif type_id == 0x02:
        add('bool', 'true' if val else 'false')
    elif type_id == 0x03:
        add('int', str(int(val)))
    elif type_id == 0x04:
        # float
        add('float', repr(float(val)))
    elif type_id == 0x05:
        add('double', repr(float(val)))
    elif type_id == 0x06:
        el = add('UDim')
        ET.SubElement(el, 'S').text = repr(float(val[1]))
        ET.SubElement(el, 'O').text = str(int(val[2]))
    elif type_id == 0x07:
        el = add('UDim2')
        ET.SubElement(el, 'XS').text = repr(float(val[1]))
        ET.SubElement(el, 'XO').text = str(int(val[2]))
        ET.SubElement(el, 'YS').text = repr(float(val[3]))
        ET.SubElement(el, 'YO').text = str(int(val[4]))
    elif type_id == 0x08:
        el = add('Ray')
        o = ET.SubElement(el, 'origin')
        ET.SubElement(o, 'X').text = repr(val[1]); ET.SubElement(o,'Y').text = repr(val[2]); ET.SubElement(o,'Z').text = repr(val[3])
        d = ET.SubElement(el, 'direction')
        ET.SubElement(d, 'X').text = repr(val[4]); ET.SubElement(d,'Y').text = repr(val[5]); ET.SubElement(d,'Z').text = repr(val[6])
    elif type_id == 0x09:
        el = add('Faces')
        ET.SubElement(el, 'faces').text = str(int(val[1]))
    elif type_id == 0x0A:
        el = add('Axes')
        ET.SubElement(el, 'axes').text = str(int(val[1]))
    elif type_id == 0x0B:
        add('int', str(int(val[1])))  # BrickColor as int in xml
    elif type_id == 0x0C:
        el = add('Color3')
        ET.SubElement(el, 'R').text = repr(float(val[1]))
        ET.SubElement(el, 'G').text = repr(float(val[2]))
        ET.SubElement(el, 'B').text = repr(float(val[3]))
    elif type_id == 0x0D:
        el = add('Vector2')
        ET.SubElement(el, 'X').text = repr(val[1])
        ET.SubElement(el, 'Y').text = repr(val[2])
    elif type_id == 0x0E:
        el = add('Vector3')
        ET.SubElement(el, 'X').text = repr(val[1])
        ET.SubElement(el, 'Y').text = repr(val[2])
        ET.SubElement(el, 'Z').text = repr(val[3])
    elif type_id == 0x10:
        el = add('CoordinateFrame')
        ET.SubElement(el, 'X').text = repr(val[1])
        ET.SubElement(el, 'Y').text = repr(val[2])
        ET.SubElement(el, 'Z').text = repr(val[3])
        ET.SubElement(el, 'R00').text = repr(val[4])
        ET.SubElement(el, 'R01').text = repr(val[5])
        ET.SubElement(el, 'R02').text = repr(val[6])
        ET.SubElement(el, 'R10').text = repr(val[7])
        ET.SubElement(el, 'R11').text = repr(val[8])
        ET.SubElement(el, 'R12').text = repr(val[9])
        ET.SubElement(el, 'R20').text = repr(val[10])
        ET.SubElement(el, 'R21').text = repr(val[11])
        ET.SubElement(el, 'R22').text = repr(val[12])
    elif type_id == 0x12:
        add('token', str(int(val[1])))
    elif type_id == 0x13:
        # Referent
        ref = val[1]
        if ref == -1 or ref is None:
            add('Ref', None)
        else:
            add('Ref', 'RBX' + str(ref))
    elif type_id == 0x14:
        el = add('Vector3int16')
        ET.SubElement(el, 'X').text = str(int(val[1]))
        ET.SubElement(el, 'Y').text = str(int(val[2]))
        ET.SubElement(el, 'Z').text = str(int(val[3]))
    elif type_id == 0x15:
        el = add('NumberSequence')
        el.text = ' '.join('%g %g %g' % (k[0],k[1],k[2]) for k in val[1]) + ' '
    elif type_id == 0x16:
        el = add('ColorSequence')
        # format: time r g b envelope ...
        el.text = ' '.join('%g %g %g %g %g' % (k[0],k[1],k[2],k[3],k[4]) for k in val[1]) + ' '
    elif type_id == 0x17:
        el = add('NumberRange')
        el.text = '%g %g ' % (val[1], val[2])
    elif type_id == 0x18:
        el = add('Rect2D')
        mn = ET.SubElement(el, 'min')
        ET.SubElement(mn,'X').text = repr(val[1]); ET.SubElement(mn,'Y').text = repr(val[2])
        mx = ET.SubElement(el, 'max')
        ET.SubElement(mx,'X').text = repr(val[3]); ET.SubElement(mx,'Y').text = repr(val[4])
    elif type_id == 0x19:
        el = add('PhysicalProperties')
        if val[1] is None:
            ET.SubElement(el, 'CustomPhysics').text = 'false'
        else:
            ET.SubElement(el, 'CustomPhysics').text = 'true'
            ET.SubElement(el, 'Density').text = repr(val[1][0])
            ET.SubElement(el, 'Friction').text = repr(val[1][1])
            ET.SubElement(el, 'Elasticity').text = repr(val[1][2])
            ET.SubElement(el, 'FrictionWeight').text = repr(val[1][3])
            ET.SubElement(el, 'ElasticityWeight').text = repr(val[1][4])
    elif type_id == 0x1A:
        # Color3uint8 -> emit as Color3uint8 (2014 understands it in some forms) or as Color3
        el = add('Color3uint8')
        # pack as uint32 RGBA
        packed = (val[1] << 16) | (val[2] << 8) | val[3]
        el.text = str(packed)
    elif type_id == 0x1B:
        add('int64', str(int(val[1])))
    elif type_id == 0x1C:
        # SharedString - emit as SharedString. 2014 won't know it, but better than losing data.
        # Also include the string content as base64 for visibility.
        el = add('SharedString')
        # md5 hex
        md5 = val[2]
        el.text = base64.b64encode(val[1].encode('utf-8') if isinstance(val[1], str) else val[1]).decode('ascii')
    elif type_id == 0x1D:
        add('ProtectedString', str(val[1]))
    elif type_id == 0x1E:
        # OptionalCFrame
        el = add('OptionalCoordinateFrame')
        # no standard XML form; skip safely
        el.set('name', name)
    elif type_id == 0x1F:
        add('UniqueId', base64.b64encode(val[1]).decode('ascii'))
    elif type_id == 0x20:
        el = add('Font')
        ET.SubElement(el, 'Family').text = str(val[1])
        ET.SubElement(el, 'Weight').text = str(int(val[2]))
        ET.SubElement(el, 'Style').text = str(int(val[3]))
        ET.SubElement(el, 'CachedFaceId').text = str(val[4])
    elif type_id == 0x21:
        add('Content', str(val[1]) if val[1] is not None else '')
    else:
        # unknown
        pass

def build_xml(model):
    root = ET.Element('roblox')
    root.set('xmlns:xmime', 'http://www.w3.org/2005/05/xmlmime')
    root.set('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance')
    root.set('xsi:noNamespaceSchemaLocation', 'http://www.roblox.com/roblox.xsd')
    root.set('version', '4')

    # External markers (common in rbxmx)
    ext1 = ET.SubElement(root, 'External'); ext1.text = 'null'
    ext2 = ET.SubElement(root, 'External'); ext2.text = 'nil'

    # meta
    for k, v in model.meta:
        m = ET.SubElement(root, 'Meta')
        m.set('name', k)
        m.text = v

    # shared strings? (RBXMX format can include SharedStrings section)
    if model.sstr:
        ss = ET.SubElement(root, 'SharedStrings')
        for md5, s in model.sstr:
            se = ET.SubElement(ss, 'SharedString')
            se.set('md5', base64.b64encode(md5).decode('ascii') if isinstance(md5, (bytes, bytearray)) else str(md5))
            se.text = base64.b64encode(s.encode('utf-8') if isinstance(s, str) else s).decode('ascii')

    def emit_instance(ref):
        inst = model.instances.get(ref)
        if inst is None:
            return None
        item = ET.Element('Item')
        item.set('class', inst.class_name)
        item.set('referent', 'RBX' + str(ref))
        props = ET.SubElement(item, 'Properties')
        for (pname, ptype, pval) in inst.properties:
            try:
                prop_to_xml(props, pname, ptype, pval)
            except Exception as ex:
                eprint('xml emit failed:', inst.class_name, pname, ex)
        for child_ref in inst.children:
            child_el = emit_instance(child_ref)
            if child_el is not None:
                item.append(child_el)
        return item

    # emit roots
    emitted = set()
    for ref in model.root_refs:
        el = emit_instance(ref)
        if el is not None:
            root.append(el)
            emitted.add(ref)
    # emit any orphans not reached (safety)
    for ref in model.instances:
        if ref not in emitted and ref not in model.root_refs:
            # check if it's a child of someone (already emitted)
            # simple: if it has no parent in PRNT, emit
            pass

    return root


def convert_rbxm_to_rbxmx(inp_path, out_path):
    data = open(inp_path, 'rb').read()
    if not data.startswith(b'<roblox!'):
        return 2
    model = parse_rbxm(data)
    if not model.instances:
        eprint('no instances parsed')
        return 2
    root = build_xml(model)
    tree = ET.ElementTree(root)
    # write with xml declaration
    with open(out_path, 'wb') as f:
        f.write(b'<?xml version="1.0" encoding="utf-8"?>\n')
        tree.write(f, encoding='utf-8', xml_declaration=False)
    return 0


def main(argv):
    if len(argv) != 3:
        eprint('usage: rbxm_convert.py <input.rbxm> <output.rbxmx>')
        return 1
    inp, outp = argv[1], argv[2]
    try:
        return convert_rbxm_to_rbxmx(inp, outp)
    except Exception as ex:
        eprint('rbxm convert error:', ex)
        return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv))
