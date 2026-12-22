using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Security.Cryptography;
using System.Text;

namespace WayBack14
{
    /// <summary>
    /// What a game archive contains: the place file, the picture and the
    /// info.ini fields (id, name, creator...).
    /// </summary>
    public class GameArchive
    {
        public string Path = "";
        public List<string> Entries = new List<string>();
        public string PlaceEntry = "";
        public string PreviewEntry = "";
        public Dictionary<string, string> Info =
            new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);

        /// <summary>True when ExtractPlace had to rebuild the cached copy.</summary>
        public bool Extracted;

        public string Name
        {
            get
            {
                string value;
                if (Info.TryGetValue("name", out value) && value.Trim().Length > 0)
                {
                    return value.Trim();
                }
                return System.IO.Path.GetFileNameWithoutExtension(Path);
            }
        }

        /// <summary>The place id from info.ini, or 0 when it does not say.</summary>
        public int PlaceId
        {
            get
            {
                string value;
                if (!Info.TryGetValue("id", out value))
                {
                    return 0;
                }
                int id;
                if (!int.TryParse(value.Trim(), NumberStyles.Integer,
                        CultureInfo.InvariantCulture, out id))
                {
                    return 0;
                }
                return id > 0 ? id : 0;
            }
        }
    }

    /// <summary>
    /// Reads game archives with 7z.exe.
    ///
    /// A game may be shipped as &lt;name&gt;.7z holding the place file, a
    /// picture and an info.ini with the game's own id and name. The .NET
    /// Framework that the launcher targets has no 7z support, so this shells
    /// out to 7z.exe, which the bundle ships under server\7zip.
    ///
    /// PHP does the same on the server side (www\inc\archive.php); both read
    /// info.ini literally because parse_ini_file() would mangle values.
    /// </summary>
    public static class SevenZip
    {
        private static string cachedRoot;
        private static string cachedExe;

        public static bool IsArchive(string path)
        {
            return path != null
                && path.EndsWith(".7z", StringComparison.OrdinalIgnoreCase);
        }

        /// <summary>7z.exe for this bundle, or "" when none was found.</summary>
        private static bool IsWindows
        {
            get
            {
                PlatformID p = Environment.OSVersion.Platform;
                return p != PlatformID.Unix && p != PlatformID.MacOSX && (int)p != 128;
            }
        }

        public static string ExePath(string root)
        {
            if (cachedExe != null && string.Equals(cachedRoot, root, StringComparison.OrdinalIgnoreCase))
            {
                return cachedExe;
            }

            cachedRoot = root;
            cachedExe = "";

            List<string> candidates = new List<string>();
            if (IsWindows)
            {
                if (root != null && root.Length > 0)
                {
                    candidates.Add(Path.Combine(Path.Combine(Path.Combine(root, "server"), "7zip"), "7z.exe"));
                    candidates.Add(Path.Combine(root, "7z.exe"));
                }
                candidates.Add(@"C:\Program Files\7-Zip\7z.exe");
                candidates.Add(@"C:\Program Files (x86)\7-Zip\7z.exe");
            }
            else
            {
                // Common names on Linux/macOS.
                string[] names = new string[] { "7zz", "7z", "7za", "7zr" };
                string path = Environment.GetEnvironmentVariable("PATH");
                char sep = Path.PathSeparator;
                if (path != null && path.Length > 0)
                {
                    string[] dirs = path.Split(sep);
                    foreach (string dir in dirs)
                    {
                        string trimmed = dir.Trim();
                        if (trimmed.Length == 0) continue;
                        foreach (string name in names)
                        {
                            try
                            {
                                string candidate = Path.Combine(trimmed, name);
                                if (File.Exists(candidate))
                                {
                                    cachedExe = candidate;
                                    return cachedExe;
                                }
                            }
                            catch { }
                        }
                    }
                }
                return cachedExe;
            }

            foreach (string candidate in candidates)
            {
                if (File.Exists(candidate))
                {
                    cachedExe = candidate;
                    return cachedExe;
                }
            }

            // Last resort: a 7z.exe somewhere on PATH.
            string pathEnv = Environment.GetEnvironmentVariable("PATH");
            if (pathEnv != null && pathEnv.Length > 0)
            {
                char sep = Path.PathSeparator;
                string[] dirs = pathEnv.Split(sep);
                foreach (string dir in dirs)
                {
                    string trimmed = dir.Trim();
                    if (trimmed.Length == 0)
                    {
                        continue;
                    }
                    string candidate;
                    try
                    {
                        candidate = Path.Combine(trimmed, "7z.exe");
                    }
                    catch
                    {
                        continue;
                    }
                    if (File.Exists(candidate))
                    {
                        cachedExe = candidate;
                        return cachedExe;
                    }
                }
            }
            return cachedExe;
        }

        /// <summary>List entries, find the place/picture and read info.ini.</summary>
        public static GameArchive Open(string root, string archivePath)
        {
            GameArchive archive = new GameArchive();
            archive.Path = archivePath;

            if (!IsArchive(archivePath) || !File.Exists(archivePath)
                || ExePath(root).Length == 0)
            {
                return archive;
            }

            archive.Entries = ListEntries(root, archivePath);
            archive.PlaceEntry = FindPlaceEntry(archive.Entries);
            archive.PreviewEntry = FindPreviewEntry(archive.Entries);

            string infoEntry = FindEntry(archive.Entries, "info.ini");
            if (infoEntry.Length > 0)
            {
                archive.Info = ReadInfo(root, archivePath, infoEntry);
            }
            return archive;
        }

        /// <summary>Entry names in archive order.</summary>
        public static List<string> ListEntries(string root, string archivePath)
        {
            List<string> names = new List<string>();
            byte[] output;
            if (!Run(root, "l -ba -slt " + Quote(archivePath), out output))
            {
                return names;
            }

            string text = Decode(output);
            string[] lines = text.Split(new char[] { '\r', '\n' }, StringSplitOptions.RemoveEmptyEntries);
            foreach (string line in lines)
            {
                if (line.StartsWith("Path = ", StringComparison.Ordinal))
                {
                    names.Add(line.Substring(7));
                }
            }
            return names;
        }

        /// <summary>Case-insensitive lookup of one entry by its file name.</summary>
        public static string FindEntry(List<string> entries, string fileName)
        {
            foreach (string name in entries)
            {
                string leaf = Leaf(name);
                if (string.Equals(leaf, fileName, StringComparison.OrdinalIgnoreCase))
                {
                    return name;
                }
            }
            return "";
        }

        /// <summary>game.rbxl/game.rbxlx if present, else the first place entry.</summary>
        private static string FindPlaceEntry(List<string> entries)
        {
            string fallback = "";
            foreach (string name in entries)
            {
                string leaf = Leaf(name);
                if (string.Equals(leaf, "game.rbxl", StringComparison.OrdinalIgnoreCase)
                    || string.Equals(leaf, "game.rbxlx", StringComparison.OrdinalIgnoreCase))
                {
                    return name;
                }
                string ext = Path.GetExtension(leaf);
                if (fallback.Length == 0
                    && (string.Equals(ext, ".rbxl", StringComparison.OrdinalIgnoreCase)
                        || string.Equals(ext, ".rbxlx", StringComparison.OrdinalIgnoreCase)))
                {
                    fallback = name;
                }
            }
            return fallback;
        }

        /// <summary>pic.png / pic.jpg / pic.jpeg, the archive's game picture.</summary>
        private static string FindPreviewEntry(List<string> entries)
        {
            foreach (string name in entries)
            {
                string leaf = Leaf(name);
                string ext = Path.GetExtension(leaf);
                if (!string.Equals(Path.GetFileNameWithoutExtension(leaf), "pic",
                        StringComparison.OrdinalIgnoreCase))
                {
                    continue;
                }
                if (string.Equals(ext, ".png", StringComparison.OrdinalIgnoreCase)
                    || string.Equals(ext, ".jpg", StringComparison.OrdinalIgnoreCase)
                    || string.Equals(ext, ".jpeg", StringComparison.OrdinalIgnoreCase))
                {
                    return name;
                }
            }
            return "";
        }

        /// <summary>Extract the archive's picture into data\preview and return it.</summary>
        public static string ExtractPreview(string root, GameArchive archive)
        {
            if (archive.PreviewEntry.Length == 0)
            {
                return "";
            }

            string dir = Path.Combine(Path.Combine(root, "data"), "preview");
            string ext = Path.GetExtension(archive.PreviewEntry).ToLowerInvariant();
            if (ext.Length == 0)
            {
                ext = ".png";
            }
            string dest = Path.Combine(dir, Hash(archive.Path) + ext);

            try
            {
                FileInfo source = new FileInfo(archive.Path);
                if (File.Exists(dest) && new FileInfo(dest).Length > 0
                    && File.GetLastWriteTimeUtc(dest) >= source.LastWriteTimeUtc)
                {
                    return dest;
                }
            }
            catch
            {
            }

            if (ExtractEntry(root, archive.Path, archive.PreviewEntry, dest))
            {
                return dest;
            }
            return "";
        }

        /// <summary>
        /// Unpack the place into data\mapcache and return that copy. Studio can
        /// only open a real file; the .7z stays the source of truth.
        /// </summary>
        public static string ExtractPlace(string root, GameArchive archive)
        {
            if (archive.PlaceEntry.Length == 0)
            {
                return "";
            }

            string ext = Path.GetExtension(archive.PlaceEntry).ToLowerInvariant();
            if (ext != ".rbxl" && ext != ".rbxlx")
            {
                ext = ".rbxl";
            }

            // One folder per archive, named after the game so Studio's title
            // bar says something readable. The short hash keeps two archives
            // with the same game name apart.
            string key = Hash(archive.Path);
            string safeName = SafeFileName(archive.Name);
            string mapcache = Path.Combine(Path.Combine(root, "data"), "mapcache");
            string folder = Path.Combine(mapcache, safeName + " " + key.Substring(0, 8));
            string dest = Path.Combine(folder, safeName + ext);
            string meta = Path.Combine(folder, "extract.meta");

            string stamp = "";
            try
            {
                FileInfo source = new FileInfo(archive.Path);
                stamp = source.Length.ToString(CultureInfo.InvariantCulture) + " "
                    + source.LastWriteTimeUtc.Ticks.ToString(CultureInfo.InvariantCulture)
                    + " " + archive.PlaceEntry;
                if (File.Exists(dest) && new FileInfo(dest).Length > 0
                    && File.Exists(meta) && File.ReadAllText(meta) == stamp)
                {
                    return dest;
                }
            }
            catch
            {
            }

            if (!ExtractEntry(root, archive.Path, archive.PlaceEntry, dest))
            {
                return "";
            }

            archive.Extracted = true;

            try
            {
                File.WriteAllText(meta, stamp);
            }
            catch
            {
            }
            return dest;
        }

        /// <summary>
        /// Extract one entry to dest. Unpacks into a temporary folder first so
        /// a half-written place is never handed to the client or Studio.
        /// </summary>
        public static bool ExtractEntry(string root, string archivePath, string entry, string dest)
        {
            if (ExePath(root).Length == 0 || entry == null || entry.Length == 0
                || !File.Exists(archivePath))
            {
                return false;
            }

            string tempDir = dest + ".tmp" + Guid.NewGuid().ToString("N");
            try
            {
                Directory.CreateDirectory(tempDir);
            }
            catch
            {
                return false;
            }

            bool ok = false;
            try
            {
                byte[] output;
                string arguments = "e -y -spd -o" + Quote(tempDir)
                    + " " + Quote(archivePath) + " " + Quote(entry);
                if (Run(root, arguments, out output))
                {
                    string extracted = Path.Combine(tempDir, Leaf(entry));
                    if (File.Exists(extracted))
                    {
                        string dir = Path.GetDirectoryName(dest);
                        if (!string.IsNullOrEmpty(dir) && !Directory.Exists(dir))
                        {
                            Directory.CreateDirectory(dir);
                        }
                        if (File.Exists(dest))
                        {
                            File.Delete(dest);
                        }
                        File.Move(extracted, dest);
                        ok = true;
                    }
                }
            }
            catch
            {
                ok = false;
            }
            finally
            {
                try
                {
                    if (Directory.Exists(tempDir))
                    {
                        Directory.Delete(tempDir, true);
                    }
                }
                catch
                {
                }
            }
            return ok;
        }

        /// <summary>id/name/creator/... from an archive's info.ini.</summary>
        private static Dictionary<string, string> ReadInfo(string root, string archivePath, string entry)
        {
            Dictionary<string, string> info =
                new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);

            byte[] output;
            if (!Run(root, "e -so -spd " + Quote(archivePath) + " " + Quote(entry), out output))
            {
                return info;
            }
            return ParseIni(Decode(output));
        }

        /// <summary>
        /// Parse an INI-like text literally. Only the simple key = value shape
        /// is needed; quoted values lose their quotes and "null" stays a word.
        /// </summary>
        public static Dictionary<string, string> ParseIni(string text)
        {
            Dictionary<string, string> values =
                new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            if (text == null || text.Length == 0)
            {
                return values;
            }

            string[] lines = text.Split(new char[] { '\r', '\n' }, StringSplitOptions.RemoveEmptyEntries);
            foreach (string raw in lines)
            {
                string line = raw.Trim();
                if (line.Length == 0 || line[0] == ';' || line[0] == '#')
                {
                    continue;
                }
                int eq = line.IndexOf('=');
                if (eq < 0)
                {
                    continue;
                }
                string key = line.Substring(0, eq).Trim();
                string value = line.Substring(eq + 1).Trim();
                if (value.Length >= 2)
                {
                    char first = value[0];
                    char last = value[value.Length - 1];
                    if ((first == '"' && last == '"') || (first == '\'' && last == '\''))
                    {
                        value = value.Substring(1, value.Length - 2);
                    }
                }
                if (key.Length > 0)
                {
                    values[key] = value;
                }
            }
            return values;
        }

        // ------------------------------------------------------------------
        // Process plumbing
        // ------------------------------------------------------------------

        private static bool Run(string root, string arguments, out byte[] output)
        {
            output = null;
            string exe = ExePath(root);
            if (exe.Length == 0)
            {
                return false;
            }

            ProcessStartInfo info = new ProcessStartInfo(exe);
            info.Arguments = arguments;
            info.UseShellExecute = false;
            info.CreateNoWindow = true;
            info.RedirectStandardOutput = true;
            info.RedirectStandardError = true;
            info.WorkingDirectory = Path.GetDirectoryName(exe);

            try
            {
                using (Process process = Process.Start(info))
                {
                    if (process == null)
                    {
                        return false;
                    }

                    // 7z writes the payload to stdout and messages to stderr.
                    // Read stdout first (it is the big stream), then drain
                    // stderr so the child never blocks on a full pipe.
                    MemoryStream buffer = new MemoryStream();
                    Stream source = process.StandardOutput.BaseStream;
                    byte[] chunk = new byte[65536];
                    int read;
                    while ((read = source.Read(chunk, 0, chunk.Length)) > 0)
                    {
                        buffer.Write(chunk, 0, read);
                    }
                    process.StandardError.ReadToEnd();
                    process.WaitForExit();

                    if (process.ExitCode != 0)
                    {
                        return false;
                    }
                    output = buffer.ToArray();
                    return true;
                }
            }
            catch
            {
                return false;
            }
        }

        private static string Decode(byte[] bytes)
        {
            if (bytes == null || bytes.Length == 0)
            {
                return "";
            }
            string text = new UTF8Encoding(false).GetString(bytes);
            if (text.IndexOf('\uFFFD') >= 0)
            {
                text = Encoding.Default.GetString(bytes);
            }
            if (text.Length > 0 && text[0] == '\uFEFF')
            {
                text = text.Substring(1);
            }
            return text;
        }

        /// <summary>Quote one argument. Windows file names cannot hold a quote.</summary>
        private static string Quote(string value)
        {
            return "\"" + value + "\"";
        }

        /// <summary>The file name part of an archive entry ("a\b\c.rbxl" -&gt; "c.rbxl").</summary>
        private static string Leaf(string entry)
        {
            if (entry == null)
            {
                return "";
            }
            string normalised = entry.Replace('\\', '/');
            int slash = normalised.LastIndexOf('/');
            return slash < 0 ? normalised : normalised.Substring(slash + 1);
        }

        /// <summary>A file/folder name that Windows accepts, never empty.</summary>
        private static string SafeFileName(string name)
        {
            if (name == null)
            {
                return "game";
            }

            char[] invalid = Path.GetInvalidFileNameChars();
            StringBuilder builder = new StringBuilder(name.Length);
            foreach (char value in name)
            {
                bool bad = false;
                foreach (char test in invalid)
                {
                    if (test == value)
                    {
                        bad = true;
                        break;
                    }
                }
                if (!bad)
                {
                    builder.Append(value);
                }
            }

            string cleaned = builder.ToString().Trim().TrimEnd('.');
            if (cleaned.Length > 80)
            {
                cleaned = cleaned.Substring(0, 80).Trim().TrimEnd('.');
            }
            return cleaned.Length == 0 ? "game" : cleaned;
        }

        /// <summary>Stable short name for a cached extraction.</summary>
        private static string Hash(string text)
        {
            using (SHA1 sha = SHA1.Create())
            {
                byte[] digest = sha.ComputeHash(Encoding.UTF8.GetBytes(text.ToLowerInvariant()));
                StringBuilder builder = new StringBuilder(digest.Length * 2);
                foreach (byte value in digest)
                {
                    builder.Append(value.ToString("x2", CultureInfo.InvariantCulture));
                }
                return builder.ToString();
            }
        }
    }
}
