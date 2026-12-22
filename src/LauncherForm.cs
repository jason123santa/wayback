using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.Drawing;
using System.Globalization;
using System.IO;
using System.Text;
using System.Windows.Forms;

namespace WayBack14
{
    /// <summary>
    /// The launcher window: the two pages from the mock-up, plus the plumbing
    /// that starts the bundled server and hands the selected map to the 2014
    /// client or Studio.
    /// </summary>
    public class LauncherForm : Form
    {
        private const int HeaderHeight = 52;
        private const int PageHeight = 358;

        /// <summary>Keys shared by setcolor/setpart and the status reply.</summary>
        private static readonly string[] BodyPartKeys = new string[]
        {
            "head", "torso", "leftArm", "rightArm", "leftLeg", "rightLeg"
        };

        private readonly Config config;
        private readonly ServerController server;
        private readonly ApiClient api;
        private readonly List<MapEntry> maps = new List<MapEntry>();
        private readonly List<PlaceInfo> places = new List<PlaceInfo>();
        private readonly List<Process> children = new List<Process>();
        private Process rccHostProcess;
        private Process rccHostPlayer;
        private readonly Image logo;

        private Panel header;
        private Panel tabBar;
        private Label tabGame;
        private Label tabPlayer;
        private Panel pageGame;
        private Panel pagePlayer;
        private ListBox lstClients;
        private ListBox lstPlaces;
        private TextBox txtIp;
        private TextBox txtPort;
        private ArrowButton btnPlay;
        private ArrowButton btnHost;
        private ArrowButton btnStudio;
        private ArrowButton btnGameRefresh;
        private ArrowButton btnSaveProfile;
        private Button btnAvatars;
        private CheckBox chkGuest;
        private PreviewPanel preview;
        private TextBox txtUsername;
        private TextBox txtId;
        private TextBox txtHats;
        private TextBox txtGear;
        private AvatarPanel avatar;
        private Label lblServer;
        private Label lblHosts;
        private Label lblLan;
        private Label lblLanHint;
        private Label lblAssets;
        private Label lblStatus;

        private BackgroundWorker worker;

        // The identity the site currently has; used to avoid pointless saves.
        private string appliedUsername = "";
        private int appliedUserId;
        private string appliedHats = "";
        private string appliedGear = "";
        private long appliedFace;
        private long appliedShirt;
        private long appliedPants;
        private long appliedTshirt;
        private readonly Dictionary<string, long> bodyPartIds =
            new Dictionary<string, long>(StringComparer.Ordinal);

        private class RefreshResult
        {
            public Dictionary<string, object> Status;
            public List<MapEntry> Maps;
            public List<PlaceInfo> Places;
        }

        public LauncherForm(string root)
        {
            config = Config.Load(root);
            server = new ServerController(config);
            api = new ApiClient(config.WebPort);
            logo = Theme.LoadLogo(Path.Combine(root, Path.Combine("assets", "logo.png")));

            BuildUi();
            ShowNoMapsNotice();
        }

        private string SiteUrl
        {
            get { return config.SiteUrl; }
        }

        // ------------------------------------------------------------------
        // Layout
        // ------------------------------------------------------------------

        private void BuildUi()
        {
            Text = "WayBack";
            FormBorderStyle = FormBorderStyle.FixedSingle;
            MaximizeBox = false;
            StartPosition = FormStartPosition.CenterScreen;
            ClientSize = new Size(640, HeaderHeight + PageHeight);
            BackColor = Theme.Paper;
            Font = Theme.BodyFont;
            KeyPreview = true;

            try
            {
                Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath);
            }
            catch
            {
            }

            BuildHeader();
            BuildGamePage();
            BuildPlayerPage();

            SwitchPage(0);
            FormClosing += new FormClosingEventHandler(OnFormClosing);
            Shown += new EventHandler(OnShown);
        }

        private void BuildHeader()
        {
            header = new Panel();
            header.Bounds = new Rectangle(0, 0, ClientSize.Width, HeaderHeight);
            header.BackColor = Theme.Header;
            Controls.Add(header);

            if (logo != null)
            {
                PictureBox picture = new PictureBox();
                picture.Image = logo;
                picture.SizeMode = PictureBoxSizeMode.Zoom;
                picture.Bounds = new Rectangle(12, 10, 84, 32);
                picture.BackColor = Theme.Header;
                picture.Cursor = Cursors.Hand;
                picture.Click += new EventHandler(OnLogoClick);
                header.Controls.Add(picture);
            }
            else
            {
                Label fallback = new Label();
                fallback.Text = "WB14";
                fallback.Font = new Font("Arial", 20f, FontStyle.Bold);
                fallback.ForeColor = Color.White;
                fallback.AutoSize = true;
                fallback.Location = new Point(12, 8);
                fallback.Cursor = Cursors.Hand;
                fallback.Click += new EventHandler(OnLogoClick);
                header.Controls.Add(fallback);
            }

            tabGame = MakeTab("Game", 270);
            tabPlayer = MakeTab("Player", 490);

            tabBar = new Panel();
            tabBar.BackColor = Color.White;
            tabBar.Bounds = new Rectangle(0, HeaderHeight - 3, 10, 3);
            header.Controls.Add(tabBar);
        }

        private Label MakeTab(string text, int x)
        {
            Label tab = new Label();
            tab.Text = text;
            tab.Font = Theme.HeaderFont;
            tab.ForeColor = Color.White;
            tab.BackColor = Theme.Header;
            tab.AutoSize = true;
            tab.Location = new Point(x, 0);
            tab.Cursor = Cursors.Hand;
            tab.Click += new EventHandler(OnTabClick);
            header.Controls.Add(tab);
            tab.Top = (HeaderHeight - tab.Height) / 2 - 2;
            return tab;
        }

        private void BuildGamePage()
        {
            pageGame = new Panel();
            pageGame.Bounds = new Rectangle(0, HeaderHeight, ClientSize.Width, PageHeight);
            pageGame.BackColor = Theme.Paper;
            Controls.Add(pageGame);

            pageGame.Controls.Add(MakeCaption("Client:", 12, 8));
            pageGame.Controls.Add(MakeCaption("Place:", 112, 8));
            pageGame.Controls.Add(MakeCaption("IP:", 326, 10));
            pageGame.Controls.Add(MakeCaption("Port:", 498, 10));

            lstClients = new ListBox();
            lstClients.Bounds = new Rectangle(12, 28, 90, 146);
            lstClients.BorderStyle = BorderStyle.FixedSingle;
            lstClients.Font = Theme.BodyFont;
            lstClients.IntegralHeight = false;
            lstClients.Items.Add("2014M");
            if (config.HasClient("2016L"))
            {
                lstClients.Items.Add("2016L");
            }
            lstClients.SelectedIndex = 0;
            pageGame.Controls.Add(lstClients);

            lstPlaces = new ListBox();
            lstPlaces.Bounds = new Rectangle(112, 28, 516, 146);
            lstPlaces.BorderStyle = BorderStyle.FixedSingle;
            lstPlaces.Font = Theme.BodyFont;
            lstPlaces.IntegralHeight = false;
            lstPlaces.HorizontalScrollbar = true;
            lstPlaces.SelectedIndexChanged += new EventHandler(OnPlaceSelected);
            pageGame.Controls.Add(lstPlaces);

            txtIp = new TextBox();
            txtIp.Bounds = new Rectangle(348, 6, 142, 22);
            txtIp.MaxLength = 253;
            txtIp.Text = "127.0.0.1";
            txtIp.Leave += new EventHandler(OnIpLeave);
            pageGame.Controls.Add(txtIp);

            txtPort = new TextBox();
            txtPort.Bounds = new Rectangle(536, 6, 92, 22);
            txtPort.TextAlign = HorizontalAlignment.Right;
            txtPort.MaxLength = 5;
            txtPort.Text = config.DefaultGamePort.ToString(CultureInfo.InvariantCulture);
            txtPort.KeyPress += new KeyPressEventHandler(OnPortKeyPress);
            txtPort.Leave += new EventHandler(OnPortLeave);
            pageGame.Controls.Add(txtPort);

            btnPlay = MakeArrow("Play", 210);
            btnPlay.Click += new EventHandler(OnPlay);
            btnHost = MakeArrow("Host", 256);
            btnHost.Click += new EventHandler(OnHost);
            btnStudio = MakeArrow("Studio", 302);
            btnStudio.Click += new EventHandler(OnStudio);

            preview = new PreviewPanel();
            preview.Bounds = new Rectangle(222, 210, 406, 132);
            pageGame.Controls.Add(preview);

            btnGameRefresh = new ArrowButton();
            btnGameRefresh.Text = "Refresh";
            btnGameRefresh.Slant = 12;
            btnGameRefresh.Flip = true;
            btnGameRefresh.Bounds = new Rectangle(516, 176, 112, 30);
            btnGameRefresh.Click += new EventHandler(OnRefresh);
            pageGame.Controls.Add(btnGameRefresh);
        }

