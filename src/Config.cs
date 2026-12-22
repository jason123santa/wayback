using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;

namespace WayBack14
{
    /// <summary>
    /// Small INI reader/writer that edits config.ini in place so the comments
    /// the user sees stay where they are.
    /// </summary>
    public class IniFile
    {
        private readonly string path;
        private readonly List<string> lines;

        public IniFile(string path)
        {
            this.path = path;
            if (File.Exists(path))
            {
                lines = new List<string>(File.ReadAllLines(path));
            }
            else
            {
                lines = new List<string>();
            }
        }

        public string Get(string section, string key, string fallback)
        {
            int sectionStart;
            int sectionEnd;
            if (!FindSection(section, out sectionStart, out sectionEnd))
            {
                return fallback;
            }

            for (int i = sectionStart + 1; i < sectionEnd; i++)
            {
                string line = lines[i].Trim();
                if (line.Length == 0 || line[0] == ';' || line[0] == '#')
                {
                    continue;
                }
                int eq = line.IndexOf('=');
                if (eq <= 0)
                {
                    continue;
                }
                if (string.Equals(line.Substring(0, eq).Trim(), key, StringComparison.OrdinalIgnoreCase))
                {
                    return line.Substring(eq + 1).Trim();
                }
            }
            return fallback;
        }

        public void Set(string section, string key, string value)
        {
            int sectionStart;
            int sectionEnd;
            if (!FindSection(section, out sectionStart, out sectionEnd))
            {
                if (lines.Count > 0 && lines[lines.Count - 1].Trim().Length != 0)
                {
                    lines.Add("");
                }
                lines.Add("[" + section + "]");
                lines.Add(key + " = " + value);
                return;
            }

            int lastContent = sectionStart;
            for (int i = sectionStart + 1; i < sectionEnd; i++)
            {
                string line = lines[i].Trim();
                if (line.Length == 0 || line[0] == ';' || line[0] == '#')
                {
                    continue;
                }
                lastContent = i;
                int eq = line.IndexOf('=');
                if (eq <= 0)
                {
                    continue;
                }
                if (string.Equals(line.Substring(0, eq).Trim(), key, StringComparison.OrdinalIgnoreCase))
                {
                    lines[i] = key + " = " + value;
                    return;
                }
            }

            lines.Insert(lastContent + 1, key + " = " + value);
        }

        public void Save()
        {
            File.WriteAllLines(path, lines.ToArray(), new System.Text.UTF8Encoding(false));
        }

        private bool FindSection(string section, out int start, out int end)
        {
            start = -1;
            end = lines.Count;
            for (int i = 0; i < lines.Count; i++)
            {
                string line = lines[i].Trim();
                if (line.Length < 2 || line[0] != '[' || line[line.Length - 1] != ']')
                {
                    continue;
                }
                if (start < 0)
                {
                    if (string.Equals(line.Substring(1, line.Length - 2).Trim(), section, StringComparison.OrdinalIgnoreCase))
                    {
                        start = i;
                    }
                }
                else
                {
                    end = i;
                    break;
                }
            }
            return start >= 0;
        }
    }

    public class Config
    {
        public string Root;
        public string ConfigPath;

        public int WebPort = 80;
        public string Host = "wayback.ll";
        public int DefaultGamePort = 53640;
        public bool AssetCache = true;
        public string RobloxCookie = "";
        public string MapsFolder = "maps";
        public string AvatarsFolder = "avatars";
        public string Username = "Player";
        public int UserId = 1;
        public bool Guest;
        public bool HostsPrompted;
        public bool CertPrompted;

        public static Config Load(string root)
        {
            Config c = new Config();
            c.Root = root;
            c.ConfigPath = Path.Combine(root, "config.ini");

            if (!File.Exists(c.ConfigPath))
            {
                throw new FileNotFoundException(
                    "config.ini is missing from the launcher folder.", c.ConfigPath);
            }

            IniFile ini = new IniFile(c.ConfigPath);

            c.WebPort = ParseInt(ini.Get("general", "port", "80"), 80);
            c.Host = ini.Get("general", "host", "wayback.ll");
            c.DefaultGamePort = ParseInt(ini.Get("game", "default_port", "53640"), 53640);
            c.AssetCache = ParseBool(ini.Get("assets", "cache", "1"), true);
            c.RobloxCookie = ini.Get("assets", "cookie", "");
            c.MapsFolder = ini.Get("maps", "folder", "maps");
            c.AvatarsFolder = ini.Get("avatars", "folder", "avatars");
            c.Username = ini.Get("account", "username", "Player");
            c.UserId = ParseInt(ini.Get("account", "user_id", "1"), 1);
            c.Guest = ParseBool(ini.Get("account", "guest", "0"), false);
            c.HostsPrompted = ParseBool(ini.Get("general", "hosts_prompted", "0"), false);
            c.CertPrompted = ParseBool(ini.Get("general", "cert_prompted", "0"), false);

            if (c.Username.Trim().Length == 0)
            {
                c.Username = "Player";
            }
            if (c.UserId <= 0)
            {
                c.UserId = 1;
            }
            if (c.MapsFolder.Trim().Length == 0)
            {
                c.MapsFolder = "maps";
            }
            if (c.AvatarsFolder.Trim().Length == 0)
            {
                c.AvatarsFolder = "avatars";
            }
            return c;
        }

