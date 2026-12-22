using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Net;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;

namespace WayBack14
{
    /// <summary>
    /// Optionally announces a hosted WayBack server to a Brickline master server.
    /// 
    /// This mirrors the reporting protocol used by the Brickline launcher:
    /// POST {master}/server/report with Authorization: Bearer &lt;key&gt; and a JSON
    /// body describing the server. The key is a persistent random 64-hex string so
    /// the server keeps its listing identity across restarts.
    /// </summary>
    public class BricklineReporter
    {
        private readonly Config config;
        private readonly object sync = new object();
        private Timer timer;
        private bool active;
        private string publicId = "";
        private string lastError = "";
        private string mapName = "";
        private int port;
        private int maxPlayers = 12;

        public BricklineReporter(Config config)
        {
            this.config = config;
        }

        public string PublicId
        {
            get { lock (sync) { return publicId; } }
        }

        public string LastError
        {
            get { lock (sync) { return lastError; } }
        }

        public void Start(string mapName, int port, int maxPlayers)
        {
            Stop();
            lock (sync)
            {
                this.mapName = mapName == null ? "" : mapName;
                this.port = port;
                this.maxPlayers = maxPlayers > 0 ? maxPlayers : 12;
                this.lastError = "";
                this.active = true;
                EnsureKey();
            }
            timer = new Timer(Tick, null, 0, 30000);
        }

        public void Stop()
        {
            Timer t;
            lock (sync)
            {
                active = false;
                t = timer;
                timer = null;
            }
            if (t != null)
            {
                try { t.Dispose(); } catch { }
            }
        }

        private void Tick(object state)
        {
            try
            {
                ReportOnce();
                Log("ok" + (PublicId.Length > 0 ? " id=" + PublicId : ""));
            }
            catch (Exception ex)
            {
                lock (sync) { lastError = ex.Message; }
                Log("error: " + ex.Message);
            }
        }

        private void Log(string message)
        {
            try
            {
                string dir = config.Root == null ? "." : Path.Combine(config.Root, "data");
                if (!Directory.Exists(dir)) Directory.CreateDirectory(dir);
                string path = Path.Combine(dir, "brickline.log");
                File.AppendAllText(path, DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + " " + message + "\r\n");
            }
            catch { }
        }

        private void EnsureKey()
        {
            if (!string.IsNullOrEmpty(config.BricklineKey) && IsValidKey(config.BricklineKey))
            {
                return;
            }
            config.BricklineKey = GenerateKey();
            try { config.Save(); } catch { }
        }

