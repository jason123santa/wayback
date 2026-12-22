#!/usr/bin/env python3
"""
Convert newer Roblox asset formats to legacy formats the 2014 client can read.

Usage:
  legacy_asset_convert.py <input> <output>

Exit codes:
  0  converted (output written)
  2  no conversion needed / not a supported modern format (output not written)
  1  error

Currently handles:
- Mesh v2.00/v3.00/v4.00/v5.00 binary meshes -> v2.00 binary mesh
- Mesh v1.xx text meshes -> passthrough (no conversion)
- Binary RBXM with SharedString (SSTR) chunks -> best-effort RBXMX? (not implemented)

This is intentionally conservative: if parsing fails, exit 2 so the original
bytes are served unchanged.
"""
import sys
import struct
import os


def read_exact(f, n):
    b = f.read(n)
    if len(b) != n:
        raise ValueError('unexpected EOF')
    return b


def convert_mesh_v2_to_v2(data):
    # Already v2.00 - no conversion needed.
    return None


def parse_v2_mesh(data):
    # version 2.00 binary mesh
    # header: "version 2.00\n" (13 bytes)
    if not data.startswith(b'version 2.00'):
        raise ValueError('not v2')
    pos = data.find(b'\n')
    if pos < 0:
        raise ValueError('bad header')
    pos += 1
    # sizeof_header, sizeof_vertex, sizeof_face, sizeof_lod (v2.00)
    hdr_size, vtx_size, face_size = struct.unpack_from('<HBB', data, pos)
    pos_hdr = pos
    pos += 2 + 1 + 1
    # depending on header size, read counts
    # Known v2 layout: uint16 sizeofMeshHeader, uint8 sizeofVertex, uint8 sizeofFace, uint32 numVerts, uint32 numFaces
    # Some have sizeofLOD as uint32 too.
    if hdr_size >= 12:
        num_verts, num_faces = struct.unpack_from('<II', data, pos)
        pos = pos_hdr + hdr_size
    else:
        # minimal
        num_verts, num_faces = struct.unpack_from('<II', data, pos)
        pos = pos_hdr + hdr_size
    verts = []
    for i in range(num_verts):
        chunk = data[pos:pos+vtx_size]
        if len(chunk) < vtx_size:
            raise ValueError('short vertex')
        # vertex: float px,py,pz, nx,ny,nz, tu,tv, (maybe tangents/rgba)
        px, py, pz, nx, ny, nz, tu, tv = struct.unpack_from('<ffffffff', chunk, 0)
        verts.append((px, py, pz, nx, ny, nz, tu, tv))
        pos += vtx_size
    faces = []
    for i in range(num_faces):
        chunk = data[pos:pos+face_size]
        if len(chunk) < face_size:
            raise ValueError('short face')
        a, b, c = struct.unpack_from('<III', chunk, 0)
        faces.append((a, b, c))
        pos += face_size
    return verts, faces


def build_v2_mesh(verts, faces):
    out = bytearray()
    out += b'version 2.00\n'
    hdr_size = 12
    vtx_size = 40  # 8 floats * 4 + 4 bytes rgba/tangent = 36 or 40
    face_size = 12
    # but we need to be compatible: use 40-byte vertices (pos,norm,uv,rgba+padding)
    # Actually Roblox v2 vertex is 40 bytes: 3 floats pos, 3 floats normal, 3 floats uv? wait
    # Common layout: float3 pos (12) + float3 normal (12) + float2 uv (8) + int32 tangent/rgba (4) = 36 bytes
    # or 40 bytes. Let's use 36 which is common.
    vtx_size = 36
    out += struct.pack('<HBB', hdr_size, vtx_size, face_size)
    out += struct.pack('<II', len(verts), len(faces))
    for (px, py, pz, nx, ny, nz, tu, tv) in verts:
        out += struct.pack('<ffffffffI', px, py, pz, nx, ny, nz, tu, tv, 0xff000000)
    for (a, b, c) in faces:
        out += struct.pack('<III', a, b, c)
    return bytes(out)


