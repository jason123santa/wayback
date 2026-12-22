using System;
using System.Drawing;
using System.Windows.Forms;

namespace WayBack14
{
    /// <summary>
    /// Small About window, opened from the WB14 logo in the header. Shows the
    /// build date and time so it is obvious which copy is running.
    /// </summary>
    public class AboutForm : Form
    {
        public AboutForm(Image logo, string site)
        {
            Text = "About WayBack";
            FormBorderStyle = FormBorderStyle.FixedDialog;
            MaximizeBox = false;
            MinimizeBox = false;
            ShowInTaskbar = false;
            StartPosition = FormStartPosition.CenterParent;
            BackColor = Theme.Paper;
            ClientSize = new Size(400, 236);
            Font = Theme.BodyFont;

            Panel header = new Panel();
            header.BackColor = Theme.Header;
            header.Bounds = new Rectangle(0, 0, ClientSize.Width, 8);
            Controls.Add(header);

            if (logo != null)
            {
                PictureBox picture = new PictureBox();
                picture.Image = logo;
                picture.SizeMode = PictureBoxSizeMode.Zoom;
                picture.Bounds = new Rectangle(18, 24, 62, 38);
                picture.BackColor = Theme.Paper;
                Controls.Add(picture);
            }

            Label title = new Label();
            title.Text = "WayBack";
            title.Font = new Font("Arial", 16f, FontStyle.Bold);
            title.ForeColor = Theme.Ink;
            title.AutoSize = true;
            title.Location = new Point(92, 22);
            Controls.Add(title);

            Label subtitle = new Label();
            subtitle.Text = "Launcher and bundled game server";
            subtitle.ForeColor = Theme.Muted;
            subtitle.AutoSize = true;
            subtitle.Location = new Point(94, 52);
            Controls.Add(subtitle);

            Label version = new Label();
            version.Text = "Version " + BuildInfo.Version;
            version.AutoSize = true;
            version.Location = new Point(20, 86);
            Controls.Add(version);

            Label built = new Label();
            built.Text = "Built " + BuildInfo.Stamp;
            built.AutoSize = true;
            built.Location = new Point(20, 108);
            Controls.Add(built);

            Label serving = new Label();
            serving.Text = "Serving " + site;
            serving.AutoSize = true;
            serving.Location = new Point(20, 130);
            Controls.Add(serving);

            Label stack = new Label();
            stack.Text = "Apache 2.2 + PHP 5.4 + SQLite, bundled for offline play.";
            stack.ForeColor = Theme.Muted;
            stack.AutoSize = true;
            stack.Location = new Point(20, 158);
            Controls.Add(stack);

            Label legal = new Label();
            legal.Text = "Unofficial fan project. Not affiliated with Roblox Corporation.";
            legal.ForeColor = Theme.Muted;
            legal.Font = Theme.SmallFont;
            legal.AutoSize = true;
            legal.Location = new Point(20, 178);
            Controls.Add(legal);

            ArrowButton close = new ArrowButton();
            close.Text = "Close";
            close.Slant = 14;
            close.Bounds = new Rectangle(254, 194, 126, 32);
            close.Click += new EventHandler(OnClose);
            Controls.Add(close);

            KeyPreview = true;
            KeyDown += new KeyEventHandler(OnKeyDown);
        }

        private void OnClose(object sender, EventArgs e)
        {
            Close();
        }

        private void OnKeyDown(object sender, KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Escape || e.KeyCode == Keys.Enter)
            {
                Close();
            }
        }
    }
}
