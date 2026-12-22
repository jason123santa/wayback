using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Net;
using System.Text;
using System.Web.Script.Serialization;

namespace WayBack14
{
    /// <summary>Thrown when the bundled site answers with an error.</summary>
    public class ApiException : Exception
    {
        public ApiException(string message) : base(message)
        {
        }
    }

    /// <summary>A place as the launcher sees it.</summary>
    public class PlaceInfo
    {
        public int PlaceId;
        public string Name = "";
        public string Path = "";
        public string Ip = "127.0.0.1";
        public int Port;
        public int Online;
    }

    /// <summary>Everything needed to start one game client.</summary>
    public class LaunchInfo
    {
        public string AuthenticationUrl = "";
        public string AuthenticationTicket = "";
        public string JoinScriptUrl = "";
        public int Port;
    }

    /// <summary>
    /// Talks to api/launcher.php over loopback. The proxy is disabled on
    /// purpose: a system-wide proxy would otherwise swallow 127.0.0.1.
    /// </summary>
    public class ApiClient
    {
        private readonly int port;

        public ApiClient(int port)
        {
            this.port = port;
        }

        public int Port
        {
            get { return port; }
        }

        public Dictionary<string, object> Call(string action)
        {
            return Call(action, new string[0], new string[0]);
        }

        public Dictionary<string, object> Call(string action, string[] names, string[] values)
        {
            return Request(action, names, values, 20000);
        }

        /// <summary>True when the bundled site is already listening and healthy.</summary>
        public static bool TryPing(int port, int timeoutMs)
        {
            try
            {
                new ApiClient(port).Request("ping", new string[0], new string[0], timeoutMs);
                return true;
            }
            catch
            {
                return false;
            }
        }

        private Dictionary<string, object> Request(string action, string[] names, string[] values, int timeoutMs)
        {
            StringBuilder url = new StringBuilder();
            url.Append("http://127.0.0.1:");
            url.Append(port.ToString(CultureInfo.InvariantCulture));
            url.Append("/api/launcher.php?action=");
            url.Append(Uri.EscapeDataString(action));

            if (names != null)
            {
                for (int i = 0; i < names.Length; i++)
                {
                    string value = (values != null && i < values.Length) ? values[i] : "";
                    if (value == null)
                    {
                        value = "";
                    }
                    url.Append('&');
                    url.Append(Uri.EscapeDataString(names[i]));
                    url.Append('=');
                    url.Append(Uri.EscapeDataString(value));
                }
            }

            HttpWebRequest request = (HttpWebRequest)WebRequest.Create(url.ToString());
            request.Proxy = null;
            request.KeepAlive = false;
            request.Timeout = timeoutMs;
            request.ReadWriteTimeout = timeoutMs;
            request.UserAgent = "WayBackLauncher/" + BuildInfo.Version;

            string body;
            int status;
            try
            {
                using (HttpWebResponse response = (HttpWebResponse)request.GetResponse())
                {
                    status = (int)response.StatusCode;
                    body = ReadBody(response);
                }
            }
            catch (WebException ex)
            {
                HttpWebResponse response = ex.Response as HttpWebResponse;
                if (response == null)
                {
                    throw new ApiException(
                        "The bundled web server is not answering on port " + port + ".\n\n" + ex.Message);
                }
                using (response)
                {
                    status = (int)response.StatusCode;
                    body = ReadBody(response);
                }
            }

            Dictionary<string, object> result = Parse(body);
            if (result == null)
            {
                throw new ApiException("The bundled web server returned an unreadable answer (HTTP " + status + ").");
            }

            object ok;
            if (result.TryGetValue("ok", out ok) && !ToBool(ok))
            {
                throw new ApiException(Str(result, "error", "The server rejected the request."));
            }
            return result;
        }

        private static string ReadBody(HttpWebResponse response)
        {
            using (Stream stream = response.GetResponseStream())
            {
                if (stream == null)
                {
                    return "";
                }
                using (StreamReader reader = new StreamReader(stream, Encoding.UTF8))
                {
                    return reader.ReadToEnd();
                }
            }
        }

        private static Dictionary<string, object> Parse(string json)
        {
            if (string.IsNullOrEmpty(json))
            {
                return null;
            }
            try
            {
                JavaScriptSerializer serializer = new JavaScriptSerializer();
                serializer.MaxJsonLength = 16 * 1024 * 1024;
                return serializer.DeserializeObject(json) as Dictionary<string, object>;
            }
            catch
            {
                return null;
            }
        }

