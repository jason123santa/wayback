using System;
using System.Collections.Generic;
using System.IO;
using System.IO.Compression;

namespace WayBack14
{
    public class MapEntry
    {
        public string Path = "";
        public string Name = "";
        public string PreviewPath = "";

        public override string ToString()
        {
            return Name;
        }
    }

    /// <summary>
    /// Finds .rbxl/.rbxlx files (and their .gz-packed forms) under the maps
    /// folder, plus the preview picture that may sit next to them (same file
    /// name, .png/.jpg/.jpeg). Game archives (.7z) are listed too: their name
    /// and picture come from the archive itself.
    /// </summary>
    public static class MapScanner
    {
        /// <param name="root">Bundle folder, used to find 7z.exe and cache the
        /// picture unpacked from an archive.</param>
        public static List<MapEntry> Scan(string folder, string root)
        {
            List<MapEntry> maps = new List<MapEntry>();
            if (folder == null || folder.Length == 0 || !Directory.Exists(folder))
            {
                return maps;
            }

            // "*.rbxl" also matches .rbxlx through the old 8.3 rules on some
            // Windows versions, so collect into a set keyed by full path.
            Dictionary<string, string> seen = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            AddFiles(seen, folder, "*.rbxl");
            AddFiles(seen, folder, "*.rbxlx");
            AddFiles(seen, folder, "*.rbxl.gz");
            AddFiles(seen, folder, "*.rbxlx.gz");
            AddFiles(seen, folder, "*.7z");

            List<string> files = new List<string>(seen.Values);
            files.Sort(StringComparer.OrdinalIgnoreCase);

            foreach (string file in files)
            {
                // The ORRH bundles ship places as .rbxl.gz. When the player
                // has also unpacked one beside the archive, list only the
                // unpacked file so the place does not appear twice.
                string plain = UncompressedPath(file);
                if (!string.Equals(plain, file, StringComparison.OrdinalIgnoreCase)
                    && File.Exists(plain))
                {
                    continue;
                }

                if (SevenZip.IsArchive(file))
                {
                    maps.Add(ScanArchive(file, root));
                    continue;
                }

                MapEntry entry = new MapEntry();
                entry.Path = file;
                entry.Name = Path.GetFileNameWithoutExtension(plain);
                entry.PreviewPath = FindPreview(plain);
                maps.Add(entry);
            }
            return maps;
        }

        /// <summary>
        /// A .7z game: the name and id live in info.ini, the picture is
        /// unpacked to data\preview so the preview box can show it.
        /// </summary>
        private static MapEntry ScanArchive(string archivePath, string root)
        {
            MapEntry entry = new MapEntry();
            entry.Path = archivePath;
            entry.Name = Path.GetFileNameWithoutExtension(archivePath);

            GameArchive archive = SevenZip.Open(root, archivePath);
            if (archive.Info.Count > 0)
            {
                entry.Name = archive.Name;
            }

            entry.PreviewPath = SevenZip.ExtractPreview(root, archive);
            if (entry.PreviewPath.Length == 0)
            {
                // A picture dropped next to the archive still works.
                entry.PreviewPath = FindPreview(UncompressedPath(archivePath));
            }
            return entry;
        }

        /// <summary>
        /// Unpack the place inside a .7z into data\mapcache. Studio can only
        /// open a real file; the archive stays the source of truth.
        /// </summary>
        public static string ExtractArchivePlace(string archivePath, string root, out bool created)
        {
            GameArchive archive = SevenZip.Open(root, archivePath);
            string place = SevenZip.ExtractPlace(root, archive);
            created = archive.Extracted;
            return place;
        }

        /// <summary>True for a .gz-packed place.</summary>
        public static bool IsCompressed(string path)
        {
            return path != null && path.EndsWith(".gz", StringComparison.OrdinalIgnoreCase);
        }

        /// <summary>"Map.rbxl.gz" becomes "Map.rbxl"; anything else is unchanged.</summary>
        public static string UncompressedPath(string path)
        {
            if (!IsCompressed(path))
            {
                return path;
            }
            string inner = path.Substring(0, path.Length - 3);
            string ext = Path.GetExtension(inner);
            if (!string.Equals(ext, ".rbxl", StringComparison.OrdinalIgnoreCase)
                && !string.Equals(ext, ".rbxlx", StringComparison.OrdinalIgnoreCase))
            {
                inner += ".rbxl";
            }
            return inner;
        }

        /// <summary>
        /// Unpack a .gz place to targetPath. Studio only opens uncompressed
        /// files, so the launcher offers this before handing one over.
        /// </summary>
        public static void DecompressTo(string archivePath, string targetPath)
        {
            string dir = Path.GetDirectoryName(targetPath);
            if (!string.IsNullOrEmpty(dir) && !Directory.Exists(dir))
            {
                Directory.CreateDirectory(dir);
            }

            string temp = targetPath + ".tmp";
            using (FileStream input = File.OpenRead(archivePath))
            using (GZipStream gzip = new GZipStream(input, CompressionMode.Decompress))
            using (FileStream output = File.Create(temp))
            {
                byte[] buffer = new byte[65536];
                int read;
                while ((read = gzip.Read(buffer, 0, buffer.Length)) > 0)
                {
                    output.Write(buffer, 0, read);
                }
            }

            if (File.Exists(targetPath))
            {
                File.Delete(targetPath);
            }
            File.Move(temp, targetPath);
        }

        private static void AddFiles(Dictionary<string, string> seen, string folder, string pattern)
        {
            try
            {
                string[] files = Directory.GetFiles(folder, pattern, SearchOption.AllDirectories);
                foreach (string file in files)
                {
                    if (!seen.ContainsKey(file))
                    {
                        seen.Add(file, file);
                    }
                }
            }
            catch (UnauthorizedAccessException)
            {
            }
            catch (IOException)
            {
            }
        }

        public static string FindPreview(string mapPath)
        {
            try
            {
                string dir = Path.GetDirectoryName(mapPath);
                if (dir == null || !Directory.Exists(dir))
                {
                    return "";
                }
                string baseName = Path.GetFileNameWithoutExtension(mapPath);
                string[] extensions = new string[] { ".png", ".jpg", ".jpeg" };
                foreach (string extension in extensions)
                {
                    string candidate = Path.Combine(dir, baseName + extension);
                    if (File.Exists(candidate))
                    {
                        return candidate;
                    }
                }

                // Match "Map.PNG" and friends on case-sensitive paths too.
                string[] existing = Directory.GetFiles(dir);
                foreach (string file in existing)
                {
                    string name = Path.GetFileNameWithoutExtension(file);
                    string extension = Path.GetExtension(file);
                    if (!string.Equals(name, baseName, StringComparison.OrdinalIgnoreCase))
                    {
                        continue;
                    }
                    if (string.Equals(extension, ".png", StringComparison.OrdinalIgnoreCase)
                        || string.Equals(extension, ".jpg", StringComparison.OrdinalIgnoreCase)
                        || string.Equals(extension, ".jpeg", StringComparison.OrdinalIgnoreCase))
                    {
                        return file;
                    }
                }
            }
            catch
            {
            }
            return "";
        }
    }
}