        private ArrowButton MakeArrow(string text, int y)
        {
            ArrowButton button = new ArrowButton();
            button.Text = text;
            button.Bounds = new Rectangle(12, y, 196, 40);
            pageGame.Controls.Add(button);
            return button;
        }

        private void BuildPlayerPage()
        {
            pagePlayer = new Panel();
            pagePlayer.Bounds = new Rectangle(0, HeaderHeight, ClientSize.Width, PageHeight);
            pagePlayer.BackColor = Theme.Paper;
            pagePlayer.Visible = false;
            Controls.Add(pagePlayer);

            txtUsername = new TextBox();
            txtUsername.Bounds = new Rectangle(12, 10, 300, 24);
            txtUsername.BorderStyle = BorderStyle.FixedSingle;
            txtUsername.ForeColor = Theme.Ink;
            txtUsername.Text = "Username";
            txtUsername.KeyDown += new KeyEventHandler(OnIdentityKeyDown);
            pagePlayer.Controls.Add(txtUsername);

            txtId = new TextBox();
            txtId.Bounds = new Rectangle(12, 40, 300, 24);
            txtId.BorderStyle = BorderStyle.FixedSingle;
            txtId.ForeColor = Theme.Ink;
            txtId.MaxLength = 10;
            txtId.Text = "ID";
            txtId.KeyPress += new KeyPressEventHandler(OnIdKeyPress);
            txtId.KeyDown += new KeyEventHandler(OnIdentityKeyDown);
            pagePlayer.Controls.Add(txtId);

            Label lblNameTag = new Label();
            lblNameTag.Text = "Username";
            lblNameTag.AutoSize = true;
            lblNameTag.Location = new Point(318, 14);
            lblNameTag.ForeColor = Theme.Muted;
            lblNameTag.Font = Theme.SmallFont;
            pagePlayer.Controls.Add(lblNameTag);

            Label lblIdTag = new Label();
            lblIdTag.Text = "ID";
            lblIdTag.AutoSize = true;
            lblIdTag.Location = new Point(318, 44);
            lblIdTag.ForeColor = Theme.Muted;
            lblIdTag.Font = Theme.SmallFont;
            pagePlayer.Controls.Add(lblIdTag);

            avatar = new AvatarPanel();
            avatar.Bounds = new Rectangle(12, 76, 330, 270);
            avatar.PartClicked += new EventHandler(OnAvatarPartClicked);
            pagePlayer.Controls.Add(avatar);

            Label lblHats = new Label();
            lblHats.Text = "Hats (up to 16 IDs, separated by |)";
            lblHats.AutoSize = true;
            lblHats.Location = new Point(360, 76);
            lblHats.ForeColor = Theme.Muted;
            lblHats.Font = Theme.SmallFont;
            pagePlayer.Controls.Add(lblHats);

            txtHats = new TextBox();
            txtHats.Bounds = new Rectangle(360, 92, 268, 24);
            txtHats.BorderStyle = BorderStyle.FixedSingle;
            txtHats.ForeColor = Theme.Ink;
            txtHats.MaxLength = 400;
            txtHats.KeyDown += new KeyEventHandler(OnItemsKeyDown);
            pagePlayer.Controls.Add(txtHats);

            Label lblGear = new Label();
            lblGear.Text = "Gear";
            lblGear.AutoSize = true;
            lblGear.Location = new Point(360, 122);
            lblGear.ForeColor = Theme.Muted;
            lblGear.Font = Theme.SmallFont;
            pagePlayer.Controls.Add(lblGear);

            txtGear = new TextBox();
            txtGear.Bounds = new Rectangle(360, 138, 268, 24);
            txtGear.BorderStyle = BorderStyle.FixedSingle;
            txtGear.ForeColor = Theme.Ink;
            txtGear.MaxLength = 10;
            txtGear.KeyDown += new KeyEventHandler(OnItemsKeyDown);
            pagePlayer.Controls.Add(txtGear);

            Label lblHint = new Label();
            lblHint.Text = "Click a body part to change its colour or mesh.";
            lblHint.AutoSize = true;
            lblHint.Location = new Point(360, 326);
            lblHint.ForeColor = Theme.Muted;
            lblHint.Font = Theme.SmallFont;
            pagePlayer.Controls.Add(lblHint);

            lblServer = MakeInfo(360, 172, 20);
            lblHosts = MakeInfo(360, 194, 20);
            lblLan = MakeInfo(360, 216, 20);
            lblLanHint = MakeInfo(360, 236, 16);
            lblLanHint.Font = Theme.SmallFont;
            lblLanHint.ForeColor = Theme.Muted;
            lblAssets = MakeInfo(360, 262, 20);
            lblStatus = MakeInfo(360, 286, 40);
            lblStatus.ForeColor = Theme.Muted;
            pagePlayer.Controls.Add(lblServer);
            pagePlayer.Controls.Add(lblHosts);
            pagePlayer.Controls.Add(lblLan);
            pagePlayer.Controls.Add(lblLanHint);
            pagePlayer.Controls.Add(lblAssets);
            pagePlayer.Controls.Add(lblStatus);

            lblServer.Text = "Server    starting...";
            lblHosts.Text = "Hosts     " + config.Host + " -> 127.0.0.1";
            lblLan.Text = "LAN       -";
            lblLanHint.Text = "iPhone: open this, then enter IP/port";
            lblAssets.Text = "Assets    -";

            btnSaveProfile = new ArrowButton();
            btnSaveProfile.Text = "Save";
            btnSaveProfile.Slant = 12;
            // Mirrored like the Game page's Refresh button: the tip points left.
            btnSaveProfile.Flip = true;
            btnSaveProfile.Bounds = new Rectangle(516, 10, 112, 30);
            btnSaveProfile.Click += new EventHandler(OnSaveProfile);
            pagePlayer.Controls.Add(btnSaveProfile);

            // The saved-avatar folder has its own small window: the Player page
            // is already as full as the mock-up allows.
            btnAvatars = new Button();
            btnAvatars.Text = "Avatars...";
            btnAvatars.Bounds = new Rectangle(384, 12, 124, 26);
            btnAvatars.FlatStyle = FlatStyle.Flat;
            btnAvatars.BackColor = Theme.Paper;
            btnAvatars.ForeColor = Theme.Ink;
            btnAvatars.Font = Theme.SmallButtonFont;
            btnAvatars.Click += new EventHandler(OnAvatars);
            pagePlayer.Controls.Add(btnAvatars);

            chkGuest = new CheckBox();
            chkGuest.Text = "Join as guest";
            chkGuest.Bounds = new Rectangle(384, 44, 124, 20);
            chkGuest.ForeColor = Theme.Ink;
            chkGuest.Font = Theme.SmallFont;
            chkGuest.Checked = config.Guest;
            chkGuest.CheckedChanged += new EventHandler(OnGuestChanged);
            pagePlayer.Controls.Add(chkGuest);
        }