        public static List<PlaceInfo> ParsePlaces(Dictionary<string, object> status)
        {
            List<PlaceInfo> list = new List<PlaceInfo>();
            object games;
            if (status == null || !status.TryGetValue("games", out games))
            {
                return list;
            }

            object[] array = games as object[];
            if (array == null)
            {
                return list;
            }

            foreach (object item in array)
            {
                Dictionary<string, object> row = item as Dictionary<string, object>;
                if (row == null)
                {
                    continue;
                }
                PlaceInfo place = new PlaceInfo();
                place.PlaceId = Int(row, "placeId", 0);
                place.Name = Str(row, "name", "");
                place.Path = Str(row, "path", "");
                place.Ip = Str(row, "ip", "127.0.0.1");
                place.Port = Int(row, "port", 0);
                place.Online = Int(row, "online", 0);
                list.Add(place);
            }
            return list;
        }

        public static string Str(Dictionary<string, object> map, string key)
        {
            return Str(map, key, "");
        }

        public static string Str(Dictionary<string, object> map, string key, string fallback)
        {
            object value;
            if (map == null || !map.TryGetValue(key, out value) || value == null)
            {
                return fallback;
            }
            return Convert.ToString(value, CultureInfo.InvariantCulture);
        }

        public static int Int(Dictionary<string, object> map, string key, int fallback)
        {
            object value;
            if (map == null || !map.TryGetValue(key, out value) || value == null)
            {
                return fallback;
            }
            try
            {
                return Convert.ToInt32(value, CultureInfo.InvariantCulture);
            }
            catch
            {
                return fallback;
            }
        }

        /// <summary>
        /// Reads an asset id that may be past signed 32-bit. The site sends
        /// ids as decimal strings for exactly this reason.
        /// </summary>
        public static long Long(Dictionary<string, object> map, string key, long fallback)
        {
            object value;
            if (map == null || !map.TryGetValue(key, out value) || value == null)
            {
                return fallback;
            }
            try
            {
                return Convert.ToInt64(value, CultureInfo.InvariantCulture);
            }
            catch
            {
                return fallback;
            }
        }

        public static bool Bool(Dictionary<string, object> map, string key, bool fallback)
        {
            object value;
            if (map == null || !map.TryGetValue(key, out value) || value == null)
            {
                return fallback;
            }
            return ToBool(value);
        }

        public static Dictionary<string, object> Obj(Dictionary<string, object> map, string key)
        {
            object value;
            if (map == null || !map.TryGetValue(key, out value))
            {
                return null;
            }
            return value as Dictionary<string, object>;
        }

        /// <summary>Reads a JSON array of numbers, skipping anything unreadable.</summary>
        public static List<int> Ints(Dictionary<string, object> map, string key)
        {
            List<int> list = new List<int>();
            object value;
            if (map == null || !map.TryGetValue(key, out value) || value == null)
            {
                return list;
            }

            object[] array = value as object[];
            if (array == null)
            {
                return list;
            }

            foreach (object item in array)
            {
                try
                {
                    list.Add(Convert.ToInt32(item, CultureInfo.InvariantCulture));
                }
                catch
                {
                }
            }
            return list;
        }

        /// <summary>Reads a JSON array of ids that may be past signed 32-bit.</summary>
        public static List<long> Longs(Dictionary<string, object> map, string key)
        {
            List<long> list = new List<long>();
            object value;
            if (map == null || !map.TryGetValue(key, out value) || value == null)
            {
                return list;
            }

            object[] array = value as object[];
            if (array == null)
            {
                return list;
            }

            foreach (object item in array)
            {
                try
                {
                    list.Add(Convert.ToInt64(item, CultureInfo.InvariantCulture));
                }
                catch
                {
                }
            }
            return list;
        }

        /// <summary>Reads a JSON array of strings (the saved avatar file names).</summary>
        public static List<string> Strings(Dictionary<string, object> map, string key)
        {
            List<string> list = new List<string>();
            object value;
            if (map == null || !map.TryGetValue(key, out value) || value == null)
            {
                return list;
            }

            object[] array = value as object[];
            if (array == null)
            {
                return list;
            }

            foreach (object item in array)
            {
                if (item == null)
                {
                    continue;
                }
                string text = Convert.ToString(item, CultureInfo.InvariantCulture);
                if (text != null && text.Length > 0)
                {
                    list.Add(text);
                }
            }
            return list;
        }

        private static bool ToBool(object value)
        {
            if (value is bool)
            {
                return (bool)value;
            }
            try
            {
                return Convert.ToInt32(value, CultureInfo.InvariantCulture) != 0;
            }
            catch
            {
                return false;
            }
        }
    }
}
