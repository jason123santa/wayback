using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Windows.Forms;

namespace WayBack14
{
    /// <summary>
    /// The saved-avatar folder, as the Player tab sees it.
    ///
    /// current.ini is the live avatar and is not listed. Every other .ini is a
    /// saved avatar, and every .json is a Kanvas export that can be imported
    /// (the import copies its values into current.ini). Loading either makes it
    /// live, which is why the caller refreshes the status afterwards.
    /// </summary>
    public class AvatarDialog : Form
    {
        private readonly ApiClient api;
        private readonly string folder;
        private readonly ListBox list;
        private readonly Label lblInfo;

        /// <summary>True when an avatar was loaded, so the caller should refresh.</summary>
        public bool AvatarChanged;

        public AvatarDialog(ApiClient api, string folder)
        {
            this.api = api;
            this.folder = folder;

            Text = "Saved avatars";
            FormBorderStyle = FormBorderStyle.FixedDialog;
            StartPosition = FormStartPosition.CenterParent;
            MaximizeBox = false;
            MinimizeBox = false;
            ShowInTaskbar = false;
            BackColor = Theme.Paper;
            Font = Theme.BodyFont;
            ClientSize = new Size(460, 334);

            Label caption = new Label();
            caption.Text = "Load an avatar, or save the current one under a new name.";
            caption.AutoSize = false;
            caption.Bounds = new Rectangle(14, 10, 432, 20);
            caption.ForeColor = Theme.Ink;
            Controls.Add(caption);

            list = new ListBox();
            list.Bounds = new Rectangle(14, 36, 432, 178);
            list.BorderStyle = BorderStyle.FixedSingle;
            list.IntegralHeight = false;
            list.Font = Theme.BodyFont;
            list.DoubleClick += new EventHandler(OnLoad);
            Controls.Add(list);

            Label lblFolder = new Label();
            lblFolder.AutoSize = false;
            lblFolder.Bounds = new Rectangle(14, 220, 432, 30);
            lblFolder.ForeColor = Theme.Muted;
            lblFolder.Font = Theme.SmallFont;
            lblFolder.Text = folder;
            Controls.Add(lblFolder);

            lblInfo = new Label();
            lblInfo.AutoSize = false;
            lblInfo.Bounds = new Rectangle(14, 252, 432, 26);
            lblInfo.ForeColor = Theme.Muted;
            lblInfo.Font = Theme.SmallFont;
            Controls.Add(lblInfo);

            Button btnOpen = MakeButton("Open folder", 14, 290, 110);
            btnOpen.Click += new EventHandler(OnOpenFolder);
            Controls.Add(btnOpen);

            Button btnSave = MakeButton("Save as...", 132, 290, 110);
            btnSave.Click += new EventHandler(OnSaveAs);
            Controls.Add(btnSave);

            Button btnLoad = MakeButton("Load", 250, 290, 90);
            btnLoad.Click += new EventHandler(OnLoad);
            Controls.Add(btnLoad);

            Button btnClose = MakeButton("Close", 348, 290, 98);
            btnClose.DialogResult = DialogResult.Cancel;
            Controls.Add(btnClose);

            CancelButton = btnClose;
            RefreshList();
        }

        private static Button MakeButton(string text, int x, int y, int width)
        {
            Button button = new Button();
            button.Text = text;
            button.Bounds = new Rectangle(x, y, width, 30);
            button.FlatStyle = FlatStyle.Flat;
            button.BackColor = Theme.Paper;
            button.ForeColor = Theme.Ink;
            button.Font = Theme.SmallButtonFont;
            return button;
        }

        private void RefreshList()
        {
            string selected = list.SelectedItem as string;
            list.Items.Clear();
            try
            {
                Dictionary<string, object> result = api.Call("avatar",
                    new string[] { "sub" }, new string[] { "list" });
                foreach (string file in ApiClient.Strings(result, "avatars"))
                {
                    list.Items.Add(file);
                }
            }
            catch (Exception ex)
            {
                lblInfo.Text = ex.Message;
            }

            if (selected != null)
            {
                int index = list.Items.IndexOf(selected);
                if (index >= 0)
                {
                    list.SelectedIndex = index;
                }
            }
            if (list.SelectedIndex < 0 && list.Items.Count > 0)
            {
                list.SelectedIndex = 0;
            }
            if (list.Items.Count == 0)
            {
                lblInfo.Text = "No saved avatars yet. Use \"Save as...\" to make one.";
            }
        }

        private void OnOpenFolder(object sender, EventArgs e)
        {
            try
            {
                if (!Directory.Exists(folder))
                {
                    Directory.CreateDirectory(folder);
                }
                PlatformID p = Environment.OSVersion.Platform;
                bool win = p != PlatformID.Unix && p != PlatformID.MacOSX && (int)p != 128;
                if (win)
                {
                    Process.Start(folder);
                }
                else
                {
                    try { Process.Start("xdg-open", folder); }
                    catch { Process.Start("gio", "open " + folder); }
                }
            }
            catch (Exception ex)
            {
                MessageBox.Show(this, "Could not open the folder.\n\n" + ex.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
        }

        private void OnLoad(object sender, EventArgs e)
        {
            string file = list.SelectedItem as string;
            if (file == null)
            {
                lblInfo.Text = "Pick an avatar file first.";
                return;
            }

            Cursor previous = Cursor;
            Cursor = Cursors.WaitCursor;
            try
            {
                Dictionary<string, object> result = api.Call("avatar",
                    new string[] { "sub", "file" },
                    new string[] { "load", file });

                AvatarChanged = true;

                List<string> warnings = ApiClient.Strings(result, "warnings");
                if (warnings.Count > 0)
                {
                    MessageBox.Show(this,
                        "Loaded " + file + " with warnings:\n\n" + string.Join("\n", warnings.ToArray()),
                        "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                }
                lblInfo.Text = "Loaded " + file + ". It is the live avatar now.";
            }
            catch (Exception ex)
            {
                MessageBox.Show(this, "Could not load that avatar.\n\n" + ex.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
            finally
            {
                Cursor = previous;
            }
        }

        private void OnSaveAs(object sender, EventArgs e)
        {
            string name;
            if (!NamePromptForm.Ask(this, "Save avatar as",
                "Name for this avatar:", "", out name))
            {
                return;
            }

            Cursor previous = Cursor;
            Cursor = Cursors.WaitCursor;
            try
            {
                Dictionary<string, object> result = api.Call("avatar",
                    new string[] { "sub", "name" },
                    new string[] { "save", name });

                string file = ApiClient.Str(result, "file", name + ".ini");
                lblInfo.Text = "Saved " + file + ".";
                RefreshList();

                int index = list.Items.IndexOf(file);
                if (index >= 0)
                {
                    list.SelectedIndex = index;
                }
            }
            catch (Exception ex)
            {
                MessageBox.Show(this, "Could not save the avatar.\n\n" + ex.Message,
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
            finally
            {
                Cursor = previous;
            }
        }
    }
}
