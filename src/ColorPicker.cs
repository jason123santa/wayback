using System;
using System.Drawing;
using System.Globalization;
using System.Windows.Forms;

namespace WayBack14
{
    /// <summary>
    /// Owner-drawn grid of the 2014 BrickColor palette. Used by the Player tab
    /// when you click one of the avatar's blocks.
    /// </summary>
    public class BrickPalette : Control
    {
        private const int Columns = 12;
        private const int CellWidth = 28;
        private const int CellHeight = 24;
        private const int Gap = 3;

        private readonly int[] palette = Theme.BrickIds;
        private int selectedId = 24;
        private int hotId = -1;

        public event EventHandler SelectionChanged;
        public event EventHandler HotChanged;
        public event EventHandler Chosen;

        public BrickPalette()
        {
            SetStyle(ControlStyles.AllPaintingInWmPaint
                | ControlStyles.UserPaint
                | ControlStyles.OptimizedDoubleBuffer
                | ControlStyles.ResizeRedraw
                | ControlStyles.StandardClick
                | ControlStyles.StandardDoubleClick, true);
            BackColor = Theme.Paper;
            TabStop = true;

            int rows = (palette.Length + Columns - 1) / Columns;
            Size = new Size(Gap + Columns * (CellWidth + Gap),
                Gap + rows * (CellHeight + Gap));
        }

        public int SelectedId
        {
            get { return selectedId; }
        }

        public int HotId
        {
            get { return hotId; }
        }

        public void Select(int id)
        {
            selectedId = id;
            Invalidate();
            if (SelectionChanged != null)
            {
                SelectionChanged(this, EventArgs.Empty);
            }
        }

        private Rectangle CellRect(int index)
        {
            int column = index % Columns;
            int row = index / Columns;
            return new Rectangle(Gap + column * (CellWidth + Gap),
                Gap + row * (CellHeight + Gap),
                CellWidth, CellHeight);
        }

        private int IndexAt(Point point)
        {
            for (int i = 0; i < palette.Length; i++)
            {
                if (CellRect(i).Contains(point))
                {
                    return i;
                }
            }
            return -1;
        }

        private int IndexOf(int id)
        {
            return Array.IndexOf(palette, id);
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            Graphics g = e.Graphics;
            g.Clear(BackColor);

            int selected = IndexOf(selectedId);
            for (int i = 0; i < palette.Length; i++)
            {
                Rectangle rect = CellRect(i);
                using (SolidBrush brush = new SolidBrush(Theme.Brick(palette[i])))
                {
                    g.FillRectangle(brush, rect);
                }
                using (Pen pen = new Pen(Color.Black, 1f))
                {
                    g.DrawRectangle(pen, rect.X, rect.Y, rect.Width - 1, rect.Height - 1);
                }
                if (i == selected)
                {
                    using (Pen pen = new Pen(Color.Black, 3f))
                    {
                        g.DrawRectangle(pen, rect.X + 1, rect.Y + 1, rect.Width - 3, rect.Height - 3);
                    }
                    using (Pen pen = new Pen(Color.White, 1f))
                    {
                        g.DrawRectangle(pen, rect.X + 3, rect.Y + 3, rect.Width - 7, rect.Height - 7);
                    }
                }
                if (i == hotId)
                {
                    using (Pen pen = new Pen(Theme.Header, 2f))
                    {
                        g.DrawRectangle(pen, rect.X + 1, rect.Y + 1, rect.Width - 3, rect.Height - 3);
                    }
                }
            }

            if (Focused)
            {
                using (Pen pen = new Pen(Theme.Header, 1f))
                {
                    g.DrawRectangle(pen, 0, 0, Width - 1, Height - 1);
                }
            }
        }

        protected override void OnMouseMove(MouseEventArgs e)
        {
            int index = IndexAt(e.Location);
            int id = index >= 0 ? palette[index] : -1;
            if (id != hotId)
            {
                hotId = id;
                Cursor = index >= 0 ? Cursors.Hand : Cursors.Default;
                Invalidate();
                if (HotChanged != null)
                {
                    HotChanged(this, EventArgs.Empty);
                }
            }
            base.OnMouseMove(e);
        }

