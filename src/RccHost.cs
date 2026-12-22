using System;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Text;
using System.Threading;

namespace WayBack14
{
    /// <summary>
    /// Starts a 2016L RCCService host: launch RCCService.exe with a SOAP port,
    /// wait for it to listen, then submit the WayBack host Lua script with an
    /// OpenJob SOAP call. The caller owns the returned Process and must stop
    /// it when the launcher exits.
    /// </summary>
    public class RccHost
    {
        // The patched 2016L RCC binaries expect their domain as wayback.ll, so
        // their SOAP service namespace is http://wayback.ll/.
        private const string SoapNamespace = "http://wayback.ll/";

        private readonly string rccExe;
        private readonly string scriptUrl;
        private readonly int gamePort;
        private int soapPort;
        private string jobId;

        public RccHost(string rccExe, string scriptUrl, int gamePort)
        {
            this.rccExe = rccExe;
            this.scriptUrl = scriptUrl;
            this.gamePort = gamePort;
        }

        public int SoapPort
        {
            get { return soapPort; }
        }

        public string JobId
        {
            get { return jobId; }
        }

        public Process Start()
        {
            if (!File.Exists(rccExe))
            {
                throw new Exception("RCCService.exe was not found:\n" + rccExe);
            }

            string script = DownloadString(scriptUrl);
            if (script == null || script.Trim().Length == 0)
            {
                throw new Exception("The server returned an empty host script.");
            }

            soapPort = FindFreePort();
            jobId = Guid.NewGuid().ToString();

            ProcessStartInfo info = new ProcessStartInfo(rccExe);
            info.WorkingDirectory = Path.GetDirectoryName(rccExe);
            info.Arguments = "-console -port " + soapPort.ToString(CultureInfo.InvariantCulture);
            info.UseShellExecute = false;
            // Keep the RCC console window visible while the map is hosted so
            // the host can see that the service is alive and read its log.
            info.CreateNoWindow = false;
            info.WindowStyle = ProcessWindowStyle.Normal;
            Process process = Process.Start(info);
            if (process == null)
            {
                throw new Exception("RCCService.exe did not start.");
            }

            try
            {
                WaitForPort(process, soapPort, 30000);
                // RCC opens the SOAP listener very early, before its web
                // service finishes initializing. An OpenJob sent in that
                // window is accepted by TCP but never answered, which made
                // HttpWebRequest wait until its 60s timeout. Give the service
                // time to finish startup before submitting the job.
                Thread.Sleep(10000);
                OpenJob(process, script);
                return process;
            }
            catch
            {
                try
                {
                    if (!process.HasExited)
                    {
                        process.Kill();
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
                throw;
            }
        }

        private static int FindFreePort()
        {
            TcpListener listener = new TcpListener(IPAddress.Loopback, 0);
            listener.Start();
            int port = ((IPEndPoint)listener.LocalEndpoint).Port;
            listener.Stop();
            return port;
        }

        private static void WaitForPort(Process process, int port, int timeoutMs)
        {
            DateTime deadline = DateTime.UtcNow.AddMilliseconds(timeoutMs);
            while (DateTime.UtcNow < deadline)
            {
                if (process.HasExited)
                {
                    throw new Exception("RCCService.exe exited before its SOAP port opened.");
                }
                try
                {
                    using (TcpClient client = new TcpClient())
                    {
                        IAsyncResult result = client.BeginConnect(IPAddress.Loopback, port, null, null);
                        if (result.AsyncWaitHandle.WaitOne(250))
                        {
                            client.EndConnect(result);
                            return;
                        }
                    }
                }
                catch
                {
                }
                Thread.Sleep(200);
            }
            throw new Exception("Timed out waiting for RCCService.exe to open its SOAP port.");
        }

        private static string DownloadString(string url)
        {
            HttpWebRequest request = (HttpWebRequest)WebRequest.Create(url);
            request.Proxy = null;
            request.KeepAlive = false;
            request.Timeout = 15000;
            request.ReadWriteTimeout = 15000;
            using (HttpWebResponse response = (HttpWebResponse)request.GetResponse())
            using (Stream stream = response.GetResponseStream())
            using (StreamReader reader = new StreamReader(stream, Encoding.UTF8))
            {
                return reader.ReadToEnd();
            }
        }

        private void OpenJob(Process process, string script)
        {
            string body = "<?xml version=\"1.0\"?>"
                + "<s:Envelope xmlns:s=\"http://schemas.xmlsoap.org/soap/envelope/\">"
                + "<s:Body><OpenJob xmlns=\"" + SoapNamespace + "\">"
                + "<job><id>" + Escape(jobId) + "</id>"
                + "<expirationInSeconds>86400</expirationInSeconds>"
                + "<category>1</category><cores>2</cores></job>"
                + "<script><name>WayBack</name><script>" + Escape(script) + "</script></script>"
                + "</OpenJob></s:Body></s:Envelope>";

            byte[] bodyBytes = Encoding.UTF8.GetBytes(body);
            string soapAction = "\"" + SoapNamespace + "OpenJob\"";
            string headers = "POST / HTTP/1.1\r\n"
                + "Host: 127.0.0.1:" + soapPort.ToString(CultureInfo.InvariantCulture) + "\r\n"
                + "Content-Type: text/xml; charset=utf-8\r\n"
                + "SOAPAction: " + soapAction + "\r\n"
                + "Content-Length: " + bodyBytes.Length.ToString(CultureInfo.InvariantCulture) + "\r\n"
                + "Connection: close\r\n"
                + "\r\n";
            byte[] headerBytes = Encoding.ASCII.GetBytes(headers);

            Exception last = null;
            bool sent = false;
            for (int attempt = 0; attempt < 3 && !sent; attempt++)
            {
                try
                {
                    // Talk to gSOAP over a raw socket. HttpWebRequest sends
                    // "Expect: 100-continue" on POST by default; RCC accepts
                    // the TCP connection but does not answer that expectation
                    // under Wine, so GetResponse waited until the full timeout.
                    using (TcpClient client = new TcpClient())
                    {
                        client.NoDelay = true;
                        client.SendTimeout = 60000;
                        client.Connect(IPAddress.Loopback, soapPort);
                        using (NetworkStream stream = client.GetStream())
                        {
                            stream.Write(headerBytes, 0, headerBytes.Length);
                            stream.Write(bodyBytes, 0, bodyBytes.Length);
                            stream.Flush();
                        }
                    }
                    sent = true;
                }
                catch (Exception ex)
                {
                    last = ex;
                    if (attempt == 2)
                    {
                        throw new Exception("Could not start the RCC game host: " + Shorten(ex.Message));
                    }
                    Thread.Sleep(500);
                }
            }
            if (!sent)
            {
                throw new Exception("Could not send the RCC host job: "
                    + (last != null ? Shorten(last.Message) : "unknown error"));
            }

            // The host script keeps running forever, so gSOAP may not finish
            // the OpenJob response for as long as the RCC lives. Don't wait
            // for that reply: wait for the game port the script opens after
            // loading the place. RCC builds that only expose TCP are accepted
            // as well.
            WaitForGamePort(process, gamePort, 30000);
        }

        private static void WaitForGamePort(Process process, int port, int timeoutMs)
        {
            DateTime deadline = DateTime.UtcNow.AddMilliseconds(timeoutMs);
            while (DateTime.UtcNow < deadline)
            {
                if (process.HasExited)
                {
                    throw new Exception("RCCService.exe exited before opening game port "
                        + port.ToString(CultureInfo.InvariantCulture) + ".");
                }
                if (IsListening(port))
                {
                    return;
                }
                Thread.Sleep(200);
            }
            throw new Exception("RCCService.exe did not open game port "
                + port.ToString(CultureInfo.InvariantCulture) + " within "
                + (timeoutMs / 1000).ToString(CultureInfo.InvariantCulture) + " seconds.");
        }

        private static bool IsListening(int port)
        {
            try
            {
                IPGlobalProperties ip = IPGlobalProperties.GetIPGlobalProperties();
                foreach (IPEndPoint ep in ip.GetActiveUdpListeners())
                {
                    if (ep.Port == port)
                    {
                        return true;
                    }
                }
                foreach (IPEndPoint ep in ip.GetActiveTcpListeners())
                {
                    if (ep.Port == port)
                    {
                        return true;
                    }
                }
            }
            catch
            {
            }
            return false;
        }

        private static string Shorten(string text)
        {
            if (text == null)
            {
                return "";
            }
            text = text.Replace("\r", " ").Replace("\n", " ").Trim();
            return text.Length > 600 ? text.Substring(0, 600) + "..." : text;
        }

        private static string Escape(string text)
        {
            return text.Replace("&", "&amp;").Replace("<", "&lt;").Replace(">", "&gt;");
        }
    }
}
