using System;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Text;
using System.Threading;

namespace WayBack14
{
    /// <summary>
    /// Owns the bundled Apache + PHP server: writes its configs from the
    /// templates, starts httpd with the PHP folder on PATH (the PHP DLLs need
    /// their OpenSSL/curl dependencies from that same folder) and stops it
    /// again on the way out.
    /// </summary>
    public class ServerController
    {
        private readonly Config config;
        private readonly string root;
        private readonly string dataDir;
        private readonly string apacheDir;
        private readonly string phpDir;
        private readonly string wwwDir;
        private readonly StringBuilder startupLog = new StringBuilder();

        private Process process;
        private string lastError = "";

        private static bool IsWindows
        {
            get
            {
                PlatformID p = Environment.OSVersion.Platform;
                return p != PlatformID.Unix && p != PlatformID.MacOSX && (int)p != 128;
            }
        }

        public ServerController(Config config)
        {
            this.config = config;
            root = config.Root;
            dataDir = Path.Combine(root, "data");
            apacheDir = Path.Combine(root, Path.Combine("server", "apache"));
            phpDir = Path.Combine(root, Path.Combine("server", "php"));
            wwwDir = Path.Combine(root, "www");
        }

        public string DataDir
        {
            get { return dataDir; }
        }

        public string HttpdConfPath
        {
            get { return Path.Combine(dataDir, "httpd.conf"); }
        }

        public string PhpIniPath
        {
            get { return Path.Combine(dataDir, "php.ini"); }
        }

        public string LastError
        {
            get { return lastError; }
        }

        public string HttpdExe
        {
            get { return Path.Combine(apacheDir, Path.Combine("bin", "httpd.exe")); }
        }

        public string OpenSslExe
        {
            get
            {
                if (IsWindows)
                {
                    return Path.Combine(apacheDir, Path.Combine("bin", "openssl.exe"));
                }
                return "openssl";
            }
        }