        protected override void OnMouseLeave(EventArgs e)
        {
            if (hotId != -1)
            {
                hotId = -1;
                Cursor = Cursors.Default;
                Invalidate();
                if (HotChanged != null)
                {
                    HotChanged(this, EventArgs.Empty);
                }
            }
            base.OnMouseLeave(e);
        }

        protected override void OnMouseDown(MouseEventArgs e)
        {
            base.OnMouseDown(e);
            if (e.Button != MouseButtons.Left)
            {
                return;
            }

            Focus();
            int index = IndexAt(e.Location);
            if (index >= 0)
            {
                Select(palette[index]);
            }
        }

        protected override void OnDoubleClick(EventArgs e)
        {
            base.OnDoubleClick(e);
            int index = IndexAt(PointToClient(Cursor.Position));
            if (index >= 0 && Chosen != null)
            {
                Chosen(this, EventArgs.Empty);
            }
        }

        protected override void OnKeyDown(KeyEventArgs e)
        {
            base.OnKeyDown(e);

            int index = IndexOf(selectedId);
            if (index < 0)
            {
                index = 0;
            }

            int next = index;
            if (e.KeyCode == Keys.Left)
            {
                next = index - 1;
            }
            else if (e.KeyCode == Keys.Right)
            {
                next = index + 1;
            }
            else if (e.KeyCode == Keys.Up)
            {
                next = index - Columns;
            }
            else if (e.KeyCode == Keys.Down)
            {
                next = index + Columns;
            }
            else if (e.KeyCode == Keys.Home)
            {
                next = 0;
            }
            else if (e.KeyCode == Keys.End)
            {
                next = palette.Length - 1;
            }
            else
            {
                return;
            }

            if (next < 0)
            {
                next = 0;
            }
            if (next >= palette.Length)
            {
                next = palette.Length - 1;
            }
            e.Handled = true;
            Select(palette[next]);
        }
    }

    /// <summary>
    /// Small modal dialog that lets you pick a BrickColor for one body part,
    /// replace that part with a custom body-part asset, and - for the head and
    /// torso - set the face or clothing assets that go with it.
    /// </summary>
    public class ColorPickerForm : Form
    {
        private readonly BrickPalette palette;
        private readonly Panel preview;
        private readonly Label lblName;
        private readonly TextBox txtAssetId;
        private readonly TextBox txtFaceId;
        private readonly TextBox txtShirtId;
        private readonly TextBox txtPantsId;
        private readonly TextBox txtTshirtId;
        private readonly ArrowButton btnOk;
        private readonly Button btnCancel;
        private readonly AvatarPart part;

        private long assetId;
        private long faceId;
        private long shirtId;
        private long pantsId;
        private long tshirtId;