def parse_v3_v4_mesh(data):
    # v3.00/v4.00/v4.01/v5.00 formats vary. Attempt best-effort parsing.
    # v4.00 header (common):
    # "version 4.00\n"
    # uint16 sizeofMeshHeader
    # uint16 sizeofVertex
    # uint16 sizeofFace
    # uint16 sizeofLOD
    # uint32 numLODs
    # uint32 numVertices
    # uint32 numFaces
    # uint32 numTotalVerts? varies.
    nl = data.find(b'\n')
    if nl < 0:
        raise ValueError('no newline')
    header_line = data[:nl].strip()
    pos = nl + 1

    if header_line.startswith(b'version 3.'):
        # v3: uint16 headerSize, uint8 vertexSize, uint8 faceSize, uint8 lodSize, uint32 numLods?, uint32 numVerts, uint32 numFaces
        hdr_size, vtx_size, face_size, lod_size = struct.unpack_from('<HBBB', data, pos)
        # v3 layout can vary; common: hdr_size, vtx_size, face_size, lod_size, numVerts, numFaces
        # try to read based on header size
        base = pos
        pos += 2 + 1 + 1 + 1
        if hdr_size >= 16:
            # could be [unknown/numlod][numVerts][numFaces]
            vals = struct.unpack_from('<III', data, pos)
            # Heuristic: numVerts and numFaces are usually the larger sensible ones
            # common: numLodLevels(uint32), numVerts(uint32), numFaces(uint32)
            num_lods, num_verts, num_faces = vals
            pos = base + hdr_size
            # skip LOD sizes if present
            # In v3, LOD ranges may follow header
        else:
            num_verts, num_faces = struct.unpack_from('<II', data, pos)
            num_lods = 0
            pos = base + hdr_size
        # Read only the first LOD (full detail) vertices/faces
        # If LODs exist, v3 stores lod ranges after header sometimes; but this is fuzzy.
        verts = []
        for i in range(num_verts):
            chunk = data[pos:pos+vtx_size]
            if len(chunk) < vtx_size:
                raise ValueError('short vtx')
            px, py, pz, nx, ny, nz, tu, tv = struct.unpack_from('<ffffffff', chunk, 0)
            verts.append((px, py, pz, nx, ny, nz, tu, tv))
            pos += vtx_size
        faces = []
        for i in range(num_faces):
            chunk = data[pos:pos+face_size]
            if len(chunk) < face_size:
                raise ValueError('short face')
            a, b, c = struct.unpack_from('<III', chunk, 0)
            faces.append((a, b, c))
            pos += face_size
        return verts, faces

    if header_line.startswith(b'version 4.') or header_line.startswith(b'version 5.'):
        # v4/v5
        # uint16 sizeofMeshHeader
        # uint16 sizeofVertex
        # uint16 sizeofFace
        # uint16 sizeofLOD
        # uint32 numLODs (or uint16 in some)
        # uint32 numVertices
        # uint32 numFaces
        base = pos
        hdr_size, vtx_size, face_size, lod_size = struct.unpack_from('<HHHH', data, pos)
        pos += 8
        # read rest of header based on hdr_size
        remaining = hdr_size - 8
        if remaining < 12:
            raise ValueError('v4 header too small')
        # common layout: uint32 numLODs, uint32 numVerts, uint32 numFaces
        num_lods, num_verts, num_faces = struct.unpack_from('<III', data, pos)
        pos = base + hdr_size
        # some v4 have numBoneCount etc, but headerSize covers it

        # Read full-quality vertices/faces (LOD0 = all faces in v4?)
        # In v4, faces are ordered by LOD; LOD ranges come after vertices/faces.
        verts = []
        for i in range(num_verts):
            chunk = data[pos:pos+vtx_size]
            if len(chunk) < vtx_size:
                raise ValueError('short vtx')
            px, py, pz, nx, ny, nz, tu, tv = struct.unpack_from('<ffffffff', chunk, 0)
            # v4 may have tangents/colors after
            verts.append((px, py, pz, nx, ny, nz, tu, tv))
            pos += vtx_size
        faces = []
        for i in range(num_faces):
            chunk = data[pos:pos+face_size]
            if len(chunk) < face_size:
                raise ValueError('short face')
            a, b, c = struct.unpack_from('<III', chunk, 0)
            faces.append((a, b, c))
            pos += face_size

        # v4 stores LODs at the end: lod ranges (numLODs entries of sizeofLOD)
        # We want LOD0 (highest detail) = all faces up to lod[0] or just all faces.
        # Safest: keep all faces (highest detail) - client will render fine.
        # Some formats use num_faces as total including LODs; LOD0 count is first lod value.
        if num_lods > 0 and (pos + lod_size * num_lods) <= len(data):
            # try to read first lod face count
            try:
                if lod_size == 4:
                    lod0 = struct.unpack_from('<I', data, pos)[0]
                elif lod_size == 2:
                    lod0 = struct.unpack_from('<H', data, pos)[0]
                else:
                    lod0 = num_faces
                if 0 < lod0 <= num_faces:
                    faces = faces[:lod0]
            except Exception:
                pass

        return verts, faces

    raise ValueError('unsupported mesh version: ' + repr(header_line[:30]))


def convert_mesh(data):
    if data.startswith(b'version 1.'):
        # v1.x text mesh - 2014 client supports this.
        return None
    if data.startswith(b'version 2.00'):
        # v2.00 binary - 2014 client supports this.
        return None
    if data.startswith(b'version 3.') or data.startswith(b'version 4.') or data.startswith(b'version 5.'):
        verts, faces = parse_v3_v4_mesh(data)
        if not verts or not faces:
            raise ValueError('empty mesh')
        return build_v2_mesh(verts, faces)
    return None


def is_binary_rbxm(data):
    # Binary RBXM starts with "<roblox!" (signature)
    return data.startswith(b'<roblox!')


def main(argv):
    if len(argv) != 3:
        print('usage: legacy_asset_convert.py <in> <out>', file=sys.stderr)
        return 1
    inp, outp = argv[1], argv[2]
    data = open(inp, 'rb').read()
    if not data:
        return 2

    # Mesh?
    if data.startswith(b'version '):
        try:
            converted = convert_mesh(data)
        except Exception as e:
            print('mesh convert failed: %s' % e, file=sys.stderr)
            return 2
        if converted is None:
            return 2
        open(outp, 'wb').write(converted)
        return 0

    # Binary RBXM (modern) - not handled here (needs full RBXM parser).
    # A 2014 client may fail on SSTR/sharedstring-era files; we leave it unchanged.
    if is_binary_rbxm(data):
        # Could detect SSTR chunk presence as a signal, but we have no converter.
        return 2

    return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv))