        public string PhpExe
        {
            get
            {
                if (IsWindows)
                {
                    return Path.Combine(phpDir, "php.exe");
                }
                // Prefer system PHP: the bundled static build's built-in server hangs
                // on large responses (big place files). Fall back to bundled.
                string[] names = new string[] { "php", "php8.5", "php8.4", "php8.3", "php8.2", "php8.1", "php8.0", "php7.4" };
                string path = Environment.GetEnvironmentVariable("PATH");
                char sep = Path.PathSeparator;
                if (path != null)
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
                                if (File.Exists(candidate)) return candidate;
                            }
                            catch { }
                        }
                    }
                }
                try
                {
                    string bundled = Path.Combine(root, Path.Combine("server", Path.Combine("php-linux", "php")));
                    if (File.Exists(bundled)) return bundled;
                }
                catch { }
                return "php";
            }
        }

        public bool IsRunning
        {
            get { return ApiClient.TryPing(config.WebPort, 1200); }
        }

        public void EnsureFolders()
        {
            string[] folders = new string[]
            {
                dataDir,
                Path.Combine(dataDir, "asset"),
                Path.Combine(dataDir, "asset-miss"),
                Path.Combine(dataDir, "sessions"),
                Path.Combine(dataDir, "tmp"),
                Path.Combine(dataDir, "ssl"),
                config.AvatarsFolderFullPath,
            };
            foreach (string folder in folders)
            {
                if (!Directory.Exists(folder))
                {
                    Directory.CreateDirectory(folder);
                }
            }
        }

        /// <summary>
        /// Rewrite data\httpd.conf and data\php.ini from the shipped templates.
        /// Called on every start so a moved folder or changed port just works.
        /// </summary>
        public void WriteConfigs()
        {
            EnsureFolders();

            if (IsWindows)
            {
                string templateDir = Path.Combine(root, "server");
                string httpdTemplate = Path.Combine(templateDir, "httpd.conf.template");
                string phpTemplate = Path.Combine(templateDir, "php.ini.template");

                if (!File.Exists(httpdTemplate) || !File.Exists(phpTemplate))
                {
                    throw new FileNotFoundException(
                        "The bundled server templates are missing from " + templateDir + ".");
                }
                if (!File.Exists(HttpdExe))
                {
                    throw new FileNotFoundException(
                        "The bundled web server is missing. Expected httpd.exe at " + HttpdExe + ".");
                }

                string httpd = File.ReadAllText(httpdTemplate);
                httpd = Fill(httpd, apacheDir, phpDir, dataDir, wwwDir, config.WebPort, BuildSslBlock());
                File.WriteAllText(HttpdConfPath, httpd, new UTF8Encoding(false));

                string php = File.ReadAllText(phpTemplate);
                php = Fill(php, apacheDir, phpDir, dataDir, wwwDir, config.WebPort, "");
                File.WriteAllText(PhpIniPath, php, new UTF8Encoding(false));
            }
            else
            {
                WriteLinuxRouter();
                WriteLinuxPhpIni();
            }
        }

        private string RouterPath
        {
            get { return Path.Combine(dataDir, "router.php"); }
        }

        private void WriteLinuxRouter()
        {
            // Router for PHP's built-in server that emulates the Apache rewrite rules
            // from server/httpd.conf.template. Case-insensitive path resolution is
            // needed because the bundle was authored for Windows.
            string router = @"<?php
// WayBack Linux router - generated/overwritten by the launcher.
// Emulates the rewrite rules from server/httpd.conf.template.

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($uri === false || $uri === null) { $uri = '/'; }
$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

$doc = realpath(__DIR__ . '/../www');
if ($doc === false) { $doc = realpath(__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'www'); }

function wb_resolve_path($doc, $uri) {
    $full = realpath($doc . $uri);
    if ($full && strpos($full, $doc) === 0 && is_file($full)) return $full;
    $parts = explode('/', trim($uri, '/'));
    $cur = $doc;
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..') return false;
        $exact = $cur . DIRECTORY_SEPARATOR . $part;
        if (file_exists($exact)) { $cur = $exact; continue; }
        $found = false;
        $entries = @scandir($cur);
        if ($entries === false) return false;
        $lower = strtolower($part);
        foreach ($entries as $e) {
            if (strtolower($e) === $lower) { $cur = $cur . DIRECTORY_SEPARATOR . $e; $found = true; break; }
        }
        if (!$found) return false;
    }
    $real = realpath($cur);
    if ($real && strpos($real, $doc) === 0 && is_file($real)) return $real;
    return false;
}

function wb_route_to($target, $doc) {
    $qpos = strpos($target, '?');
    $path = $qpos === false ? $target : substr($target, 0, $qpos);
    $qs = $qpos === false ? '' : substr($target, $qpos + 1);
    if ($qs !== '') {
        parse_str($qs, $extra);
        foreach ($extra as $k => $v) { if (!isset($_GET[$k])) $_GET[$k] = $v; $_REQUEST[$k] = isset($_REQUEST[$k]) ? $_REQUEST[$k] : $v; }
        $_SERVER['QUERY_STRING'] = $_SERVER['QUERY_STRING'] ? ($_SERVER['QUERY_STRING'] . '&' . $qs) : $qs;
    }
    $file = wb_resolve_path($doc, $path);
    if (!$file) {
        $file = $doc . $path;
        if (!is_file($file)) { http_response_code(404); echo 'Not Found'; return true; }
    }
    chdir(dirname($file));
    $_SERVER['SCRIPT_FILENAME'] = $file;
    $_SERVER['SCRIPT_NAME'] = $path;
    $_SERVER['PHP_SELF'] = $path;
    include $file;
    return true;
}

$full = wb_resolve_path($doc, $uri);
if ($full) {
    $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
    if ($ext !== 'php' && $ext !== 'ashx' && $ext !== 'aspx') {
        return false;
    }
    chdir(dirname($full));
    $_SERVER['SCRIPT_FILENAME'] = $full;
    $_SERVER['SCRIPT_NAME'] = $uri;
    include $full;
    return true;
}