        public ColorPickerForm(AvatarPart part, int currentId, long currentAssetId,
            long currentFaceId, long currentShirtId, long currentPantsId, long currentTshirtId)
        {
            this.part = part;
            assetId = Positive(currentAssetId);
            faceId = Positive(currentFaceId);
            shirtId = Positive(currentShirtId);
            pantsId = Positive(currentPantsId);
            tshirtId = Positive(currentTshirtId);

            Text = "Edit the " + PartTitle(part).ToLowerInvariant();
            FormBorderStyle = FormBorderStyle.FixedDialog;
            StartPosition = FormStartPosition.CenterParent;
            MaximizeBox = false;
            MinimizeBox = false;
            ShowInTaskbar = false;
            BackColor = Theme.Paper;
            Font = Theme.BodyFont;
            KeyPreview = true;

            palette = new BrickPalette();
            palette.Location = new Point(16, 36);
            palette.Select(currentId);
            palette.SelectionChanged += new EventHandler(OnSelectionChanged);
            palette.HotChanged += new EventHandler(OnSelectionChanged);
            palette.Chosen += new EventHandler(OnAccept);
            Controls.Add(palette);

            Label caption = new Label();
            caption.Text = "Pick a colour, then fill in the optional asset IDs below.";
            caption.AutoSize = true;
            caption.Location = new Point(16, 12);
            caption.ForeColor = Theme.Ink;
            Controls.Add(caption);

            preview = new Panel();
            preview.Bounds = new Rectangle(16, palette.Bottom + 12, 34, 24);
            preview.BorderStyle = BorderStyle.FixedSingle;
            preview.BackColor = Theme.Brick(currentId);
            Controls.Add(preview);

            lblName = new Label();
            lblName.AutoSize = true;
            lblName.Location = new Point(58, palette.Bottom + 17);
            lblName.ForeColor = Theme.Ink;
            Controls.Add(lblName);

            int assetY = palette.Bottom + 44;
            txtAssetId = AddIdField("Custom body-part asset ID:", assetId,
                16, assetY, 130, "0 or blank = default mesh", 156);

            int extraY = assetY + 18 + 24 + 12;
            if (part == AvatarPart.Head)
            {
                txtFaceId = AddIdField("Face asset ID:", faceId,
                    16, extraY, 130, "0 or blank = no face", 156);
            }
            else if (part == AvatarPart.Torso)
            {
                txtShirtId = AddIdField("Shirt ID:", shirtId, 16, extraY, 110, null, 0);
                txtPantsId = AddIdField("Pants ID:", pantsId, 146, extraY, 110, null, 0);
                txtTshirtId = AddIdField("T-shirt ID:", tshirtId, 276, extraY, 110, null, 0);

                Label clothingHint = new Label();
                clothingHint.Text = "0 or blank = not worn";
                clothingHint.AutoSize = true;
                clothingHint.Location = new Point(16, extraY + 46);
                clothingHint.ForeColor = Theme.Muted;
                clothingHint.Font = Theme.SmallFont;
                Controls.Add(clothingHint);
            }

            int buttonsY = extraY + 4;
            if (part == AvatarPart.Head || part == AvatarPart.Torso)
            {
                buttonsY = extraY + 18 + 24 + 16;
            }

            btnCancel = new Button();
            btnCancel.Text = "Cancel";
            btnCancel.Bounds = new Rectangle(16, buttonsY, 84, 34);
            btnCancel.FlatStyle = FlatStyle.Flat;
            btnCancel.BackColor = Theme.Paper;
            btnCancel.ForeColor = Theme.Ink;
            btnCancel.DialogResult = DialogResult.Cancel;
            Controls.Add(btnCancel);

            btnOk = new ArrowButton();
            btnOk.Text = "Apply";
            btnOk.Bounds = new Rectangle(0, buttonsY, 150, 34);
            btnOk.Click += new EventHandler(OnAccept);
            Controls.Add(btnOk);

            CancelButton = btnCancel;
            ClientSize = new Size(16 + palette.Width + 16, buttonsY + 34 + 14);
            btnOk.Left = ClientSize.Width - 16 - btnOk.Width;

            OnSelectionChanged(this, EventArgs.Empty);
        }

        public int SelectedId
        {
            get { return palette.SelectedId; }
        }

        /// <summary>The custom asset id, or 0 to keep the default body part.</summary>
        public long SelectedAssetId
        {
            get { return assetId; }
        }

        /// <summary>The face asset, or 0 for none. Only meaningful for the head.</summary>
        public long SelectedFaceId
        {
            get { return faceId; }
        }

        /// <summary>Shirt/pants/t-shirt asset ids, 0 for none. Torso only.</summary>
        public long SelectedShirtId
        {
            get { return shirtId; }
        }

        public long SelectedPantsId
        {
            get { return pantsId; }
        }

        public long SelectedTshirtId
        {
            get { return tshirtId; }
        }

        private static long Positive(long value)
        {
            return value > 0 ? value : 0;
        }

        private static string PartTitle(AvatarPart part)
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

