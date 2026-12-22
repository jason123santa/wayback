using System;
using System.ComponentModel;
using System.Diagnostics;

namespace WayBack14
{
    /// <summary>
    /// Runs the parts of the setup that need administrator rights in a second
    /// copy of the launcher: the hosts file entries and trusting the local
    /// HTTPS certificate. Doing both in one elevated run means one UAC prompt,
    /// and that UAC prompt replaces the "Security Warning" dialog Windows
    /// would otherwise show for the certificate.
    /// </summary>
    public static class ElevatedSetup
    {
        /// <summary>
        /// Returns true when the helper finished and reported success. An empty
        /// certificate path skips the certificate part; an empty host list
        /// skips the hosts part.
        /// </summary>
        private static bool IsWindows
        {
            get
            {
                PlatformID p = Environment.OSVersion.Platform;
                return p != PlatformID.Unix && p != PlatformID.MacOSX && (int)p != 128;
            }
        }

        public static bool Run(string exePath, string certPath, string[] hosts)
        {
            try
            {
                if (IsWindows)
                {
                    ProcessStartInfo info = new ProcessStartInfo(exePath);
                    // "-" is the helper's way of saying "no certificate", so an
                    // empty argument never has to survive command line parsing.
                    string cert = (certPath == null || certPath.Length == 0) ? "-" : certPath;
                    string arguments = "--setup " + Quote(cert);
                    for (int i = 0; hosts != null && i < hosts.Length; i++)
                    {
                        arguments += " " + hosts[i];
                    }

                    info.Arguments = arguments;
                    info.UseShellExecute = true;
                    info.Verb = "runas";
                    info.WindowStyle = ProcessWindowStyle.Hidden;
                    using (Process child = Process.Start(info))
                    {
                        if (child == null)
                        {
                            return false;
                        }
                        // certutil is fast; the wait is generous only so a user who
                        // steps away from the UAC prompt is not cut off.
                        if (!child.WaitForExit(180000))
                        {
                            return false;
                        }
                        return child.ExitCode == 0;
                    }
                }
                else
                {
                    // On Linux, do the hosts part via pkexec sh -c. Certificate trust
                    // is OS/distro-specific and not handled automatically here.
                    bool needHosts = hosts != null && hosts.Length > 0 && !HostsFile.AllPresent(hosts);
                    if (needHosts)
                    {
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
                            if (!child.WaitForExit(180000)) return false;
                            if (child.ExitCode != 0) return false;
                        }
                    }
                    return true;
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

        private static string Quote(string value)
        {
            return "\"" + value.Replace("\"", "\\\"") + "\"";
        }
    }
}