$rules = array(
    '#^/Setting/QuietGet/([A-Za-z0-9_]+)/?$#' => '/Setting/QuietGet/$1/index.php',
    '#^/Mobile/(Login|Home|Games|Logout)/?$#i' => '/Mobile/$1.aspx',
    '#^/mobile/(.*)$#i' => '/Mobile/$1',
    '#^/games/list/?$#i' => '/games/list.php',
    '#^/mobileapi/check-app-version/?$#i' => '/mobileapi/check-app-version.php',
    '#^/mobileapi/logout/?$#i' => '/mobileapi/logout.php',
    '#^/mobileapi/login/?$#i' => '/mobileapi/login.php',
    '#^/mobileapi/userinfo/?$#i' => '/mobileapi/userinfo.php',
    '#^/mobileapi/signup/?$#i' => '/mobileapi/signup.php',
    '#^/IDE/thumbnails/([0-9]+)\.png$#' => '/IDE/thumbnail.php?id=$1',
    '#^/persistence/(getV2|set|increment|getSortedValues)/?$#i' => '/persistence/index.php',
    '#^/v1/settings/application/?$#i' => '/v1/settings/application.php',
    '#^/v1\.1/avatar-fetch/?$#i' => '/v1.1/avatar-fetch/index.php',
    '#^/asset-thumbnail/json/?$#i' => '/asset-thumbnail/json.php',
    '#^/asset-thumbnail/image/?$#i' => '/asset-thumbnail/image.php',
    '#^/marketplace/productinfo/?$#i' => '/marketplace/productinfo.php',
    '#^/Thumbs/([A-Za-z0-9_]+)\.ashx$#i' => '/Thumbs/thumb.php',
);

foreach ($rules as $pat => $target) {
    if (preg_match($pat, $uri, $m)) {
        $dest = $target;
        for ($i = 1; $i < count($m); $i++) { $dest = str_replace('$' . $i, $m[$i], $dest); }
        return wb_route_to($dest, $doc);
    }
}

$candidates = array($uri, $uri . '.php', $uri . '/index.php');
foreach ($candidates as $cand) {
    $file = wb_resolve_path($doc, $cand);
    if ($file) {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (in_array($ext, array('php','ashx','aspx'))) {
            chdir(dirname($file));
            $_SERVER['SCRIPT_FILENAME'] = $file;
            $_SERVER['SCRIPT_NAME'] = $cand;
            include $file;
            return true;
        }
        return false;
    }
}