        private static Label MakeCaption(string text, int x, int y)
        {
            Label label = new Label();
            label.Text = text;
            label.AutoSize = true;
            label.Location = new Point(x, y);
            label.ForeColor = Theme.Ink;
            label.Font = Theme.BodyFont;
            return label;
        }

        private static Label MakeInfo(int x, int y, int height)
        {
            Label label = new Label();
            label.Bounds = new Rectangle(x, y, 268, height);
            label.AutoSize = false;
            label.ForeColor = Theme.Ink;
            label.Font = Theme.BodyFont;
            return label;
        }

        private void OnTabClick(object sender, EventArgs e)
        {
            SwitchPage(sender == tabPlayer ? 1 : 0);
        }

        private void SwitchPage(int index)
        {
            pageGame.Visible = index == 0;
            pagePlayer.Visible = index == 1;

            Label active = index == 0 ? tabGame : tabPlayer;
            tabBar.Bounds = new Rectangle(active.Left, HeaderHeight - 3, active.Width, 3);
            tabBar.BringToFront();

            if (index == 1)
            {
                UpdateHostsLine();
            }
        }

        // ------------------------------------------------------------------
        // Startup
        // ------------------------------------------------------------------

        private void OnShown(object sender, EventArgs e)
        {
            OfferSetupFix();
            StartServer();
        }

        /// <summary>
        /// First-run setup. The hosts entries and the local HTTPS certificate
        /// both need administrator rights, so ask once and let the elevated
        /// helper do both in one UAC prompt. The site itself only needs the
        /// hosts entries; DataStores need the certificate too.
        /// </summary>
        private void OfferSetupFix()
        {
            string[] hosts = HostsFile.HostNames(config.Host);
            bool hostsPresent = HostsFile.AllPresent(hosts);
            UpdateHostsLine();

            // Create the certificate before the prompt so trusting it can ride
            // along with the hosts change. Generating it needs no rights; the
            // server would otherwise make it a moment later, after the prompt.
            string certPath = "";
            try
            {
                server.EnsureFolders();
                if (LocalHttps.EnsureCertificate(server.DataDir, config.Host, server.OpenSslExe))
                {
                    certPath = LocalHttps.CertPath(server.DataDir);
                }
            }
            catch
            {
            }

            if (hostsPresent && !config.HostsPrompted)
            {
                config.HostsPrompted = true;
                TrySaveConfig();
            }

            bool needHosts = !hostsPresent && !config.HostsPrompted;
            bool needCert = certPath.Length > 0 && !LocalHttps.IsTrusted(certPath)
                && !config.CertPrompted;

            if (!needHosts && !needCert)
            {
                return;
            }

            string question;
            if (needHosts && needCert)
            {
                question = "WayBack serves its site at http://" + config.Host + ", and the 2014 client has "
                    + "that address built in.\n\n"
                    + "Add hosts file entries so " + config.Host + " and its subdomains point at this PC, "
                    + "and let Windows trust the local certificate that game DataStores use?\n\n"
                    + "Windows will ask for administrator permission once.";
            }
            else if (needHosts)
            {
                question = "WayBack serves its site at http://" + config.Host + ", and the 2014 client has "
                    + "that address built in.\n\n"
                    + "Add hosts file entries so " + config.Host + " and its subdomains point at this PC?\n\n"
                    + "Windows will ask for administrator permission once.";
            }
            else
            {
                question = "Games save their data (DataStores) through a small HTTPS listener on this PC, "
                    + "which needs a local certificate.\n\n"
                    + "Let Windows trust the WayBack certificate?\n\n"
                    + "Windows will ask for administrator permission once. DataStores stay unavailable if "
                    + "you say no.";
            }

            DialogResult answer = MessageBox.Show(this, question, "WayBack",
                MessageBoxButtons.YesNo, MessageBoxIcon.Question);

            if (needHosts)
            {
                config.HostsPrompted = true;
            }
            if (needCert)
            {
                config.CertPrompted = true;
            }
            TrySaveConfig();

            if (answer != DialogResult.Yes)
            {
                return;
            }

            Cursor previous = Cursor;
            Cursor = Cursors.WaitCursor;
            try
            {
                ElevatedSetup.Run(Application.ExecutablePath,
                    needCert ? certPath : "",
                    needHosts ? hosts : new string[0]);
            }
            finally
            {
                Cursor = previous;
            }

            UpdateHostsLine();

            bool hostsOk = HostsFile.AllPresent(hosts);
            bool certOk = certPath.Length == 0 || LocalHttps.IsTrusted(certPath);

            if ((!needHosts || hostsOk) && (!needCert || certOk))
            {
                MessageBox.Show(this,
                    (needHosts ? "Added " + config.Host + " and its subdomains to the hosts file." : "")
                    + (needHosts && needCert ? "\n\n" : "")
                    + (needCert ? "Trusted the WayBack certificate, so games can save DataStores." : ""),
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Information);
                return;
            }

            StringBuilder problems = new StringBuilder();
            if (needHosts && !hostsOk)
            {
                problems.AppendLine("The hosts file was not changed. The launcher still works on this PC, "
                    + "but the 2014 client will not be able to find " + config.Host + ".\n\n"
                    + "You can add these lines yourself, as administrator:\n\n"
                    + "    127.0.0.1 " + config.Host + "\n"
                    + "    127.0.0.1 www." + config.Host);
            }
            if (needCert && !certOk)
            {
                if (problems.Length > 0)
                {
                    problems.AppendLine();
                }
                problems.AppendLine("The certificate was not trusted, so games cannot save DataStores. "
                    + "The site and games still work without it.\n\nThe certificate is:\n\n    "
                    + certPath
                    + "\n\nYou can install it under Trusted Root Certification Authorities if you change "
                    + "your mind.");
            }
            if (problems.Length == 0)
            {
                problems.Append("The setup did not finish.");
            }

            MessageBox.Show(this, problems.ToString().TrimEnd(), "WayBack",
                MessageBoxButtons.OK, MessageBoxIcon.Warning);
        }

        private void TrySaveConfig()
        {
            try
            {
                config.Save();
            }
            catch
            {
            }
        }

        private void StartServer()
        {
            if (worker != null && worker.IsBusy)
            {
                return;
            }

            SetBusy(true, "Starting the bundled web server...");

            BackgroundWorker bg = new BackgroundWorker();
            bg.DoWork += new DoWorkEventHandler(WorkerStart);
            bg.RunWorkerCompleted += new RunWorkerCompletedEventHandler(WorkerStartDone);
            worker = bg;
            bg.RunWorkerAsync();
        }

        private void WorkerStart(object sender, DoWorkEventArgs e)
        {
            try
            {
                server.EnsureFolders();
                server.Start();
                e.Result = LoadAndRegister();
            }
            catch (Exception ex)
            {
                e.Result = ex;
            }
        }