        private static bool IsValidKey(string key)
        {
            if (key == null || key.Length != 64) return false;
            for (int i = 0; i < key.Length; i++)
            {
                char c = key[i];
                bool hex = (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') || (c >= 'A' && c <= 'F');
                if (!hex) return false;
            }
            return true;
        }

        private static string GenerateKey()
        {
            // 32 random bytes -> 64 hex chars (same shape as Brickline launcher).
            byte[] bytes = new byte[32];
            try
            {
                System.Security.Cryptography.RNGCryptoServiceProvider rng = new System.Security.Cryptography.RNGCryptoServiceProvider();
                rng.GetBytes(bytes);
            }
            catch
            {
                // Fallback (shouldn't happen).
                Random r = new Random(Environment.TickCount ^ Guid.NewGuid().GetHashCode());
                for (int i = 0; i < bytes.Length; i++) bytes[i] = (byte)r.Next(0, 256);
            }
            StringBuilder sb = new StringBuilder(64);
            for (int i = 0; i < bytes.Length; i++) sb.Append(bytes[i].ToString("x2"));
            return sb.ToString();
        }

        private void ReportOnce()
        {
            string master;
            string key;
            string name;
            string map;
            int reportPort;
            string publicHost;
            int max;
            string launcherCode;
            string clientName;
            lock (sync)
            {
                if (!active) return;
                master = (config.BricklineUrl ?? "").Trim().TrimEnd('/');
                key = config.BricklineKey ?? "";
                name = (config.BricklineName ?? "").Trim();
                map = mapName ?? "";
                publicHost = (config.BricklinePublicHost ?? "").Trim();
                reportPort = config.BricklinePublicPort > 0 ? config.BricklinePublicPort : port;
                max = maxPlayers;
                launcherCode = (config.BricklineLauncherCode ?? "").Trim();
                clientName = (config.BricklineClientName ?? "").Trim();
            }

            if (master.Length == 0) throw new InvalidOperationException("Brickline master URL is empty.");
            if (!IsValidKey(key)) throw new InvalidOperationException("Brickline reporting key is missing/invalid.");
            if (name.Length == 0) name = config.Username + "'s WayBack server";
            if (publicHost.Length == 0) publicHost = ServerController.LanAddress();

            // Population: best-effort from local launcher API status.
            int current = 0;
            try
            {
                ApiClient api = new ApiClient(config.WebPort);
                System.Collections.Generic.Dictionary<string, object> status = api.Call("status");
                System.Collections.Generic.List<PlaceInfo> games = ApiClient.ParsePlaces(status);
                for (int gi = 0; gi < games.Count; gi++)
                {
                    PlaceInfo g = games[gi];
                    // Match by port/name loosely.
                    if (g.Port == port) { current = g.Online; break; }
                }
            }
            catch { }

            if (launcherCode.Length == 0) launcherCode = "BRKL";
            if (clientName.Length == 0) clientName = "2014M";

            // Build JSON payload compatible with Brickline master /server/report.
            StringBuilder json = new StringBuilder();
            json.Append("{");
            json.Append("\"launcherCode\":" + JsonString(launcherCode) + ",");
            json.Append("\"nativeClient\":" + JsonString(clientName) + ",");
            json.Append("\"population\":{");
            json.Append("\"current\":" + current.ToString(CultureInfo.InvariantCulture) + ",");
            json.Append("\"maximum\":" + max.ToString(CultureInfo.InvariantCulture));
            json.Append("},");
            json.Append("\"roster\":[],");
            json.Append("\"name\":" + JsonString(name) + ",");
            json.Append("\"map\":" + JsonString(map) + ",");
            json.Append("\"port\":" + reportPort.ToString(CultureInfo.InvariantCulture) + ",");
            json.Append("\"publicHost\":" + JsonString(publicHost) + ",");
            json.Append("\"image\":\"\",");
            json.Append("\"launcherVersion\":" + JsonString(BuildInfo.Version) + ",");
            json.Append("\"integrationVersion\":\"wayback-1\"");
            json.Append("}");

            byte[] body = Encoding.UTF8.GetBytes(json.ToString());
            HttpWebRequest req = (HttpWebRequest)WebRequest.Create(master + "/server/report");
            req.Method = "POST";
            req.ContentType = "application/json";
            req.UserAgent = "WayBack/" + BuildInfo.Version;
            req.Timeout = 10000;
            req.ReadWriteTimeout = 10000;
            req.Proxy = null;
            req.Headers["Authorization"] = "Bearer " + key;
            req.ContentLength = body.Length;
            using (Stream s = req.GetRequestStream())
            {
                s.Write(body, 0, body.Length);
            }

            string responseText;
            int statusCode;
            try
            {
                using (HttpWebResponse resp = (HttpWebResponse)req.GetResponse())
                {
                    statusCode = (int)resp.StatusCode;
                    using (Stream rs = resp.GetResponseStream())
                    using (StreamReader sr = new StreamReader(rs, Encoding.UTF8))
                    {
                        responseText = sr.ReadToEnd();
                    }
                }
            }
            catch (WebException wex)
            {
                HttpWebResponse resp = wex.Response as HttpWebResponse;
                if (resp == null) throw;
                using (resp)
                {
                    statusCode = (int)resp.StatusCode;
                    using (Stream rs = resp.GetResponseStream())
                    using (StreamReader sr = new StreamReader(rs == null ? Stream.Null : rs, Encoding.UTF8))
                    {
                        responseText = sr.ReadToEnd();
                    }
                }
                if (statusCode < 200 || statusCode >= 300)
                {
                    throw new InvalidOperationException("HTTP " + statusCode + ": " + Truncate(responseText, 300));
                }
            }

            // Parse id from response.
            string id = "";
            try
            {
                JavaScriptSerializer ser = new JavaScriptSerializer();
                object obj = ser.DeserializeObject(responseText);
                System.Collections.Generic.Dictionary<string, object> dict = obj as System.Collections.Generic.Dictionary<string, object>;
                if (dict != null && dict.ContainsKey("id") && dict["id"] != null)
                {
                    id = Convert.ToString(dict["id"], CultureInfo.InvariantCulture);
                }
            }
            catch { }

            lock (sync)
            {
                if (id.Length > 0) publicId = id;
                lastError = "";
            }
        }

        private static string Truncate(string s, int max)
        {
            if (s == null) return "";
            if (s.Length <= max) return s;
            return s.Substring(0, max);
        }

        private static string JsonString(string value)
        {
            if (value == null) return "\"\"";
            StringBuilder sb = new StringBuilder();
            sb.Append('"');
            for (int i = 0; i < value.Length; i++)
            {
                char c = value[i];
                switch (c)
                {
                    case '\\': sb.Append("\\\\"); break;
                    case '"': sb.Append("\\\""); break;
                    case '\n': sb.Append("\\n"); break;
                    case '\r': sb.Append("\\r"); break;
                    case '\t': sb.Append("\\t"); break;
                    default:
                        if (c < 0x20) sb.Append("\\u" + ((int)c).ToString("x4"));
                        else sb.Append(c);
                        break;
                }
            }
            sb.Append('"');
            return sb.ToString();
        }
    }
}
