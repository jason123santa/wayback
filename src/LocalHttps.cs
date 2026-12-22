using System;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using Microsoft.Win32;

namespace WayBack14
{
    /// <summary>
    /// HTTPS for the 2014 client's DataStore service.
    ///
    /// The client always talks to https://&lt;host&gt;/persistence/, so the bundle
    /// needs a TLS listener on port 443 with a certificate the client trusts.
    /// The bundled Apache is built against OpenSSL 0.9.8, which speaks TLS 1.0
    /// only - and TLS 1.0 is exactly what every Windows the 2014 client runs on
    /// understands, XP included. Modern Windows still supports it, but recent
    /// versions switch it off for WinINet by default (SecureProtocols = 0x800,
    /// "TLS 1.2 only"), so the launcher adds the TLS 1.0 bit while it runs and
    /// puts the old value back on the way out.
    ///
    /// The certificate is self-signed and generated once with the bundled
    /// openssl.exe. It is a plain server certificate (CA:FALSE), not a root
    /// that could sign anything else, and it is added to the machine's Root
    /// store by the launcher's elevated helper - the UAC prompt is the one
    /// confirmation the user sees. The per-user store would work too, but
    /// Windows shows an extra "Security Warning" dialog for it that cannot be
    /// suppressed.
    /// </summary>
    public static class LocalHttps
    {
        /// <summary>WinINet's TLS 1.0 bit in HKCU\...\Internet Settings.</summary>
        private const int Tls10Bit = 0x80;

        private const string InetSettingsKey =
            @"Software\Microsoft\Windows\CurrentVersion\Internet Settings";

        private static string lastNote = "";

        private static bool IsWindows
        {
            get
            {
                PlatformID p = Environment.OSVersion.Platform;
                return p != PlatformID.Unix && p != PlatformID.MacOSX && (int)p != 128;
            }
        }

        /// <summary>Human readable result of the last call, for the log.</summary>
        public static string LastNote
        {
            get { return lastNote; }
        }

        public static string CertPath(string dataDir)
        {
            return Path.Combine(Path.Combine(dataDir, "ssl"), "wayback.crt");
        }

        public static string KeyPath(string dataDir)
        {
            return Path.Combine(Path.Combine(dataDir, "ssl"), "wayback.key");
        }

        public static string SslDir(string dataDir)
        {
            return Path.Combine(dataDir, "ssl");
        }

        /// <summary>
        /// Make sure data\ssl holds a certificate for this host. Generating it
        /// needs no elevation; trusting it does, and that is done separately
        /// through the launcher's setup helper. Returns false and sets
        /// LastNote when the certificate cannot be created; the launcher then
        /// simply runs without DataStores.
        /// </summary>
        public static bool EnsureCertificate(string dataDir, string host, string opensslExe)
        {
            lastNote = "";
            string dir = SslDir(dataDir);
            string cert = CertPath(dataDir);
            string key = KeyPath(dataDir);
            string hostFile = Path.Combine(dir, "host.txt");

            try
            {
                if (!Directory.Exists(dir))
                {
                    Directory.CreateDirectory(dir);
                }
            }
            catch (Exception ex)
            {
                lastNote = "Could not create " + dir + ": " + ex.Message;
                return false;
            }

            string wanted = (host == null ? "" : host.Trim().ToLowerInvariant());
            if (wanted.Length == 0)
            {
                wanted = "wayback.ll";
            }

            bool have = File.Exists(cert) && File.Exists(key);
            if (have)
            {
                try
                {
                    string previous = File.ReadAllText(hostFile).Trim().ToLowerInvariant();
                    if (previous != wanted)
                    {
                        have = false;
                    }
                }
                catch
                {
                    have = false;
                }
            }

            if (!have)
            {
                if (!File.Exists(opensslExe))
                {
                    lastNote = "The bundled openssl.exe is missing: " + opensslExe;
                    return false;
                }

                string cnf = Path.Combine(dir, "openssl.cnf");
                try
                {
                    File.WriteAllText(cnf, BuildOpenSslConfig(wanted), new UTF8Encoding(false));
                }
                catch (Exception ex)
                {
                    lastNote = "Could not write " + cnf + ": " + ex.Message;
                    return false;
                }

                // -nodes keeps the key unencrypted: Apache has to read it
                // unattended, and it never leaves data\ssl.
                string output;
                int code = Run(opensslExe,
                    "req -x509 -newkey rsa:2048 -sha256 -days 3650 -nodes"
                    + " -keyout wayback.key -out wayback.crt -config openssl.cnf",
                    dir, out output);

                if (code != 0 || !File.Exists(cert) || !File.Exists(key))
                {
                    lastNote = "openssl could not create the certificate: " + Summarize(output);
                    return false;
                }

                try
                {
                    File.WriteAllText(hostFile, wanted, new UTF8Encoding(false));
                }
                catch
                {
                }
            }

            try
            {
                X509Certificate2 certificate = new X509Certificate2(cert);
                lastNote = "certificate " + certificate.Thumbprint;
            }
            catch (Exception ex)
            {
                lastNote = "certificate " + cert + " (" + ex.Message + ")";
            }
            return true;
        }