http_response_code(404);
echo 'Not Found';
return true;
";
            File.WriteAllText(RouterPath, router, new UTF8Encoding(false));
        }

        private void WriteLinuxPhpIni()
        {
            // Minimal ini for the built-in server. We rely on system extensions.
            string ini = "; WayBack Linux php overrides - generated/overwritten by the launcher.\n"
                + "date.timezone = UTC\n"
                + "display_errors = Off\n"
                + "log_errors = On\n"
                + "error_log = \"" + Slashes(Path.Combine(dataDir, "php-error.log")) + "\"\n"
                + "expose_php = Off\n"
                + "short_open_tag = On\n"
                + "max_execution_time = 120\n"
                + "memory_limit = 256M\n"
                + "post_max_size = 64M\n"
                + "upload_max_filesize = 64M\n"
                + "session.save_path = \"" + Slashes(Path.Combine(dataDir, "sessions")) + "\"\n"
                + "sys_temp_dir = \"" + Slashes(Path.Combine(dataDir, "tmp")) + "\"\n";
            File.WriteAllText(PhpIniPath, ini, new UTF8Encoding(false));
        }

        /// <summary>
        /// The HTTPS listener for the 2014 client's DataStore service.
        ///
        /// The client always asks for https://&lt;host&gt;/persistence/, so the bundle
        /// has to answer on port 443 with a certificate it trusts. When that is
        /// not possible (another program owns 443, the certificate cannot be
        /// created) the block becomes a comment: the rest of the server keeps
        /// working and DataStores are simply unavailable.
        /// </summary>
        private string BuildSslBlock()
        {
            if (!IsWindows)
            {
                LogHttps("off: automatic HTTPS/DataStore listener is not configured on Linux (HTTP server still works)");
                return "# HTTPS disabled on Linux launcher build.";
            }
            if (IsPortOpen("127.0.0.1", 443, 300))
            {
                LogHttps("off: port 443 is already used by another program");
                return "# HTTPS disabled: port 443 is already used by another program.";
            }

            string openssl = OpenSslExe;
            if (!LocalHttps.EnsureCertificate(dataDir, config.Host, openssl))
            {
                LogHttps("off: " + LocalHttps.LastNote);
                return "# HTTPS disabled: " + OneLine(LocalHttps.LastNote);
            }

            bool trusted = LocalHttps.IsTrusted(LocalHttps.CertPath(dataDir));
            LogHttps("ready on 127.0.0.1:443 (" + LocalHttps.LastNote
                + (trusted ? "; trusted" : "; NOT trusted, DataStores will fail") + ")");

            StringBuilder text = new StringBuilder();
            text.AppendLine("# --- HTTPS for the 2014 client's DataStore service ------------------");
            text.AppendLine("# The client asks for https://<host>/persistence/... The bundled OpenSSL");
            text.AppendLine("# speaks TLS 1.0 only, which every Windows this client runs on supports;");
            text.AppendLine("# the launcher makes sure WinINet still allows TLS 1.0 while it runs.");
            text.AppendLine("Listen 127.0.0.1:443");
            text.AppendLine("SSLMutex default");
            text.AppendLine("SSLRandomSeed startup builtin");
            text.AppendLine("SSLSessionCache none");
            text.AppendLine("<VirtualHost _default_:443>");
            text.AppendLine("    SSLEngine on");
            text.AppendLine("    SSLCertificateFile \"" + Slashes(LocalHttps.CertPath(dataDir)) + "\"");
            text.AppendLine("    SSLCertificateKeyFile \"" + Slashes(LocalHttps.KeyPath(dataDir)) + "\"");
            text.AppendLine("    RewriteEngine On");
            text.AppendLine("    RewriteRule ^/persistence/(getV2|set|increment|getSortedValues)/?$"
                + " /persistence/index.php [L,NC,QSA]");
            text.AppendLine("    RewriteRule ^/v1/settings/application/?$"
                + " /v1/settings/application.php [L,NC,QSA]");
            // The 2019 client fetches these over HTTPS: the thumbnail URL it
            // builds is always https, and it resolves the avatar the same way.
            text.AppendLine("    RewriteRule ^/v1\\.1/avatar-fetch/?$"
                + " /v1.1/avatar-fetch/index.php [L,NC,QSA]");
            text.AppendLine("    RewriteRule ^/asset-thumbnail/json/?$"
                + " /asset-thumbnail/json.php [L,NC,QSA]");
            text.AppendLine("    RewriteRule ^/asset-thumbnail/image/?$"
                + " /asset-thumbnail/image.php [L,NC,QSA]");
            text.AppendLine("    RewriteRule ^/marketplace/productinfo/?$"
                + " /marketplace/productinfo.php [L,NC,QSA]");
            text.AppendLine("    RewriteRule ^/Thumbs/([A-Za-z0-9_]+)\\.ashx$"
                + " /Thumbs/thumb.php [L,NC,QSA]");
            text.AppendLine("</VirtualHost>");
            return text.ToString();
        }

        /// <summary>
        /// One line per start in data\https.log: whether HTTPS came up and what
        /// happened to WinINet's protocol list. The first place to look when a
        /// game reports that DataStores are unavailable.
        /// </summary>
        private void LogHttps(string line)
        {
            try
            {
                string path = Path.Combine(dataDir, "https.log");
                if (File.Exists(path) && new FileInfo(path).Length > 64 * 1024)
                {
                    File.Delete(path);
                }
                File.AppendAllText(path,
                    DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + "  " + line + "\r\n",
                    new UTF8Encoding(false));
            }
            catch
            {
            }
        }

        private static string OneLine(string text)
        {
            if (text == null)
            {
                return "";
            }
            return text.Replace("\r", " ").Replace("\n", " ").Trim();
        }

        private static string Fill(string text, string apache, string php, string data, string www, int port, string ssl)
        {
            text = text.Replace("{{SERVER}}", Slashes(apache));
            text = text.Replace("{{PHP}}", Slashes(php));
            text = text.Replace("{{DATA}}", Slashes(data));
            text = text.Replace("{{DOCROOT}}", Slashes(www));
            text = text.Replace("{{PORT}}", port.ToString(CultureInfo.InvariantCulture));
            text = text.Replace("{{SSL}}", ssl);
            return text;
        }

        private static string Slashes(string path)
        {
            return path.Replace('\\', '/');
        }

        /// <summary>
        /// Start the web server. Returns false when it was already running and
        /// has been adopted instead of started again.
        /// </summary>
        public bool Start()
        {
            lastError = "";

            if (ApiClient.TryPing(config.WebPort, 1200))
            {
                PrepareHttps();
                return false;
            }
            if (IsPortOpen(config.WebPort, 400))
            {
                throw new InvalidOperationException(
                    "Port " + config.WebPort + " is already used by another program.\n\n"
                    + "Stop it or set a different port in config.ini, then start the launcher again.");
            }

            WriteConfigs();

            ProcessStartInfo info;
            if (IsWindows)
            {
                info = new ProcessStartInfo(HttpdExe);
                info.Arguments = "-f \"" + HttpdConfPath + "\"";
                info.WorkingDirectory = apacheDir;
                info.UseShellExecute = false;
                info.CreateNoWindow = true;
                info.RedirectStandardOutput = true;
                info.RedirectStandardError = true;

                // Apache loads php5apache2_2.dll; that DLL and its own dependencies
                // (libeay32, ssleay32, libssh2, ...) live in the PHP folder, so it
                // has to be on PATH before httpd starts.
                string path = info.EnvironmentVariables["PATH"];
                info.EnvironmentVariables["PATH"] = phpDir + ";" + (path == null ? "" : path);
            }
            else
            {
                string php = PhpExe;
                // Listen on all interfaces so LAN/mobile clients can connect, matching
                // Apache's Listen behavior. Binding low ports may require root.
                string bind = "0.0.0.0:" + config.WebPort.ToString(CultureInfo.InvariantCulture);
                string extArgs = "";
                // System PHP on Void (and some distros) ships sqlite as shared modules
                // that may not be enabled by default.
                try
                {
                    string bundled = Path.Combine(root, Path.Combine("server", Path.Combine("php-linux", "php")));
                    bool isBundled = string.Equals(php, bundled, StringComparison.Ordinal);
                    if (!isBundled)
                    {
                        string[] modDirs = new string[] { "/usr/lib/php8.5/modules", "/usr/lib/php8.4/modules", "/usr/lib/php8.3/modules", "/usr/lib/php8.2/modules", "/usr/lib/php/modules" };
                        foreach (string md in modDirs)
                        {
                            string pdo = Path.Combine(md, "pdo_sqlite.so");
                            string sq = Path.Combine(md, "sqlite3.so");
                            if (File.Exists(pdo) && File.Exists(sq))
                            {
                                extArgs = " -d extension=" + Quote(PhpArg(pdo)) + " -d extension=" + Quote(PhpArg(sq));
                                break;
                            }
                        }
                    }
                }
                catch { }
                info = new ProcessStartInfo(php);
                info.Arguments = "-S " + bind + " -t " + Quote(PhpArg(wwwDir)) + " -c " + Quote(PhpArg(PhpIniPath)) + extArgs + " " + Quote(PhpArg(RouterPath));
                info.WorkingDirectory = wwwDir;
                info.UseShellExecute = false;
                info.CreateNoWindow = true;
                info.RedirectStandardOutput = true;
                info.RedirectStandardError = true;
            }

            info.EnvironmentVariables["WB14_ROOT"] = root;

            startupLog.Length = 0;
            process = new Process();
            process.StartInfo = info;
            process.OutputDataReceived += new DataReceivedEventHandler(OnServerOutput);
            process.ErrorDataReceived += new DataReceivedEventHandler(OnServerOutput);
            try
            {
                process.Start();
            }
            catch (Exception ex)
            {
                throw new InvalidOperationException(
                    "Could not start the web server" + (IsWindows ? " (httpd.exe)" : " (php). Is PHP installed?") + ".\n\n" + ex.Message);
            }
            process.BeginOutputReadLine();
            process.BeginErrorReadLine();

            DateTime deadline = DateTime.UtcNow.AddSeconds(25);
            while (DateTime.UtcNow < deadline)
            {
                if (ApiClient.TryPing(config.WebPort, 500))
                {
                    PrepareHttps();
                    return true;
                }
                if (process.HasExited)
                {
                    break;
                }
                Thread.Sleep(200);
            }

            string detail = startupLog.ToString().Trim();
            if (detail.Length == 0)
            {
                detail = TailOfFile(Path.Combine(dataDir, IsWindows ? "apache-error.log" : "php-error.log"), 2000);
            }
            lastError = detail;

            Stop();

            string hint = "";
            if (!IsWindows && detail.ToLower().IndexOf("permission denied") >= 0 && config.WebPort < 1024)
            {
                hint = "\n\nOn Linux, ports below 1024 need elevated permission. Either run the launcher as root (sudo mono WayBack.exe), "
                    + "or give PHP the capability once:\n  sudo setcap 'cap_net_bind_service=+ep' $(readlink -f $(which php))\n"
                    + "Then start the launcher again. (Port 80 is required because the 2014 client connects to http://" + config.Host + " on port 80.)";
            }
            throw new InvalidOperationException(
                "The bundled web server did not start."
                + (detail.Length == 0 ? "" : "\n\n" + detail)
                + hint);
        }

        private static string Quote(string value)
        {
            if (value == null) return "\"\"";
            return "\"" + value.Replace("\"", "\\\"") + "\"";
        }

        private static string PhpArg(string value)
        {
            return value == null ? "" : value;
        }

        /// <summary>
        /// Make sure WinINet will still negotiate TLS 1.0 with the bundled
        /// Apache while the launcher runs. Restored by Stop().
        /// </summary>
        private void PrepareHttps()
        {
            LocalHttps.EnableLegacyTls(dataDir);
            LogHttps("WinINet: " + LocalHttps.LastNote);
        }

        private void OnServerOutput(object sender, DataReceivedEventArgs e)
        {
            if (e.Data == null)
            {
                return;
            }
            string line = e.Data;
            // PHP built-in server emits an Accepted/Closing pair per request; ignore
            // that noise so real errors (fatal/stack traces) remain visible.
            if (line.IndexOf(" Accepted") >= 0 || line.IndexOf(" Closing") >= 0)
            {
                return;
            }
            lock (startupLog)
            {
                startupLog.AppendLine(line);
                if (startupLog.Length > 6000)
                {
                    startupLog.Remove(0, startupLog.Length - 6000);
                }
            }
        }

        public void Stop()
        {
            // Put WinINet's protocol list back before the server goes away.
            LocalHttps.RestoreLegacyTls(dataDir);

            int pid = 0;
            string pidFile = Path.Combine(dataDir, "httpd.pid");
            if (File.Exists(pidFile))
            {
                try
                {
                    string text = File.ReadAllText(pidFile).Trim();
                    int.TryParse(text, NumberStyles.Integer, CultureInfo.InvariantCulture, out pid);
                }
                catch
                {
                    pid = 0;
                }
            }

            if (process != null)
            {
                try
                {
                    if (!process.HasExited)
                    {
                        if (pid <= 0)
                        {
                            pid = process.Id;
                        }
                    }
                }
                catch
                {
                }
            }

            if (pid > 0)
            {
                KillTree(pid);
            }

            if (process != null)
            {
                try
                {
                    if (!process.HasExited)
                    {
                        process.Kill();
                        process.WaitForExit(3000);
                    }
                }
                catch
                {
                }
                try
                {
                    process.Dispose();
                }
                catch
                {
                }
                process = null;
            }

            try
            {
                if (File.Exists(pidFile))
                {
                    File.Delete(pidFile);
                }
            }
            catch
            {
            }

            DateTime deadline = DateTime.UtcNow.AddSeconds(5);
            while (DateTime.UtcNow < deadline && IsPortOpen(config.WebPort, 250))
            {
                Thread.Sleep(150);
            }
        }

        private static void KillTree(int pid)
        {
            try
            {
                if (IsWindows)
                {
                    ProcessStartInfo info = new ProcessStartInfo("taskkill",
                        "/T /F /PID " + pid.ToString(CultureInfo.InvariantCulture));
                    info.UseShellExecute = false;
                    info.CreateNoWindow = true;
                    info.RedirectStandardOutput = true;
                    info.RedirectStandardError = true;
                    using (Process killer = Process.Start(info))
                    {
                        killer.WaitForExit(8000);
                    }
                }
                else
                {
                    // Kill the process group if possible, then the pid itself.
                    try
                    {
                        ProcessStartInfo info = new ProcessStartInfo("kill", "-TERM " + pid.ToString(CultureInfo.InvariantCulture));
                        info.UseShellExecute = false;
                        info.CreateNoWindow = true;
                        using (Process k = Process.Start(info)) { if (k != null) k.WaitForExit(2000); }
                    }
                    catch { }
                    try
                    {
                        ProcessStartInfo info = new ProcessStartInfo("kill", "-KILL " + pid.ToString(CultureInfo.InvariantCulture));
                        info.UseShellExecute = false;
                        info.CreateNoWindow = true;
                        using (Process k = Process.Start(info)) { if (k != null) k.WaitForExit(2000); }
                    }
                    catch { }
                }
            }
            catch
            {
            }
        }

        /// <summary>
        /// Best guess at the address another device on the LAN should use.
        /// The site can only report the address the caller used, and the
        /// launcher always calls it over loopback, so look locally instead.
        /// </summary>
        /// <summary>
        /// The address a phone on the same Wi-Fi should use.
        ///
        /// A machine can have several private addresses (VPN, virtual adapters),
        /// and the first one Windows lists is not necessarily the one the phone
        /// can reach. Home routers hand out 192.168.x, while VPN clients like
        /// 10.x, so prefer the router-style address. config.ini [general]
        /// lan_ip overrides this when the guess is wrong.
        /// </summary>
        public static string LanAddress()
        {
            try
            {
                IPAddress[] addresses = Dns.GetHostAddresses(Dns.GetHostName());
                string best = "";
                int bestRank = 0;
                foreach (IPAddress address in addresses)
                {
                    if (address.AddressFamily != AddressFamily.InterNetwork || IPAddress.IsLoopback(address))
                    {
                        continue;
                    }
                    byte[] bytes = address.GetAddressBytes();
                    if (bytes[0] == 169 && bytes[1] == 254)
                    {
                        continue;
                    }
                    int rank = 1;
                    if (bytes[0] == 192 && bytes[1] == 168)
                    {
                        rank = 4;
                    }
                    else if (bytes[0] == 172 && bytes[1] >= 16 && bytes[1] <= 31)
                    {
                        rank = 3;
                    }
                    else if (bytes[0] == 10)
                    {
                        rank = 2;
                    }
                    if (rank > bestRank)
                    {
                        bestRank = rank;
                        best = address.ToString();
                    }
                }
                if (best.Length > 0)
                {
                    return best;
                }
            }
            catch
            {
            }
            return "127.0.0.1";
        }

        public static bool IsPortOpen(int port, int timeoutMs)
        {
            return IsPortOpen("127.0.0.1", port, timeoutMs);
        }

        /// <summary>True when something accepts a TCP connection at host:port.</summary>
        public static bool IsPortOpen(string host, int port, int timeoutMs)
        {
            if (host == null || host.Length == 0)
            {
                host = "127.0.0.1";
            }

            TcpClient client = new TcpClient();
            try
            {
                IAsyncResult result = client.BeginConnect(host, port, null, null);
                if (!result.AsyncWaitHandle.WaitOne(timeoutMs, false))
                {
                    return false;
                }
                client.EndConnect(result);
                return true;
            }
            catch
            {
                return false;
            }
            finally
            {
                try
                {
                    client.Close();
                }
                catch
                {
                }
            }
        }

        private static string TailOfFile(string path, int chars)
        {
            try
            {
                if (!File.Exists(path))
                {
                    return "";
                }
                string text = File.ReadAllText(path);
                if (text.Length <= chars)
                {
                    return text;
                }
                return text.Substring(text.Length - chars);
            }
            catch
            {
                return "";
            }
        }
    }
}
