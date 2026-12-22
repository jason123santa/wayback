using System;
using System.ComponentModel;
using System.Diagnostics;
using System.IO;
using System.Text;

namespace WayBack14
{
    /// <summary>
    /// The 2014 client has the site address compiled in, so wayback.ll has to
    /// resolve to this machine. That means a hosts file entry, which needs
    /// administrator rights: the launcher re-runs itself elevated with
    /// --add-hosts rather than asking for a permanent elevation.
    /// </summary>
    public static class HostsFile
    {
        /// <summary>
        /// Every name the client uses: the bare host for the site, www for the
        /// asset links inside the core scripts, and the api/logging names the
        /// client probes for settings.
        /// </summary>
        public static string[] HostNames(string host)
        {
            return new string[]
            {
                host,
                "www." + host,
                "api." + host,
                "clientsettings.api." + host,
                "assetgame.api." + host,
                "logging.service." + host,
                "wiki." + host,
                // RCCService's URL trust check accepts any *.roblox.com name
                // and rejects wayback.ll. This name does not exist in real DNS,
                // so redirecting it is safe, and it keeps RCC's settings and
                // place fetches on this machine.
                host + ".roblox.com"
            };
        }

        /// <summary>True when every name in the list is already redirected.</summary>
        public static bool AllPresent(string[] hosts)
        {
            for (int i = 0; i < hosts.Length; i++)
            {
                if (!HasEntry(hosts[i]))
                {
                    return false;
                }
            }
            return true;
        }

        private static bool IsWindows
        {
            get
            {
                PlatformID p = Environment.OSVersion.Platform;
                return p != PlatformID.Unix && p != PlatformID.MacOSX && (int)p != 128;
            }
        }

        public static string Path
        {
            get
            {
                if (IsWindows)
                {
                    return System.IO.Path.Combine(Environment.SystemDirectory, @"drivers\etc\hosts");
                }
                return "/etc/hosts";
            }
        }

        public static bool HasEntry(string host)
        {
            try
            {
                if (!File.Exists(Path))
                {
                    return false;
                }
                string[] lines = File.ReadAllLines(Path);
                foreach (string raw in lines)
                {
                    string line = raw.Trim();
                    if (line.Length == 0 || line[0] == '#' || line[0] == ';')
                    {
                        continue;
                    }
                    string[] parts = line.Split(new char[] { ' ', '\t' }, StringSplitOptions.RemoveEmptyEntries);
                    // parts[0] is the address; anything after it is a host name.
                    for (int i = 1; i < parts.Length; i++)
                    {
                        if (string.Equals(parts[i], host, StringComparison.OrdinalIgnoreCase))
                        {
                            return true;
                        }
                    }
                }
                return false;
            }
            catch
            {
                return false;
            }
        }

        /// <summary>Append the redirects. Must already be running elevated.</summary>
        public static void Add(string[] hosts)
        {
            string path = Path;
            if (!File.Exists(path))
            {
                throw new FileNotFoundException("The hosts file was not found.", path);
            }

            string text = File.ReadAllText(path);
            if (text.Length > 0 && text[text.Length - 1] != '\n')
            {
                text += "\r\n";
            }
            text += "\r\n# WayBack - added by the launcher\r\n";
            for (int i = 0; i < hosts.Length; i++)
            {
                text += "127.0.0.1 " + hosts[i] + "\r\n";
            }

            FileAttributes attributes = File.GetAttributes(path);
            if ((attributes & FileAttributes.ReadOnly) != 0)
            {
                File.SetAttributes(path, attributes & ~FileAttributes.ReadOnly);
            }

            File.WriteAllText(path, text, new UTF8Encoding(false));
        }

        /// <summary>
        /// Ask for permission and append the entries in a second copy of the
        /// launcher (Windows) or via pkexec (Linux). Returns true when the
        /// entries are there afterwards.
        /// </summary>
        public static bool AddElevated(string exePath, string[] hosts)
        {
            try
            {
                if (IsWindows)
                {
                    ProcessStartInfo info = new ProcessStartInfo(exePath);
                    info.Arguments = "--add-hosts " + string.Join(" ", hosts);
                    info.UseShellExecute = true;
                    info.Verb = "runas";
                    info.WindowStyle = ProcessWindowStyle.Hidden;
                    using (Process child = Process.Start(info))
                    {
                        if (child == null)
                        {
                            return false;
                        }
                        if (!child.WaitForExit(60000))
                        {
                            return false;
                        }
                        return child.ExitCode == 0;
                    }
                }
                else
                {
                    // Build a shell command that appends the block. pkexec prompts
                    // graphically on most desktop distros.
                    string block = "\\n# WayBack - added by the launcher\\n";
                    for (int i = 0; i < hosts.Length; i++)
                    {
                        block += "127.0.0.1 " + hosts[i] + "\\n";
                    }
                    string cmd = "printf '" + block.Replace("'", "'\\''") + "' >> /etc/hosts";
                    ProcessStartInfo info = new ProcessStartInfo("pkexec");
                    info.Arguments = "sh -c " + QuoteSh(cmd);
                    info.UseShellExecute = false;
                    using (Process child = Process.Start(info))
                    {
                        if (child == null) return false;
                        if (!child.WaitForExit(120000)) return false;
                        return child.ExitCode == 0 && AllPresent(hosts);
                    }
                }
            }
            catch (Win32Exception)
            {
                // The user declined the elevation prompt.
                return false;
            }
            catch
            {
                return false;
            }
        }

        private static string QuoteSh(string value)
        {
            return "'" + value.Replace("'", "'\\''") + "'";
        }
    }
}