        private void WorkerStartDone(object sender, RunWorkerCompletedEventArgs e)
        {
            SetBusy(false, "");

            Exception error = e.Result as Exception;
            if (error != null)
            {
                lblStatus.Text = "The web server is not running.";
                MessageBox.Show(this, error.Message, "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Error);
                return;
            }

            ApplyResult(e.Result as RefreshResult);
        }

        /// <summary>
        /// Rescan the maps folder, tell the site about each map (that is what
        /// gives it a place id) and fetch the current state. Runs on a worker
        /// thread, so it only builds new lists and never touches the UI ones.
        /// </summary>
        private RefreshResult LoadAndRegister()
        {
            List<MapEntry> found = MapScanner.Scan(config.MapsFolderFullPath, config.Root);

            foreach (MapEntry map in found)
            {
                try
                {
                    api.Call("register",
                        new string[] { "path", "name" },
                        new string[] { map.Path, map.Name });
                }
                catch
                {
                    // One unreadable map should not stop the rest.
                }
            }

            RefreshResult result = new RefreshResult();
            result.Status = ApplyConfiguredIdentity(api.Call("status"));
            result.Maps = found;
            result.Places = ApiClient.ParsePlaces(result.Status);
            return result;
        }

        private void ApplyResult(RefreshResult result)
        {
            if (result == null)
            {
                return;
            }

            maps.Clear();
            maps.AddRange(result.Maps);

            places.Clear();
            places.AddRange(result.Places);

            ApplyStatus(result.Status);
        }

        private void ApplyStatus(Dictionary<string, object> status)
        {
            if (status == null)
            {
                return;
            }

            string username = ApiClient.Str(status, "username", config.Username);
            int userId = ApiClient.Int(status, "userId", 0);
            if (username.Length == 0)
            {
                username = config.Username;
            }
            if (userId <= 0)
            {
                userId = config.UserId;
            }

            appliedUsername = username;
            appliedUserId = userId;
            ShowIdentity(username, userId);

            if (!string.Equals(username, config.Username, StringComparison.Ordinal) || userId != config.UserId)
            {
                config.Username = username;
                config.UserId = userId;
                TrySaveConfig();
            }

            Dictionary<string, object> colors = ApiClient.Obj(status, "bodyColors");
            if (colors != null)
            {
                avatar.SetColors(
                    ApiClient.Int(colors, "head", 24),
                    ApiClient.Int(colors, "torso", 194),
                    ApiClient.Int(colors, "leftArm", 24),
                    ApiClient.Int(colors, "rightArm", 24),
                    ApiClient.Int(colors, "leftLeg", 37),
                    ApiClient.Int(colors, "rightLeg", 37));
            }

            appliedHats = JoinIds(ApiClient.Longs(status, "hats"));
            long gear = ApiClient.Long(status, "gear", 0);
            appliedGear = gear > 0 ? gear.ToString(CultureInfo.InvariantCulture) : "";
            if (txtHats != null)
            {
                txtHats.Text = appliedHats;
            }
            if (txtGear != null)
            {
                txtGear.Text = appliedGear;
            }

            bodyPartIds.Clear();
            Dictionary<string, object> bodyParts = ApiClient.Obj(status, "bodyParts");
            if (bodyParts != null)
            {
                foreach (string key in BodyPartKeys)
                {
                    bodyPartIds[key] = ApiClient.Long(bodyParts, key, 0);
                }
            }

            appliedFace = ApiClient.Long(status, "face", 0);
            appliedShirt = ApiClient.Long(status, "shirt", 0);
            appliedPants = ApiClient.Long(status, "pants", 0);
            appliedTshirt = ApiClient.Long(status, "tshirt", 0);

            lblServer.Text = "Server    " + ApiClient.Str(status, "site", SiteUrl) + "   running";

            string lan = ApiClient.Str(status, "lanIp", "");
            if (lan.Length == 0 || lan.StartsWith("127.") || lan == "::1")
            {
                lan = ServerController.LanAddress();
            }
            string lanUrl = "http://" + lan
                + (config.WebPort == 80 ? "" : ":" + config.WebPort.ToString(CultureInfo.InvariantCulture));
            lblLan.Text = "LAN       " + lanUrl;
            if (lblLanHint != null)
            {
                lblLanHint.Text = "iPhone: open this, then enter IP/port";
            }

            bool cache = ApiClient.Bool(status, "assetCache", true);
            bool cookie = ApiClient.Bool(status, "cookieSet", false);
            lblAssets.Text = "Assets    cache " + (cache ? "on" : "off")
                + ", Roblox cookie " + (cookie ? "set" : "not set");

            UpdateHostsLine();
            RefreshPlaceList();
            lblStatus.Text = maps.Count == 0 ? "No maps found yet." : "Ready.";
        }

        private void UpdateHostsLine()
        {
            if (lblHosts == null)
            {
                return;
            }
            bool present = HostsFile.AllPresent(HostsFile.HostNames(config.Host));
            lblHosts.Text = "Hosts     " + config.Host + " -> 127.0.0.1   "
                + (present ? "OK" : "missing");
            lblHosts.ForeColor = present ? Theme.Ink : Color.FromArgb(0xB0, 0x30, 0x20);
        }

        private void RefreshPlaceList()
        {
            string keep = SelectedMap == null ? "" : SelectedMap.Path;

            lstPlaces.BeginUpdate();
            try
            {
                lstPlaces.Items.Clear();
                foreach (MapEntry map in maps)
                {
                    lstPlaces.Items.Add(map);
                }
            }
            finally
            {
                lstPlaces.EndUpdate();
            }

            if (lstPlaces.Items.Count == 0)
            {
                ShowNoMapsNotice();
                txtPort.Text = config.DefaultGamePort.ToString(CultureInfo.InvariantCulture);
                return;
            }

            int index = 0;
            if (keep.Length > 0)
            {
                for (int i = 0; i < maps.Count; i++)
                {
                    if (string.Equals(maps[i].Path, keep, StringComparison.OrdinalIgnoreCase))
                    {
                        index = i;
                        break;
                    }
                }
            }
            lstPlaces.SelectedIndex = index;
        }

        private void ShowNoMapsNotice()
        {
            if (preview == null)
            {
                return;
            }
            preview.ShowNotice(
                "No maps yet.\n\nDrop .rbxl, .rbxlx, .rbxl.gz or game .7z files into:\n" + config.MapsFolderFullPath
                + "\n\nthen press Refresh.");
        }

        // ------------------------------------------------------------------
        // Place list and port
        // ------------------------------------------------------------------

        private MapEntry SelectedMap
        {
            get { return lstPlaces.SelectedItem as MapEntry; }
        }

        private int PlacePortFor(MapEntry map)
        {
            foreach (PlaceInfo place in places)
            {
                if (string.Equals(place.Path, map.Path, StringComparison.OrdinalIgnoreCase))
                {
                    return place.Port;
                }
            }
            return config.DefaultGamePort;
        }

        private string PlaceIpFor(MapEntry map)
        {
            foreach (PlaceInfo place in places)
            {
                if (string.Equals(place.Path, map.Path, StringComparison.OrdinalIgnoreCase))
                {
                    return place.Ip.Length > 0 ? place.Ip : "127.0.0.1";
                }
            }
            return "127.0.0.1";
        }

        private void OnPlaceSelected(object sender, EventArgs e)
        {
            MapEntry map = SelectedMap;
            if (map == null)
            {
                return;
            }
            txtIp.Text = PlaceIpFor(map);
            txtPort.Text = PlacePortFor(map).ToString(CultureInfo.InvariantCulture);
            preview.ShowMap(MapScanner.UncompressedPath(map.Path), map.PreviewPath);
        }

        private void OnPortKeyPress(object sender, KeyPressEventArgs e)
        {
            if (!char.IsControl(e.KeyChar) && !char.IsDigit(e.KeyChar))
            {
                e.Handled = true;
            }
        }

        private void OnPortLeave(object sender, EventArgs e)
        {
            MapEntry map = SelectedMap;
            if (map == null)
            {
                return;
            }

            int port;
            if (!int.TryParse(txtPort.Text.Trim(), out port) || port < 1 || port > 65535)
            {
                txtPort.Text = PlacePortFor(map).ToString(CultureInfo.InvariantCulture);
                return;
            }

            if (port == PlacePortFor(map))
            {
                return;
            }

            try
            {
                api.Call("setport",
                    new string[] { "path", "port" },
                    new string[] { map.Path, port.ToString(CultureInfo.InvariantCulture) });
                UpdatePlacePort(map, port);
                lblStatus.Text = "Port for " + map.Name + " is now " + port + ".";
            }
            catch (Exception ex)
            {
                txtPort.Text = PlacePortFor(map).ToString(CultureInfo.InvariantCulture);
                MessageBox.Show(this, "Could not save the port.\n\n" + ex.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
        }

        private void OnIpLeave(object sender, EventArgs e)
        {
            MapEntry map = SelectedMap;
            if (map == null)
            {
                return;
            }

            string ip = NormaliseIp(txtIp.Text);
            if (ip == null)
            {
                txtIp.Text = PlaceIpFor(map);
                return;
            }
            txtIp.Text = ip;

            if (string.Equals(ip, PlaceIpFor(map), StringComparison.OrdinalIgnoreCase))
            {
                return;
            }

            try
            {
                api.Call("setip",
                    new string[] { "path", "ip" },
                    new string[] { map.Path, ip });
                UpdatePlaceIp(map, ip);
                lblStatus.Text = "Address for " + map.Name + " is now " + ip + ".";
            }
            catch (Exception ex)
            {
                txtIp.Text = PlaceIpFor(map);
                MessageBox.Show(this, "Could not save the address.\n\n" + ex.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
        }

        /// <summary>Trim and validate an address; null means "not a host".</summary>
        private static string NormaliseIp(string text)
        {
            string ip = text == null ? "" : text.Trim();
            if (ip.Length == 0)
            {
                return "127.0.0.1";
            }
            if (ip.Length > 253 || Uri.CheckHostName(ip) == UriHostNameType.Unknown)
            {
                return null;
            }
            return ip;
        }

        private void UpdatePlacePort(MapEntry map, int port)
        {
            foreach (PlaceInfo place in places)
            {
                if (string.Equals(place.Path, map.Path, StringComparison.OrdinalIgnoreCase))
                {
                    place.Port = port;
                    return;
                }
            }
        }

        private void UpdatePlaceIp(MapEntry map, string ip)
        {
            foreach (PlaceInfo place in places)
            {
                if (string.Equals(place.Path, map.Path, StringComparison.OrdinalIgnoreCase))
                {
                    place.Ip = ip;
                    return;
                }
            }
        }

        private bool TryReadIp(out string ip)
        {
            ip = NormaliseIp(txtIp.Text);
            if (ip == null)
            {
                MapEntry map = SelectedMap;
                if (map != null)
                {
                    txtIp.Text = PlaceIpFor(map);
                }
                MessageBox.Show(this, "The IP must be an IPv4/IPv6 address or a host name.",
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return false;
            }
            txtIp.Text = ip;
            return true;
        }

        private bool TryReadPort(out int port)
        {
            port = 0;
            if (!int.TryParse(txtPort.Text.Trim(), out port) || port < 1 || port > 65535)
            {
                MapEntry map = SelectedMap;
                if (map != null)
                {
                    txtPort.Text = PlacePortFor(map).ToString(CultureInfo.InvariantCulture);
                }
                MessageBox.Show(this, "The port must be a number between 1 and 65535.",
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return false;
            }
            return true;
        }

        // ------------------------------------------------------------------
        // Account
        // ------------------------------------------------------------------

        private void OnIdKeyPress(object sender, KeyPressEventArgs e)
        {
            if (!char.IsControl(e.KeyChar) && !char.IsDigit(e.KeyChar))
            {
                e.Handled = true;
            }
        }

        private void OnIdentityKeyDown(object sender, KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Enter)
            {
                e.SuppressKeyPress = true;
                SaveIdentity();
            }
            else if (e.KeyCode == Keys.Escape)
            {
                e.SuppressKeyPress = true;
                ShowIdentity(appliedUsername, appliedUserId);
            }
        }

        private void OnSaveProfile(object sender, EventArgs e)
        {
            if (SaveIdentity())
            {
                SaveItems();
            }
        }

        private bool SaveIdentity()
        {
            string name = txtUsername.Text.Trim();
            int id;
            if (!int.TryParse(txtId.Text.Trim(), NumberStyles.Integer, CultureInfo.InvariantCulture, out id) || id <= 0)
            {
                ShowIdentity(appliedUsername, appliedUserId);
                MessageBox.Show(this, "The ID must be a positive number.",
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return false;
            }
            if (!IsValidUsername(name))
            {
                ShowIdentity(appliedUsername, appliedUserId);
                MessageBox.Show(this,
                    "The username must be 3 to 20 characters: letters, digits or underscores.",
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return false;
            }
            if (name == appliedUsername && id == appliedUserId)
            {
                lblStatus.Text = "Playing as " + name + " (ID " + id + ").";
                return true;
            }

            SetBusy(true, "Saving the account...");
            try
            {
                api.Call("setuser",
                    new string[] { "userId", "username" },
                    new string[] { id.ToString(CultureInfo.InvariantCulture), name });

                appliedUsername = name;
                appliedUserId = id;
                ShowIdentity(name, id);

                config.Username = name;
                config.UserId = id;
                TrySaveConfig();

                lblStatus.Text = "Playing as " + name + " (ID " + id + ").";
                return true;
            }
            catch (Exception ex)
            {
                ShowIdentity(appliedUsername, appliedUserId);
                MessageBox.Show(this, "Could not save the account.\n\n" + ex.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return false;
            }
            finally
            {
                SetBusy(false, "");
            }
        }

        // ------------------------------------------------------------------
        // Hats, gear and custom body parts
        // ------------------------------------------------------------------

        private void OnItemsKeyDown(object sender, KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Enter)
            {
                e.SuppressKeyPress = true;
                SaveItems();
            }
            else if (e.KeyCode == Keys.Escape)
            {
                e.SuppressKeyPress = true;
                txtHats.Text = appliedHats;
                txtGear.Text = appliedGear;
            }
        }

        private void SaveItems()
        {
            string hats;
            if (!TryReadHatIds(out hats))
            {
                return;
            }

            string gear = txtGear.Text.Trim();
            if (gear.Length > 0)
            {
                long gearId;
                if (!long.TryParse(gear, NumberStyles.Integer, CultureInfo.InvariantCulture, out gearId) || gearId <= 0)
                {
                    MessageBox.Show(this, "The gear ID must be a positive number, or blank for none.",
                        "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    txtGear.Focus();
                    return;
                }
                if (AvatarRules.IsBig(gearId))
                {
                    MessageBox.Show(this, AvatarRules.NewFormatError("gear"),
                        "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    txtGear.Focus();
                    return;
                }
                gear = gearId.ToString(CultureInfo.InvariantCulture);
            }

            if (hats == appliedHats && gear == appliedGear)
            {
                lblStatus.Text = "Hats and gear are already saved.";
                return;
            }

            SetBusy(true, "Saving the avatar items...");
            try
            {
                api.Call("setitems",
                    new string[] { "hats", "gear" },
                    new string[] { hats, gear });

                appliedHats = hats;
                appliedGear = gear;
                txtHats.Text = hats;
                txtGear.Text = gear;

                int hatCount = hats.Length == 0 ? 0 : hats.Split('|').Length;
                lblStatus.Text = "Saved " + hatCount.ToString(CultureInfo.InvariantCulture)
                    + " hat" + (hatCount == 1 ? "" : "s")
                    + (gear.Length == 0 ? " and no gear." : " and gear " + gear + ".");
            }
            catch (Exception ex)
            {
                MessageBox.Show(this, "Could not save the avatar items.\n\n" + ex.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
            finally
            {
                SetBusy(false, "");
            }
        }

        /// <summary>
        /// Turn the Hats box into a clean "a|b|c" list. Returns false (after
        /// telling the user) when an entry is not a positive id.
        /// </summary>
        private bool TryReadHatIds(out string value)
        {
            value = "";
            string raw = txtHats.Text.Trim();
            if (raw.Length == 0)
            {
                return true;
            }

            string[] pieces = raw.Split(new char[] { '|', ',', ';', ' ', '\t', '\r', '\n' },
                StringSplitOptions.RemoveEmptyEntries);
            List<string> ids = new List<string>();
            foreach (string piece in pieces)
            {
                long id;
                if (!long.TryParse(piece.Trim(), NumberStyles.Integer, CultureInfo.InvariantCulture, out id) || id <= 0)
                {
                    MessageBox.Show(this,
                        "\"" + piece + "\" is not a positive hat ID.\n\nUse IDs separated by |.",
                        "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    txtHats.Focus();
                    return false;
                }
                if (AvatarRules.IsBig(id))
                {
                    MessageBox.Show(this, AvatarRules.NewFormatError("hat"),
                        "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    txtHats.Focus();
                    return false;
                }
                string text = id.ToString(CultureInfo.InvariantCulture);
                if (!ids.Contains(text))
                {
                    ids.Add(text);
                }
            }

            if (ids.Count > 16)
            {
                MessageBox.Show(this, "At most 16 hats can be worn at once.",
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                txtHats.Focus();
                return false;
            }

            value = string.Join("|", ids.ToArray());
            return true;
        }

        private static string JoinIds(List<long> ids)
        {
            string[] parts = new string[ids.Count];
            for (int i = 0; i < ids.Count; i++)
            {
                parts[i] = ids[i].ToString(CultureInfo.InvariantCulture);
            }
            return string.Join("|", parts);
        }

        private long BodyPartAssetId(AvatarPart part)
        {
            long id;
            return bodyPartIds.TryGetValue(PartKey(part), out id) ? id : 0;
        }

        private static bool IsValidUsername(string name)
        {
            if (name == null || name.Length < 3 || name.Length > 20)
            {
                return false;
            }
            for (int i = 0; i < name.Length; i++)
            {
                char c = name[i];
                if (!char.IsLetterOrDigit(c) && c != '_')
                {
                    return false;
                }
            }
            return true;
        }

        private void ShowIdentity(string name, int id)
        {
            txtUsername.Text = name;
            txtId.Text = id.ToString(CultureInfo.InvariantCulture);
        }

        /// <summary>
        /// config.ini is the launcher's own record of who you are. If it names
        /// a different account than the site has, make the site match it before
        /// the window shows anything.
        /// </summary>
        private Dictionary<string, object> ApplyConfiguredIdentity(Dictionary<string, object> status)
        {
            string dbName = ApiClient.Str(status, "username", "");
            int dbId = ApiClient.Int(status, "userId", 0);
            string syncedName = ApiClient.Str(status, "syncedUsername", "");
            int syncedId = ApiClient.Int(status, "syncedUserId", 0);

            bool configMatchesDb = dbId == config.UserId
                && string.Equals(dbName, config.Username, StringComparison.Ordinal);
            bool hasSynced = syncedId > 0 && syncedName.Length > 0;
            bool configEdited = hasSynced
                && (syncedId != config.UserId
                    || !string.Equals(syncedName, config.Username, StringComparison.Ordinal));

            if (configMatchesDb)
            {
                return status;
            }

            if (hasSynced && !configEdited && dbName.Length > 0 && dbId > 0)
            {
                // config.ini has not been edited since the launcher last
                // synced, so the database changed elsewhere (for example
                // Android sign-in). Keep the current account name instead of
                // restoring the old name from config.ini.
                config.Username = dbName;
                config.UserId = dbId;
                TrySaveConfig();
                try
                {
                    // Record the adopted name as the last launcher-synced one
                    // so a later Android rename is not mistaken for an
                    // unedited config.ini mismatch.
                    api.Call("setuser",
                        new string[] { "userId", "username" },
                        new string[] { dbId.ToString(CultureInfo.InvariantCulture), dbName });
                }
                catch
                {
                }
                return status;
            }

            // First run, or config.ini was edited by hand: make the site match it.
            try
            {
                api.Call("setuser",
                    new string[] { "userId", "username" },
                    new string[] { config.UserId.ToString(CultureInfo.InvariantCulture), config.Username });
                return api.Call("status");
            }
            catch
            {
                // A bad hand-edited config must not stop the launcher; the
                // status values stay and the Player tab shows them.
                return status;
            }
        }

        // ------------------------------------------------------------------
        // Avatar colours
        // ------------------------------------------------------------------

        private void OnAvatarPartClicked(object sender, EventArgs e)
        {
            AvatarPartEventArgs args = e as AvatarPartEventArgs;
            if (args == null)
            {
                return;
            }

            AvatarPart part = args.Part;
            int current = avatar.GetColor(part);
            long currentAsset = BodyPartAssetId(part);
            using (ColorPickerForm picker = new ColorPickerForm(part, current, currentAsset,
                appliedFace, appliedShirt, appliedPants, appliedTshirt))
            {
                if (picker.ShowDialog(this) != DialogResult.OK)
                {
                    return;
                }

                int color = picker.SelectedId;
                long asset = picker.SelectedAssetId;
                long face = picker.SelectedFaceId;
                long shirt = picker.SelectedShirtId;
                long pants = picker.SelectedPantsId;
                long tshirt = picker.SelectedTshirtId;

                bool colorChanged = color != current;
                bool assetChanged = asset != currentAsset;
                bool faceChanged = part == AvatarPart.Head && face != appliedFace;
                bool clothingChanged = part == AvatarPart.Torso
                    && (shirt != appliedShirt || pants != appliedPants || tshirt != appliedTshirt);
                if (!colorChanged && !assetChanged && !faceChanged && !clothingChanged)
                {
                    return;
                }

                string key = PartKey(part);
                SetBusy(true, "Saving the " + PartName(part).ToLowerInvariant() + "...");
                try
                {
                    if (colorChanged)
                    {
                        api.Call("setcolor",
                            new string[] { "part", "color" },
                            new string[] { key, color.ToString(CultureInfo.InvariantCulture) });
                        avatar.SetPartColor(part, color);
                    }

                    if (assetChanged)
                    {
                        api.Call("setpart",
                            new string[] { "part", "assetId" },
                            new string[] { key, asset.ToString(CultureInfo.InvariantCulture) });
                        bodyPartIds[key] = asset;
                    }

                    if (faceChanged)
                    {
                        api.Call("setitems",
                            new string[] { "face" },
                            new string[] { SlotId(face) });
                        appliedFace = face;
                    }

                    if (clothingChanged)
                    {
                        api.Call("setitems",
                            new string[] { "shirt", "pants", "tshirt" },
                            new string[] { SlotId(shirt), SlotId(pants), SlotId(tshirt) });
                        appliedShirt = shirt;
                        appliedPants = pants;
                        appliedTshirt = tshirt;
                    }

                    lblStatus.Text = DescribePartChange(part, color, colorChanged, asset,
                        assetChanged, face, faceChanged, shirt, pants, tshirt, clothingChanged);
                }
                catch (Exception ex)
                {
                    MessageBox.Show(this, "Could not save the body part.\n\n" + ex.Message,
                        "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                }
                finally
                {
                    SetBusy(false, "");
                }
            }
        }

        /// <summary>
        /// The saved-avatar window. Loading one makes it current.ini, so the
        /// status is refreshed afterwards to pick up the new colours and items.
        /// </summary>
        private void OnAvatars(object sender, EventArgs e)
        {
            using (AvatarDialog dialog = new AvatarDialog(api, config.AvatarsFolderFullPath))
            {
                dialog.ShowDialog(this);
                if (dialog.AvatarChanged)
                {
                    try
                    {
                        ApplyStatus(api.Call("status"));
                        lblStatus.Text = "Loaded an avatar from " + config.AvatarsFolderFullPath + ".";
                    }
                    catch (Exception ex)
                    {
                        MessageBox.Show(this, "Could not refresh the avatar.\n\n" + ex.Message,
                            "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    }
                }
            }
        }

        private void OnGuestChanged(object sender, EventArgs e)
        {
            config.Guest = chkGuest.Checked;
            TrySaveConfig();
            lblStatus.Text = config.Guest
                ? "Play Now will join as a guest with the default avatar."
                : "Play Now will join as " + appliedUsername + " (ID " + appliedUserId + ").";
        }

        /// <summary>
        /// An optional single asset slot: a blank value clears it, because the
        /// site's ID parser only accepts positive numbers.
        /// </summary>
        private static string SlotId(long id)
        {
            return id > 0 ? id.ToString(CultureInfo.InvariantCulture) : "";
        }

        /// <summary>One line summarising exactly what the dialog changed.</summary>
        private static string DescribePartChange(AvatarPart part, int color, bool colorChanged,
            long asset, bool assetChanged, long face, bool faceChanged,
            long shirt, long pants, long tshirt, bool clothingChanged)
        {
            List<string> changes = new List<string>();

            if (colorChanged)
            {
                changes.Add("colour " + Theme.BrickName(color));
            }
            if (assetChanged)
            {
                changes.Add(asset > 0 ? "body-part asset " + asset : "default body-part mesh");
            }
            if (faceChanged)
            {
                changes.Add(face > 0 ? "face " + face : "no face");
            }
            if (clothingChanged)
            {
                changes.Add(shirt > 0 ? "shirt " + shirt : "no shirt");
                changes.Add(pants > 0 ? "pants " + pants : "no pants");
                changes.Add(tshirt > 0 ? "t-shirt " + tshirt : "no t-shirt");
            }

            return PartName(part) + ": " + string.Join(", ", changes.ToArray()) + ".";
        }

        /// <summary>Names the site's setcolor action understands.</summary>
        private static string PartKey(AvatarPart part)
        {
            switch (part)
            {
                case AvatarPart.Head:
                    return "head";
                case AvatarPart.Torso:
                    return "torso";
                case AvatarPart.LeftArm:
                    return "leftArm";
                case AvatarPart.RightArm:
                    return "rightArm";
                case AvatarPart.LeftLeg:
                    return "leftLeg";
                default:
                    return "rightLeg";
            }
        }

        private static string PartName(AvatarPart part)
        {
            switch (part)
            {
                case AvatarPart.Head:
                    return "Head";
                case AvatarPart.Torso:
                    return "Torso";
                case AvatarPart.LeftArm:
                    return "Left arm";
                case AvatarPart.RightArm:
                    return "Right arm";
                case AvatarPart.LeftLeg:
                    return "Left leg";
                default:
                    return "Right leg";
            }
        }

        // ------------------------------------------------------------------
        // Launching
        // ------------------------------------------------------------------

        private void OnPlay(object sender, EventArgs e)
        {
            MapEntry map = SelectedMap;
            string ip;
            int port;
            if (!RequireMap(map) || !TryReadIp(out ip) || !TryReadPort(out port))
            {
                return;
            }

            Launch(map, "play", ip, port);
        }

        private void OnHost(object sender, EventArgs e)
        {
            MapEntry map = SelectedMap;
            int port;
            if (!RequireMap(map) || !TryReadPort(out port))
            {
                return;
            }
            Launch(map, "host", "127.0.0.1", port);
        }

        private void OnStudio(object sender, EventArgs e)
        {
            MapEntry map = SelectedMap;
            if (!RequireMap(map))
            {
                return;
            }

            string exe = config.StudioExeFor(SelectedClient);
            if (!File.Exists(exe))
            {
                MessageBox.Show(this,
                    "Roblox Studio is missing from the bundle.\n\nExpected:\n" + exe,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Error);
                return;
            }

            string openPath = map.Path;
            if (SevenZip.IsArchive(openPath))
            {
                // A .7z is a container, not a place: unpack the place inside
                // it and hand Studio that copy. The archive stays untouched.
                bool created;
                string extracted = MapScanner.ExtractArchivePlace(openPath, config.Root, out created);
                if (extracted.Length == 0)
                {
                    MessageBox.Show(this,
                        "Could not unpack the place from " + Path.GetFileName(openPath) + ".\n\n"
                        + "The archive needs 7z.exe. Put it in:\n"
                        + Path.Combine(Path.Combine(config.Root, "server"), "7zip")
                        + "\n\nor install 7-Zip.",
                        "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Error);
                    return;
                }
                if (created)
                {
                    MessageBox.Show(this,
                        "Studio is opening an unpacked copy of this game:\n\n" + extracted
                        + "\n\nSaving in Studio changes that copy, not the .7z archive."
                        + "\nRepack your edits into the archive when you are done.",
                        "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Information);
                }
                openPath = extracted;
                lblStatus.Text = "Opening " + map.Name + " in Studio from an unpacked copy.";
            }
            else if (MapScanner.IsCompressed(openPath))
            {
                string plain = MapScanner.UncompressedPath(openPath);
                if (!File.Exists(plain))
                {
                    DialogResult answer = MessageBox.Show(this,
                        "This place is stored compressed (" + Path.GetFileName(openPath) + ").\n\n"
                        + "Studio can only open an uncompressed file.\n\n"
                        + "Unpack it next to the archive and open that copy?\n\n" + plain,
                        "WayBack", MessageBoxButtons.YesNo, MessageBoxIcon.Question);
                    if (answer != DialogResult.Yes)
                    {
                        return;
                    }
                    try
                    {
                        MapScanner.DecompressTo(openPath, plain);
                    }
                    catch (Exception ex)
                    {
                        MessageBox.Show(this, "Could not unpack the place.\n\n" + ex.Message,
                            "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Error);
                        return;
                    }
                    // The unpacked file replaces the archive in the list.
                    OnRefresh(null, EventArgs.Empty);
                }
                openPath = plain;
            }

            try
            {
                ProcessStartInfo info = new ProcessStartInfo(exe);
                info.WorkingDirectory = Path.GetDirectoryName(exe);
                info.Arguments = "\"" + openPath + "\"";
                Process child = Process.Start(info);
                if (child != null)
                {
                    children.Add(child);
                }
                lblStatus.Text = "Opening " + map.Name + " in Studio.";
            }
            catch (Exception ex)
            {
                MessageBox.Show(this, "Could not open Studio.\n\n" + ex.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
        }

        private bool RequireMap(MapEntry map)
        {
            if (map != null)
            {
                return true;
            }
            MessageBox.Show(this,
                "Pick a place first.\n\nIf the list is empty, drop .rbxl, .rbxlx, .rbxl.gz or game .7z files into:\n"
                + config.MapsFolderFullPath,
                "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Information);
            return false;
        }

        private string SelectedClient
        {
            get
            {
                if (lstClients != null && lstClients.SelectedItem != null)
                {
                    return lstClients.SelectedItem.ToString();
                }
                return "2014M";
            }
        }

        private void StopRccHost()
        {
            if (rccHostPlayer != null)
            {
                try
                {
                    if (!rccHostPlayer.HasExited)
                    {
                        rccHostPlayer.Kill();
                        rccHostPlayer.WaitForExit(3000);
                    }
                }
                catch
                {
                }
                try
                {
                    children.Remove(rccHostPlayer);
                    rccHostPlayer.Dispose();
                }
                catch
                {
                }
                rccHostPlayer = null;
            }
            if (rccHostProcess == null)
            {
                return;
            }
            try
            {
                if (!rccHostProcess.HasExited)
                {
                    rccHostProcess.Kill();
                    rccHostProcess.WaitForExit(3000);
                }
            }
            catch
            {
            }
            try
            {
                children.Remove(rccHostProcess);
                rccHostProcess.Dispose();
            }
            catch
            {
            }
            rccHostProcess = null;
        }

        private void Launch(MapEntry map, string mode, string ip, int port)
        {
            string client = SelectedClient;
            bool is2016 = client.StartsWith("2016", StringComparison.OrdinalIgnoreCase);
            bool rccHost = mode == "host" && is2016;
            string exe = rccHost ? config.RccExeFor(client) : config.PlayerExeFor(client);
            if (!File.Exists(exe))
            {
                MessageBox.Show(this,
                    "The " + client + " client is missing from the bundle.\n\nExpected:\n" + exe,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Error);
                return;
            }

            // A guest joins under a random negative id. Kanvas used the same
            // trick: no account row, no password, default avatar.
            string guest = "";
            if (mode == "play" && config.Guest)
            {
                Random random = new Random(Guid.NewGuid().GetHashCode());
                int guestId = -random.Next(100000000, 999999999);
                guest = guestId.ToString(CultureInfo.InvariantCulture);
            }

            SetBusy(true, mode == "host" ? "Preparing the server..." : "Preparing the client...");
            try
            {
                Dictionary<string, object> result = api.Call("launch",
                    new string[] { "mode", "path", "name", "ip", "port", "guest", "client" },
                    new string[] { mode, map.Path, map.Name, ip,
                        port.ToString(CultureInfo.InvariantCulture), guest, client });

                string authUrl = ApiClient.Str(result, "authenticationUrl");
                string ticket = ApiClient.Str(result, "authenticationTicket");
                string joinUrl = ApiClient.Str(result, "joinScriptUrl");
                if (joinUrl.Length == 0 || (!rccHost && (authUrl.Length == 0 || ticket.Length == 0)))
                {
                    throw new ApiException("The server did not return a login ticket.");
                }

                if (rccHost)
                {
                    // 2016L hosts through RCCService.exe. The API returned the
                    // Lua job script URL; start RCC on a free SOAP port and
                    // submit the script with OpenJob.
                    StopRccHost();
                    RccHost host = new RccHost(exe, joinUrl, port);
                    Process rcc = host.Start();
                    rccHostProcess = rcc;
                    children.Add(rcc);

                    // Hosting with 2016L is a dedicated RCC server, but the
                    // desktop launcher should still open the local player so
                    // Host behaves like it does for 2014M. Use the same map
                    // and port the RCC job just opened, so Host and Play can
                    // never point at different maps.
                    try
                    {
                        Dictionary<string, object> playerResult = api.Call("launch",
                            new string[] { "mode", "path", "name", "ip", "port", "guest", "client" },
                            new string[] { "play", map.Path, map.Name, "127.0.0.1",
                                port.ToString(CultureInfo.InvariantCulture), "", client });
                        string pAuth = ApiClient.Str(playerResult, "authenticationUrl");
                        string pTicket = ApiClient.Str(playerResult, "authenticationTicket");
                        string pJoin = ApiClient.Str(playerResult, "joinScriptUrl");
                        string playerExe = config.PlayerExeFor(client);
                        if (pAuth.Length == 0 || pTicket.Length == 0 || pJoin.Length == 0)
                        {
                            throw new ApiException("The server did not return a player join ticket.");
                        }
                        if (!File.Exists(playerExe))
                        {
                            throw new FileNotFoundException("The 2016 player is missing.", playerExe);
                        }
                        ProcessStartInfo playerInfo = new ProcessStartInfo(playerExe);
                        playerInfo.WorkingDirectory = Path.GetDirectoryName(playerExe);
                        playerInfo.Arguments = "-a \"" + pAuth + "\" -t \"" + pTicket
                            + "\" -j \"" + pJoin + "\"";
                        Process player = Process.Start(playerInfo);
                        if (player != null)
                        {
                            rccHostPlayer = player;
                            children.Add(player);
                        }
                    }
                    catch (Exception playerError)
                    {
                        // Keep the dedicated host up even if the local player
                        // could not be opened; Play can still join manually.
                        MessageBox.Show(this,
                            "The 2016 server is hosting, but the desktop player could not be started.\n\n"
                            + playerError.Message,
                            "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    }

                    lblStatus.Text = "Hosting " + map.Name + " with " + client + " on port " + port + ".";
                    return;
                }

                ProcessStartInfo info = new ProcessStartInfo(exe);
                info.WorkingDirectory = Path.GetDirectoryName(exe);
                info.Arguments = "-a \"" + authUrl + "\" -t \"" + ticket + "\" -j \"" + joinUrl + "\"";
                Process child = Process.Start(info);
                if (child != null)
                {
                    children.Add(child);
                }

                lblStatus.Text = mode == "host"
                    ? "Hosting " + map.Name + " on port " + port + "."
                    : (guest.Length > 0
                        ? "Joining " + map.Name + " at " + ip + ":" + port + " as a guest with " + client + "."
                        : "Joining " + map.Name + " at " + ip + ":" + port + " with " + client + ".");
            }
            catch (Exception ex)
            {
                MessageBox.Show(this,
                    "Could not start the client.\n\n" + ex.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
            finally
            {
                SetBusy(false, "");
            }
        }

        private void OnRefresh(object sender, EventArgs e)
        {
            if (worker != null && worker.IsBusy)
            {
                return;
            }

            SetBusy(true, "Refreshing...");

            BackgroundWorker bg = new BackgroundWorker();
            bg.DoWork += new DoWorkEventHandler(WorkerRefresh);
            bg.RunWorkerCompleted += new RunWorkerCompletedEventHandler(WorkerRefreshDone);
            worker = bg;
            bg.RunWorkerAsync();
        }

        private void WorkerRefresh(object sender, DoWorkEventArgs e)
        {
            try
            {
                e.Result = LoadAndRegister();
            }
            catch (Exception ex)
            {
                e.Result = ex;
            }
        }

        private void WorkerRefreshDone(object sender, RunWorkerCompletedEventArgs e)
        {
            SetBusy(false, "");

            Exception error = e.Result as Exception;
            if (error != null)
            {
                lblStatus.Text = "Refresh failed.";
                MessageBox.Show(this, "Could not refresh.\n\n" + error.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return;
            }

            ApplyResult(e.Result as RefreshResult);
        }

        private void SetBusy(bool busy, string message)
        {
            btnPlay.Enabled = !busy;
            btnHost.Enabled = !busy;
            btnStudio.Enabled = !busy;
            btnGameRefresh.Enabled = !busy;
            btnSaveProfile.Enabled = !busy;
            if (btnAvatars != null)
            {
                btnAvatars.Enabled = !busy;
            }
            if (chkGuest != null)
            {
                chkGuest.Enabled = !busy;
            }
            if (txtHats != null)
            {
                txtHats.Enabled = !busy;
            }
            if (txtGear != null)
            {
                txtGear.Enabled = !busy;
            }
            UseWaitCursor = busy;
            if (message != null && message.Length > 0)
            {
                lblStatus.Text = message;
            }
        }

        private void OnLogoClick(object sender, EventArgs e)
        {
            using (AboutForm about = new AboutForm(logo, SiteUrl))
            {
                about.ShowDialog(this);
            }
        }

        // ------------------------------------------------------------------
        // Shutdown
        // ------------------------------------------------------------------

        private void OnFormClosing(object sender, FormClosingEventArgs e)
        {
            bool clientRunning = AnyChildRunning();
            if (clientRunning)
            {
                DialogResult answer = MessageBox.Show(this,
                    "The game client is still running.\n\n"
                    + "Keep the bundled web server running so the game stays connected?\n\n"
                    + "Yes - leave the server running\n"
                    + "No  - stop the server too (the game will lose its connection)\n"
                    + "Cancel - go back to the launcher",
                    "WayBack",
                    MessageBoxButtons.YesNoCancel,
                    MessageBoxIcon.Question,
                    MessageBoxDefaultButton.Button1);

                if (answer == DialogResult.Cancel)
                {
                    e.Cancel = true;
                    return;
                }
                if (answer == DialogResult.Yes)
                {
                    DisposeChildren();
                    return;
                }
            }

            StopServer();
            DisposeChildren();
        }

        private bool AnyChildRunning()
        {
            bool running = false;
            for (int i = children.Count - 1; i >= 0; i--)
            {
                try
                {
                    if (children[i].HasExited)
                    {
                        children[i].Dispose();
                        children.RemoveAt(i);
                    }
                    else
                    {
                        running = true;
                    }
                }
                catch
                {
                    children.RemoveAt(i);
                }
            }
            return running;
        }

        private void DisposeChildren()
        {
            foreach (Process child in children)
            {
                try
                {
                    child.Dispose();
                }
                catch
                {
                }
            }
            children.Clear();
        }

        private void StopServer()
        {
            Cursor previous = Cursor;
            Cursor = Cursors.WaitCursor;
            try
            {
                server.Stop();
            }
            catch
            {
            }
            finally
            {
                Cursor = previous;
            }
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing)
            {
                if (logo != null)
                {
                    logo.Dispose();
                }
            }
            base.Dispose(disposing);
        }
    }
}
