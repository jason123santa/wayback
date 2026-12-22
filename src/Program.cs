using System;
using System.IO;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using System.Windows.Forms;

namespace WayBack14
{
    internal static class Program
    {
        [DllImport("user32.dll")]
        private static extern bool SetProcessDPIAware();

        [STAThread]
        private static void Main(string[] args)
        {
            // Elevation helper: the launcher re-runs itself with this switch so
            // the hosts file can be edited without keeping the whole UI elevated.
            if (args != null && args.Length >= 2
                && string.Equals(args[0], "--add-hosts", StringComparison.OrdinalIgnoreCase))
            {
                string[] hosts = new string[args.Length - 1];
                Array.Copy(args, 1, hosts, 0, hosts.Length);
                RunHostsHelper(hosts);
                return;
            }

            // Elevation helper for the first-run setup: hosts entries and the
            // local HTTPS certificate in one UAC prompt. The certificate path
            // is "-" when only the hosts file needs changing.
            if (args != null && args.Length >= 2
                && string.Equals(args[0], "--setup", StringComparison.OrdinalIgnoreCase))
            {
                string[] hosts = new string[args.Length - 2];
                Array.Copy(args, 2, hosts, 0, hosts.Length);
                RunSetupHelper(args[1], hosts);
                return;
            }

            try
            {
                SetProcessDPIAware();
            }
            catch
            {
                // Windows XP has no per-process DPI switch.
            }

            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            Application.ThreadException += new ThreadExceptionEventHandler(OnThreadException);
            AppDomain.CurrentDomain.UnhandledException += new UnhandledExceptionEventHandler(OnDomainException);

            string root = AppDomain.CurrentDomain.BaseDirectory;
            if (root.Length > 3 && root.EndsWith("\\"))
            {
                root = root.Substring(0, root.Length - 1);
            }

            try
            {
                Application.Run(new LauncherForm(root));
            }
            catch (Exception ex)
            {
                ReportFatal(root, ex);
            }
        }

        private static void RunHostsHelper(string[] hosts)
        {
            try
            {
                HostsFile.Add(hosts);
                Environment.Exit(0);
            }
            catch (Exception ex)
            {
                try
                {
                    MessageBox.Show("Could not update the hosts file.\n\n" + ex.Message,
                        "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Error);
                }
                catch
                {
                }
                Environment.Exit(1);
            }
        }

        private static void RunSetupHelper(string certPath, string[] hosts)
        {
            StringBuilder problems = new StringBuilder();

            if (hosts.Length > 0 && !HostsFile.AllPresent(hosts))
            {
                try
                {
                    HostsFile.Add(hosts);
                }
                catch (Exception ex)
                {
                    problems.AppendLine("The hosts file could not be updated: " + ex.Message);
                    problems.AppendLine();
                }
            }

            if (certPath != "-" && certPath.Length > 0)
            {
                string note;
                if (!LocalHttps.TrustMachine(certPath, out note))
                {
                    problems.AppendLine("The certificate could not be trusted: " + note);
                }
            }

            if (problems.Length > 0)
            {
                try
                {
                    MessageBox.Show(problems.ToString().TrimEnd(), "WayBack",
                        MessageBoxButtons.OK, MessageBoxIcon.Warning);
                }
                catch
                {
                }
                Environment.Exit(1);
            }

            Environment.Exit(0);
        }

        private static void OnThreadException(object sender, ThreadExceptionEventArgs e)
        {
            ReportFatal(null, e.Exception);
        }

        private static void OnDomainException(object sender, UnhandledExceptionEventArgs e)
        {
            ReportFatal(null, e.ExceptionObject as Exception);
        }

        private static void ReportFatal(string root, Exception ex)
        {
            string message = ex == null ? "Unknown error." : ex.Message;
            string log = "";
            try
            {
                if (root == null)
                {
                    root = AppDomain.CurrentDomain.BaseDirectory;
                }
                string dir = Path.Combine(root, "data");
                if (!Directory.Exists(dir))
                {
                    Directory.CreateDirectory(dir);
                }
                log = Path.Combine(dir, "launcher-error.log");
                File.AppendAllText(log,
                    DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + "  " + ex + "\r\n\r\n");
            }
            catch
            {
                log = "";
            }

            MessageBox.Show(
                "WayBack hit an unexpected error.\n\n" + message
                + (log.Length > 0 ? "\n\nDetails were written to:\n" + log : ""),
                "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Error);
        }
    }
}