        /// <summary>
        /// True when Windows already trusts this certificate, for the current
        /// user or for the whole machine. Read-only: no prompt, no changes.
        /// </summary>
        public static bool IsTrusted(string certPath)
        {
            string thumbprint = Thumbprint(certPath);
            if (thumbprint.Length == 0)
            {
                return false;
            }
            return InStore(thumbprint, StoreLocation.CurrentUser)
                || InStore(thumbprint, StoreLocation.LocalMachine);
        }

        /// <summary>The SHA-1 thumbprint Windows uses to identify the certificate.</summary>
        public static string Thumbprint(string certPath)
        {
            try
            {
                return new X509Certificate2(certPath).Thumbprint;
            }
            catch
            {
                return "";
            }
        }

        private static bool InStore(string thumbprint, StoreLocation location)
        {
            try
            {
                X509Store store = new X509Store(StoreName.Root, location);
                store.Open(OpenFlags.ReadOnly | OpenFlags.OpenExistingOnly);
                try
                {
                    foreach (X509Certificate2 existing in store.Certificates)
                    {
                        if (string.Equals(existing.Thumbprint, thumbprint,
                                          StringComparison.OrdinalIgnoreCase))
                        {
                            return true;
                        }
                    }
                }
                finally
                {
                    store.Close();
                }
            }
            catch
            {
                // A store that cannot be opened simply has no matching entry.
            }
            return false;
        }

        /// <summary>
        /// Install the certificate into the machine's Root store. Only called
        /// from the elevated helper: certutil adds it silently there, while
        /// X509Store.Add (or certutil without elevation) opens a "Security
        /// Warning" dialog that the launcher cannot answer.
        /// </summary>
        public static bool TrustMachine(string certPath, out string note)
        {
            note = "";
            if (!IsWindows)
            {
                note = "automatic certificate trust is only supported on Windows; DataStore HTTPS is optional";
                return false;
            }
            if (!File.Exists(certPath))
            {
                note = "certificate not found: " + certPath;
                return false;
            }

            string thumbprint = Thumbprint(certPath);
            if (thumbprint.Length == 0)
            {
                note = "could not read " + certPath;
                return false;
            }

            if (InStore(thumbprint, StoreLocation.LocalMachine))
            {
                note = "already trusted (" + thumbprint + ")";
                return true;
            }

            string certutil = Path.Combine(Environment.SystemDirectory, "certutil.exe");
            if (!File.Exists(certutil))
            {
                note = "certutil.exe was not found";
                return false;
            }

            string output;
            int code = Run(certutil, "-addstore -f Root \"" + certPath + "\"", null, out output);
            if (code != 0)
            {
                note = "certutil failed (" + code + "): " + Summarize(output);
                return false;
            }

            if (!InStore(thumbprint, StoreLocation.LocalMachine))
            {
                note = "certutil reported success but the certificate is not in the root store";
                return false;
            }

            note = "trusted for this machine (" + thumbprint + ")";
            return true;
        }

        /// <summary>
        /// Add TLS 1.0 to WinINet's enabled protocols, remembering the previous
        /// value so RestoreLegacyTls can put it back. On Windows versions that
        /// already allow TLS 1.0 (XP through 8.1, and any machine where the
        /// user left the default alone) this does nothing.
        /// </summary>
        public static void EnableLegacyTls(string dataDir)
        {
            if (!IsWindows)
            {
                lastNote = "TLS/WinINet adjustment not needed on this platform";
                return;
            }
            string marker = Path.Combine(SslDir(dataDir), "wininet-protocols.txt");
            try
            {
                using (RegistryKey key = Registry.CurrentUser.OpenSubKey(InetSettingsKey, true))
                {
                    if (key == null)
                    {
                        lastNote = "WinINet settings are not available; leaving protocols alone";
                        return;
                    }

                    object raw = key.GetValue("SecureProtocols");
                    if (raw == null)
                    {
                        // No override: WinINet uses the system default, which
                        // still includes TLS 1.0 on every Windows that can run
                        // this client.
                        lastNote = "WinINet uses its default protocols";
                        return;
                    }

                    int value = Convert.ToInt32(raw, CultureInfo.InvariantCulture);
                    if ((value & Tls10Bit) != 0)
                    {
                        lastNote = "WinINet already allows TLS 1.0";
                        return;
                    }

                    if (!File.Exists(marker))
                    {
                        Directory.CreateDirectory(SslDir(dataDir));
                        File.WriteAllText(marker,
                            value.ToString(CultureInfo.InvariantCulture), new UTF8Encoding(false));
                    }

                    key.SetValue("SecureProtocols", value | Tls10Bit, RegistryValueKind.DWord);
                    lastNote = "Enabled TLS 1.0 for WinINet (was 0x"
                        + value.ToString("X", CultureInfo.InvariantCulture) + ")";
                }
            }
            catch (Exception ex)
            {
                lastNote = "Could not enable TLS 1.0 for WinINet: " + ex.Message;
            }
        }