        public string AvatarsFolderFullPath
        {
            get
            {
                if (Path.IsPathRooted(AvatarsFolder))
                {
                    return AvatarsFolder;
                }
                return Path.GetFullPath(Path.Combine(Root, AvatarsFolder));
            }
        }

        public string MapsFolderFullPath
        {
            get
            {
                if (Path.IsPathRooted(MapsFolder))
                {
                    return MapsFolder;
                }
                return Path.GetFullPath(Path.Combine(Root, MapsFolder));
            }
        }

        public string ClientExe
        {
            get { return PlayerExeFor("2014M"); }
        }

        public string StudioExe
        {
            get { return StudioExeFor("2014M"); }
        }

        /// <summary>clients\&lt;id&gt;\player\RobloxPlayerBeta.exe.</summary>
        public string PlayerExeFor(string clientId)
        {
            return Path.Combine(ClientFolder(clientId, "player"), "RobloxPlayerBeta.exe");
        }

        /// <summary>clients\&lt;id&gt;\rcc\RCCService.exe.</summary>
        public string RccExeFor(string clientId)
        {
            return Path.Combine(ClientFolder(clientId, "rcc"), "RCCService.exe");
        }

        /// <summary>clients\&lt;id&gt;\studio\RobloxStudioBeta.exe.</summary>
        public string StudioExeFor(string clientId)
        {
            return Path.Combine(ClientFolder(clientId, "studio"), "RobloxStudioBeta.exe");
        }

        public bool HasClient(string clientId)
        {
            return Directory.Exists(ClientDir(clientId));
        }

        /// <summary>
        /// Resolve clients\&lt;id&gt; case-insensitively. The bundle ships
        /// "2016l", while the UI and API spell the client "2016L"; Windows
        /// accepts either, but Wine on a case-sensitive filesystem does not.
        /// </summary>
        private string ClientDir(string clientId)
        {
            if (string.IsNullOrEmpty(clientId) || clientId.Trim().Length == 0)
            {
                clientId = "2014M";
            }
            string clientsDir = Path.Combine(Root, "clients");
            try
            {
                if (Directory.Exists(clientsDir))
                {
                    foreach (string dir in Directory.GetDirectories(clientsDir))
                    {
                        if (string.Equals(Path.GetFileName(dir), clientId,
                            StringComparison.OrdinalIgnoreCase))
                        {
                            return dir;
                        }
                    }
                }
            }
            catch
            {
            }
            return Path.Combine(clientsDir, clientId);
        }

        /// <summary>
        /// clients\&lt;id&gt;\player, clients\&lt;id&gt;\rcc, etc. Keeping the
        /// build name in one place makes it easy to drop another client next
        /// to 2014M.
        /// </summary>
        private string ClientFolder(string clientId, string kind)
        {
            return Path.Combine(ClientDir(clientId), kind);
        }

        public string SiteUrl
        {
            get
            {
                return "http://" + Host + (WebPort == 80 ? "" : ":" + WebPort.ToString(CultureInfo.InvariantCulture));
            }
        }

        public void Save()
        {
            IniFile ini = new IniFile(ConfigPath);
            ini.Set("general", "port", WebPort.ToString(CultureInfo.InvariantCulture));
            ini.Set("general", "host", Host);
            ini.Set("game", "default_port", DefaultGamePort.ToString(CultureInfo.InvariantCulture));
            ini.Set("assets", "cache", AssetCache ? "1" : "0");
            ini.Set("assets", "cookie", RobloxCookie);
            ini.Set("maps", "folder", MapsFolder);
            ini.Set("avatars", "folder", AvatarsFolder);
            ini.Set("account", "username", Username);
            ini.Set("account", "user_id", UserId.ToString(CultureInfo.InvariantCulture));
            ini.Set("account", "guest", Guest ? "1" : "0");
            ini.Set("general", "hosts_prompted", HostsPrompted ? "1" : "0");
            ini.Set("general", "cert_prompted", CertPrompted ? "1" : "0");
            ini.Save();
        }

        public static int ParseInt(string value, int fallback)
        {
            int result;
            if (int.TryParse(value, NumberStyles.Integer, CultureInfo.InvariantCulture, out result))
            {
                return result;
            }
            return fallback;
        }

        public static bool ParseBool(string value, bool fallback)
        {
            if (value == null)
            {
                return fallback;
            }
            string v = value.Trim().ToLowerInvariant();
            if (v == "1" || v == "true" || v == "yes" || v == "on")
            {
                return true;
            }
            if (v == "0" || v == "false" || v == "no" || v == "off")
            {
                return false;
            }
            return fallback;
        }
    }
}