        /// <summary>Caption, box and optional hint, stacked as one field.</summary>
        private TextBox AddIdField(string caption, long value, int x, int y, int width,
            string hint, int hintX)
        {
            Label label = new Label();
            label.Text = caption;
            label.AutoSize = true;
            label.Location = new Point(x, y);
            label.ForeColor = Theme.Ink;
            Controls.Add(label);

            TextBox box = new TextBox();
            box.Bounds = new Rectangle(x, y + 18, width, 24);
            box.BorderStyle = BorderStyle.FixedSingle;
            // Modern clothing ids are 15 digits; 20 leaves room for anything.
            box.MaxLength = 20;
            box.Text = value > 0 ? value.ToString(CultureInfo.InvariantCulture) : "";
            box.KeyPress += new KeyPressEventHandler(OnAssetKeyPress);
            Controls.Add(box);

            if (hint != null)
            {
                Label hintLabel = new Label();
                hintLabel.Text = hint;
                hintLabel.AutoSize = true;
                hintLabel.Location = new Point(hintX, y + 22);
                hintLabel.ForeColor = Theme.Muted;
                hintLabel.Font = Theme.SmallFont;
                Controls.Add(hintLabel);
            }
            return box;
        }

        private void OnSelectionChanged(object sender, EventArgs e)
        {
            int id = palette.HotId >= 0 ? palette.HotId : palette.SelectedId;
            preview.BackColor = Theme.Brick(id);
            lblName.Text = Theme.BrickName(id) + "  (BrickColor " + id + ")";
        }

        private void OnAssetKeyPress(object sender, KeyPressEventArgs e)
        {
            if (!char.IsControl(e.KeyChar) && !char.IsDigit(e.KeyChar))
            {
                e.Handled = true;
            }
        }

        private void OnAccept(object sender, EventArgs e)
        {
            long value;
            if (!TryReadId(txtAssetId, "body-part asset", "body part", false, out value))
            {
                return;
            }
            assetId = value;

            if (txtFaceId != null)
            {
                if (!TryReadId(txtFaceId, "face asset", "face", false, out value))
                {
                    return;
                }
                faceId = value;
            }

            if (txtShirtId != null)
            {
                if (!TryReadId(txtShirtId, "shirt", "shirt", true, out value))
                {
                    return;
                }
                shirtId = value;
            }
            if (txtPantsId != null)
            {
                if (!TryReadId(txtPantsId, "pants", "pants", true, out value))
                {
                    return;
                }
                pantsId = value;
            }
            if (txtTshirtId != null)
            {
                if (!TryReadId(txtTshirtId, "t-shirt", "t-shirt", true, out value))
                {
                    return;
                }
                tshirtId = value;
            }

            DialogResult = DialogResult.OK;
            Close();
        }

        /// <summary>
        /// Blank means "none" (0); anything else must be a positive id. A hat,
        /// gear, face or body-part id past signed 32-bit cannot be used by the
        /// 2014 client, but clothing can, so allowBig is true for shirts,
        /// pants and t-shirts.
        /// </summary>
        private bool TryReadId(TextBox box, string label, string formatLabel,
            bool allowBig, out long value)
        {
            value = 0;
            string raw = box.Text.Trim();
            if (raw.Length == 0)
            {
                return true;
            }
            if (!long.TryParse(raw, NumberStyles.Integer, CultureInfo.InvariantCulture, out value)
                || value < 0)
            {
                MessageBox.Show(this,
                    "The " + label + " ID must be a positive number, or blank for none.",
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                box.Focus();
                return false;
            }
            if (!allowBig && AvatarRules.IsBig(value))
            {
                MessageBox.Show(this, AvatarRules.NewFormatError(formatLabel),
                    "WayBack", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                box.Focus();
                return false;
            }
            return true;
        }

        protected override void OnKeyDown(KeyEventArgs e)
        {
            base.OnKeyDown(e);
            if (e.KeyCode == Keys.Enter)
            {
                e.Handled = true;
                OnAccept(this, EventArgs.Empty);
            }
        }
    }
}