        /// <summary>Put the WinINet protocol value back after EnableLegacyTls.</summary>
        public static void RestoreLegacyTls(string dataDir)
        {
            if (!IsWindows)
            {
                return;
            }
            string marker = Path.Combine(SslDir(dataDir), "wininet-protocols.txt");
            try
            {
                if (!File.Exists(marker))
                {
                    return;
                }

                string text = File.ReadAllText(marker).Trim();
                int value;
                if (int.TryParse(text, NumberStyles.Integer, CultureInfo.InvariantCulture, out value))
                {
                    using (RegistryKey key = Registry.CurrentUser.OpenSubKey(InetSettingsKey, true))
                    {
                        if (key != null)
                        {
                            key.SetValue("SecureProtocols", value, RegistryValueKind.DWord);
                        }
                    }
                }
                File.Delete(marker);
            }
            catch
            {
                // Leaving the marker behind is harmless: the next start reads
                // it and restores the original value then.
            }
        }

        /// <summary>
        /// openssl configuration for a self-signed server certificate covering
        /// every name the clients ask for.
        /// </summary>
        private static string BuildOpenSslConfig(string host)
        {
            string[] names = new string[]
            {
                host,
                "www." + host,
                "api." + host,
                "clientsettings.api." + host,
                "assetgame.api." + host,
                "logging.service." + host,
                "wiki." + host,
                // The 2019 client's URL trust check accepts any *.roblox.com
                // name and rejects wayback.ll, so its BaseUrl is
                // www.<host>.roblox.com and it derives the settings host from
                // that. The wildcard covers clientsettingscdn.<host>.roblox.com
                // and anything else the client builds from the same base.
                host + ".roblox.com",
                "www." + host + ".roblox.com",
                "*." + host + ".roblox.com"
            };

            StringBuilder text = new StringBuilder();
            text.Append("[req]\n");
            text.Append("distinguished_name = dn\n");
            text.Append("x509_extensions = v3\n");
            text.Append("prompt = no\n");
            text.Append("[dn]\n");
            text.Append("CN = ").Append(host).Append("\n");
            text.Append("O = WayBack Local\n");
            text.Append("[v3]\n");
            text.Append("basicConstraints = critical,CA:FALSE\n");
            text.Append("keyUsage = critical,digitalSignature,keyEncipherment\n");
            text.Append("extendedKeyUsage = serverAuth\n");
            text.Append("subjectAltName = @alt\n");
            text.Append("[alt]\n");
            for (int i = 0; i < names.Length; i++)
            {
                text.Append("DNS.").Append((i + 1).ToString(CultureInfo.InvariantCulture))
                    .Append(" = ").Append(names[i]).Append("\n");
            }
            return text.ToString();
        }

        private static int Run(string exe, string arguments, string workDir, out string output)
        {
            output = "";
            try
            {
                ProcessStartInfo info = new ProcessStartInfo(exe, arguments);
                info.WorkingDirectory = workDir;
                info.UseShellExecute = false;
                info.CreateNoWindow = true;
                info.RedirectStandardOutput = true;
                info.RedirectStandardError = true;

                using (Process process = Process.Start(info))
                {
                    string stdout = process.StandardOutput.ReadToEnd();
                    string stderr = process.StandardError.ReadToEnd();
                    if (!process.WaitForExit(60000))
                    {
                        try
                        {
                            process.Kill();
                        }
                        catch
                        {
                        }
                        output = "openssl timed out";
                        return -1;
                    }
                    output = (stdout + " " + stderr).Trim();
                    return process.ExitCode;
                }
            }
            catch (Exception ex)
            {
                output = ex.Message;
                return -1;
            }
        }

        /// <summary>openssl prints progress chatter; keep only what matters.</summary>
        private static string Summarize(string output)
        {
            string text = (output == null ? "" : output).Replace("\r", " ").Replace("\n", " ");
            while (text.IndexOf("  ", StringComparison.Ordinal) >= 0)
            {
                text = text.Replace("  ", " ");
            }
            text = text.Trim();
            if (text.Length > 400)
            {
                text = text.Substring(0, 400);
            }
            return text.Length == 0 ? "(no output)" : text;
        }
    }
}
