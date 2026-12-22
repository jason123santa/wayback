using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Imaging;
using System.IO;
using System.Windows.Forms;

namespace WayBack14
{
    /// <summary>Colours and fonts taken from the mock-ups.</summary>
    public static class Theme
    {
        public static readonly Color Header = Color.FromArgb(0x3F, 0x48, 0xCC);
        public static readonly Color Green = Color.FromArgb(0x22, 0xB1, 0x4C);
        public static readonly Color GreenHot = Color.FromArgb(0x2C, 0xC2, 0x5A);
        public static readonly Color GreenDown = Color.FromArgb(0x19, 0x8C, 0x3B);
        public static readonly Color GreenOff = Color.FromArgb(0x9C, 0xC7, 0xA8);
        public static readonly Color Paper = Color.White;
        public static readonly Color Ink = Color.Black;
        public static readonly Color Muted = Color.FromArgb(0x60, 0x60, 0x60);
        public static readonly Color Grey = Color.FromArgb(0xA3, 0xA2, 0xA5);

        public static readonly Font HeaderFont = new Font("Arial", 16f, FontStyle.Bold);
        public static readonly Font ButtonFont = new Font("Arial", 15f, FontStyle.Bold);
        public static readonly Font SmallButtonFont = new Font("Arial", 10f, FontStyle.Bold);
        public static readonly Font BodyFont = new Font("Microsoft Sans Serif", 9f, FontStyle.Regular);
        public static readonly Font SmallFont = new Font("Microsoft Sans Serif", 8f, FontStyle.Regular);

        /// <summary>
        /// Every BrickColor that existed before 2017, in the order the colour
        /// picker shows them. The 2014 client only knows these ids, so this is
        /// also the set that renders correctly in game.
        /// </summary>
        private static readonly int[] brickIds = new int[]
        {
            1, 2, 3, 5, 6, 9,
            11, 12, 18, 21, 22, 23,
            24, 25, 26, 27, 28, 29,
            36, 37, 38, 39, 40, 41,
            42, 43, 44, 45, 47, 48,
            49, 50, 100, 101, 102, 103,
            104, 105, 106, 107, 108, 110,
            111, 112, 113, 115, 116, 118,
            119, 120, 121, 123, 124, 125,
            126, 127, 128, 131, 133, 134,
            135, 136, 137, 138, 140, 141,
            143, 145, 146, 147, 148, 149,
            150, 151, 153, 154, 157, 158,
            168, 176, 178, 179, 180, 190,
            191, 192, 193, 194, 195, 196,
            198, 199, 200, 208, 209, 210,
            211, 212, 213, 216, 217, 218,
            219, 220, 221, 222, 223, 224,
            225, 226, 232, 268, 1001, 1002,
            1003, 1004, 1005, 1006, 1007, 1008,
            1009, 1010, 1011, 1012, 1013, 1014,
            1015, 1016, 1017, 1018, 1019, 1020,
            1021, 1022, 1023, 1024, 1025, 1026,
            1027, 1028, 1029, 1030, 1031, 1032
        };

        private static readonly string[] brickNames = new string[]
        {
            "White", "Grey", "Light yellow", "Brick yellow", "Light green (Mint)", "Light reddish violet",
            "Pastel Blue", "Light orange brown", "Nougat", "Bright red", "Med. reddish violet", "Bright blue",
            "Bright yellow", "Earth orange", "Black", "Dark grey", "Dark green", "Medium green",
            "Lig. Yellowich orange", "Bright green", "Dark orange", "Light bluish violet", "Transparent", "Tr. Red",
            "Tr. Lg blue", "Tr. Blue", "Tr. Yellow", "Light blue", "Tr. Flu. Reddish orange", "Tr. Green",
            "Tr. Flu. Green", "Phosph. White", "Light red", "Medium red", "Medium blue", "Light grey",
            "Bright violet", "Br. yellowish orange", "Bright orange", "Bright bluish green", "Earth yellow", "Bright bluish violet",
            "Tr. Brown", "Medium bluish violet", "Tr. Medi. reddish violet", "Med. yellowish green", "Med. bluish green", "Light bluish green",
            "Br. yellowish green", "Lig. yellowish green", "Med. yellowish orange", "Br. reddish orange", "Bright reddish violet", "Light orange",
            "Tr. Bright bluish violet", "Gold", "Dark nougat", "Silver", "Neon orange", "Neon green",
            "Sand blue", "Sand violet", "Medium orange", "Sand yellow", "Earth blue", "Earth green",
            "Tr. Flu. Blue", "Sand blue metallic", "Sand violet metallic", "Sand yellow metallic", "Dark grey metallic", "Black metallic",
            "Light grey metallic", "Sand green", "Sand red", "Dark red", "Tr. Flu. Yellow", "Tr. Flu. Red",
            "Gun metallic", "Red flip/flop", "Yellow flip/flop", "Silver flip/flop", "Curry", "Fire Yellow",
            "Flame yellowish orange", "Reddish brown", "Flame reddish orange", "Medium stone grey", "Royal blue", "Dark Royal blue",
            "Bright reddish lilac", "Dark stone grey", "Lemon metalic", "Light stone grey", "Dark Curry", "Faded green",
            "Turquoise", "Light Royal blue", "Medium Royal blue", "Rust", "Brown", "Reddish lilac",
            "Lilac", "Light lilac", "Bright purple", "Light purple", "Light pink", "Light brick yellow",
            "Warm yellowish orange", "Cool yellow", "Dove blue", "Medium lilac", "Institutional white", "Mid gray",
            "Really black", "Really red", "Neon orange", "Alder", "Dusty Rose", "Olive",
            "New Yeller", "Really blue", "Navy blue", "Deep blue", "Cyan", "CGA brown",
            "Magenta", "Pink", "Deep orange", "Teal", "Toothpaste", "Lime green",
            "Camo", "Grime", "Lavender", "Pastel light blue", "Pastel orange", "Pastel violet",
            "Pastel blue-green", "Pastel green", "Pastel yellow", "Pastel brown", "Royal purple", "Hot pink"
        };

        /// <summary>0xRRGGBB for each id above, used for the swatches.</summary>
        private static readonly int[] brickRgb = new int[]
        {
            0xF2F3F3, 0xA1A5A2, 0xF9E999, 0xD7C59A, 0xC2DAB8, 0xE8BAC8,
            0x80BBDB, 0xCB8442, 0xCC8E69, 0xC4281C, 0xC470A0, 0x0D69AC,
            0xF5CD30, 0x624732, 0x1B2A35, 0x6D6E6C, 0x287F47, 0xA1C48C,
            0xF3CF9B, 0x4B974B, 0xA05F35, 0xC1CADE, 0xECECEC, 0xCD544B,
            0xC1DFF0, 0x7BB6E8, 0xF7F18D, 0xB4D2E4, 0xD9856C, 0x84B68D,
            0xF8F184, 0xECE8DE, 0xEEC4B6, 0xDA867A, 0x6E99CA, 0xC7C1B7,
            0x6B327C, 0xE29B40, 0xDA8541, 0x008F9C, 0x685C43, 0x435493,
            0xBFB7B1, 0x6874AC, 0xE5ADC8, 0xC7D23C, 0x55A5AF, 0xB7D7D5,
            0xA4BD47, 0xD9E4A7, 0xE7AC58, 0xD36F4C, 0x923978, 0xEAB892,
            0xA5A5CB, 0xDCBC81, 0xAE7A59, 0x9CA3A8, 0xD5733D, 0xD8DD56,
            0x74869D, 0x877C90, 0xE09864, 0x958A73, 0x203A56, 0x27462D,
            0xCFE2F7, 0x7988A1, 0x958EA3, 0x938767, 0x575857, 0x161D32,
            0xABADAC, 0x789082, 0x957977, 0x7B2E2F, 0xFFF67B, 0xE1A4C2,
            0x756C62, 0x97695B, 0xB48455, 0x898788, 0xD7A94B, 0xF9D62E,
            0xE8AB2D, 0x694028, 0xCF6024, 0xA3A2A5, 0x4667A4, 0x23478B,
            0x8E4285, 0x635F62, 0x828A5D, 0xE5E4DF, 0xB08E44, 0x709578,
            0x79B5B5, 0x9FC3E9, 0x6C81B7, 0x904C2A, 0x7C5C46, 0x96709F,
            0x6B629B, 0xA7A9CE, 0xCD6298, 0xE4ADC8, 0xDC9095, 0xF0D5A0,
            0xEBB87F, 0xFDEA8D, 0x7DBBDD, 0x342B75, 0xF8F8F8, 0xCDCDCD,
            0x111111, 0xFF0000, 0xFFB000, 0xB480FF, 0xA34B4B, 0xC1BE42,
            0xFFFF00, 0x0000FF, 0x002060, 0x2154B9, 0x04AFEC, 0xAA5500,
            0xAA00AA, 0xFF66CC, 0xFFAF00, 0x12EED4, 0x00FFFF, 0x00FF00,
            0x3A7D15, 0x7F8E64, 0x8C5B9F, 0xAFDDFF, 0xFFC9C9, 0xB1A7FF,
            0x9FF3E9, 0xCCFFCC, 0xFFFFCC, 0xFFCC99, 0x6225D1, 0xFF00BF
        };

        public static int[] BrickIds
        {
            get { return (int[])brickIds.Clone(); }
        }

        public static string BrickName(int id)
        {
            int index = Array.IndexOf(brickIds, id);
            return index >= 0 ? brickNames[index] : "Custom colour";
        }

        /// <summary>
        /// BrickColor number to RGB. Numbers outside the classic palette fall
        /// back to medium stone grey.
        /// </summary>
        public static Color Brick(int id)
        {
            int index = Array.IndexOf(brickIds, id);
            if (index < 0)
            {
                return Grey;
            }
            int rgb = brickRgb[index];
            return Color.FromArgb((rgb >> 16) & 0xFF, (rgb >> 8) & 0xFF, rgb & 0xFF);
        }

        /// <summary>
        /// Load the WB14 logo and key out its blue background so it sits on
        /// the header without a visible rectangle around it. The shipped PNG
        /// holds two copies of the logo stacked vertically; the first one is
        /// the one the header uses.
        /// </summary>
        public static Bitmap LoadLogo(string path)
        {
            if (path == null || !File.Exists(path))
            {
                return null;
            }
            try
            {
                using (Bitmap source = new Bitmap(path))
                {
                    Rectangle box = FindFirstLogo(source);
                    Bitmap result = new Bitmap(box.Width, box.Height, PixelFormat.Format32bppArgb);
                    for (int y = 0; y < box.Height; y++)
                    {
                        for (int x = 0; x < box.Width; x++)
                        {
                            Color pixel = source.GetPixel(box.X + x, box.Y + y);
                            if (IsLogoBackground(pixel))
                            {
                                result.SetPixel(x, y, Color.Transparent);
                            }
                            else
                            {
                                result.SetPixel(x, y, pixel);
                            }
                        }
                    }
                    return result;
                }
            }
            catch
            {
                return null;
            }
        }

        private static Rectangle FindFirstLogo(Bitmap source)
        {
            int firstRow = -1;
            int lastRow = source.Height - 1;
            for (int y = 0; y < source.Height; y++)
            {
                if (RowHasLogo(source, y))
                {
                    if (firstRow < 0)
                    {
                        firstRow = y;
                    }
                }
                else if (firstRow >= 0)
                {
                    lastRow = y - 1;
                    break;
                }
            }
            if (firstRow < 0)
            {
                return new Rectangle(0, 0, source.Width, source.Height);
            }

            int left = source.Width - 1;
            int right = 0;
            for (int y = firstRow; y <= lastRow; y++)
            {
                for (int x = 0; x < source.Width; x++)
                {
                    if (!IsLogoBackground(source.GetPixel(x, y)))
                    {
                        if (x < left)
                        {
                            left = x;
                        }
                        if (x > right)
                        {
                            right = x;
                        }
                    }
                }
            }

            if (right <= left)
            {
                return new Rectangle(0, firstRow, source.Width, lastRow - firstRow + 1);
            }
            return new Rectangle(left, firstRow, right - left + 1, lastRow - firstRow + 1);
        }

        private static bool RowHasLogo(Bitmap source, int y)
        {
            for (int x = 0; x < source.Width; x++)
            {
                if (!IsLogoBackground(source.GetPixel(x, y)))
                {
                    return true;
                }
            }
            return false;
        }

        private static bool IsLogoBackground(Color pixel)
        {
            return pixel.B > 90 && pixel.B - pixel.R > 45 && pixel.B - pixel.G > 35;
        }
    }

    /// <summary>
    /// The green arrow buttons from the mock-up: a flat green trapezoid with a
    /// slanted edge and a bold white label. <see cref="Flip"/> mirrors the
    /// slant so the tip can point the other way.
    /// </summary>
    public class ArrowButton : Control
    {
        private bool hot;
        private bool pressed;
        private int slant = 18;
        private bool flip;

        public ArrowButton()
        {
            SetStyle(ControlStyles.AllPaintingInWmPaint
                | ControlStyles.UserPaint
                | ControlStyles.OptimizedDoubleBuffer
                | ControlStyles.ResizeRedraw
                | ControlStyles.SupportsTransparentBackColor, true);
            BackColor = Color.Transparent;
            Cursor = Cursors.Hand;
            Font = Theme.ButtonFont;
            ForeColor = Color.White;
            Size = new Size(196, 40);
            TabStop = false;
        }

        public int Slant
        {
            get { return slant; }
            set
            {
                slant = value;
                Invalidate();
            }
        }

        /// <summary>Mirror the button: the slanted tip moves to the left.</summary>
        public bool Flip
        {
            get { return flip; }
            set
            {
                flip = value;
                Invalidate();
            }
        }

        protected override void OnMouseEnter(EventArgs e)
        {
            hot = true;
            Invalidate();
            base.OnMouseEnter(e);
        }

        protected override void OnMouseLeave(EventArgs e)
        {
            hot = false;
            pressed = false;
            Invalidate();
            base.OnMouseLeave(e);
        }

        protected override void OnMouseDown(MouseEventArgs e)
        {
            if (e.Button == MouseButtons.Left)
            {
                pressed = true;
                Invalidate();
            }
            base.OnMouseDown(e);
        }

        protected override void OnMouseUp(MouseEventArgs e)
        {
            pressed = false;
            Invalidate();
            base.OnMouseUp(e);
        }

        protected override void OnEnabledChanged(EventArgs e)
        {
            Cursor = Enabled ? Cursors.Hand : Cursors.Default;
            Invalidate();
            base.OnEnabledChanged(e);
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            Graphics g = e.Graphics;
            g.Clear(Parent == null ? Theme.Paper : Parent.BackColor);
            g.SmoothingMode = SmoothingMode.None;

            Color fill;
            if (!Enabled)
            {
                fill = Theme.GreenOff;
            }
            else if (pressed)
            {
                fill = Theme.GreenDown;
            }
            else if (hot)
            {
                fill = Theme.GreenHot;
            }
            else
            {
                fill = Theme.Green;
            }

            Point[] points;
            if (flip)
            {
                points = new Point[]
                {
                    new Point(slant, 0),
                    new Point(Width - 1, 0),
                    new Point(Width - 1, Height - 1),
                    new Point(0, Height - 1),
                };
            }
            else
            {
                points = new Point[]
                {
                    new Point(0, 0),
                    new Point(Width - 1, 0),
                    new Point(Width - 1 - slant, Height - 1),
                    new Point(0, Height - 1),
                };
            }

            using (SolidBrush brush = new SolidBrush(fill))
            {
                g.FillPolygon(brush, points);
            }

            Rectangle textRect = flip
                ? new Rectangle(slant + 8, 0, Width - slant - 16, Height)
                : new Rectangle(12, 0, Width - slant - 16, Height);
            TextRenderer.DrawText(g, Text, Font, textRect, ForeColor,
                TextFormatFlags.Left | TextFormatFlags.VerticalCenter
                | TextFormatFlags.EndEllipsis | TextFormatFlags.NoPadding);
        }
    }

    /// <summary>The six blocks the Player tab lets you recolour.</summary>
    public enum AvatarPart
    {
        Head = 0,
        Torso = 1,
        LeftArm = 2,
        RightArm = 3,
        LeftLeg = 4,
        RightLeg = 5
    }

    public class AvatarPartEventArgs : EventArgs
    {
        private readonly AvatarPart part;

        public AvatarPartEventArgs(AvatarPart part)
        {
            this.part = part;
        }

        public AvatarPart Part
        {
            get { return part; }
        }
    }

    /// <summary>
    /// The blocky R6 avatar on the Player tab. Each block is clickable; the
    /// launcher opens the colour picker for the part that was clicked.
    /// </summary>
    public class AvatarPanel : Control
    {
        // Order matches AvatarPart: head, torso, left arm, right arm,
        // left leg, right leg.
        private readonly int[] ids = new int[] { 24, 194, 24, 24, 37, 37 };
        private int hot = -1;

        public event EventHandler PartClicked;

        public AvatarPanel()
        {
            SetStyle(ControlStyles.AllPaintingInWmPaint
                | ControlStyles.UserPaint
                | ControlStyles.OptimizedDoubleBuffer
                | ControlStyles.ResizeRedraw, true);
            BackColor = Theme.Paper;
        }

        public void SetColors(int headId, int torsoId, int leftArmId, int rightArmId, int leftLegId, int rightLegId)
        {
            ids[(int)AvatarPart.Head] = headId;
            ids[(int)AvatarPart.Torso] = torsoId;
            ids[(int)AvatarPart.LeftArm] = leftArmId;
            ids[(int)AvatarPart.RightArm] = rightArmId;
            ids[(int)AvatarPart.LeftLeg] = leftLegId;
            ids[(int)AvatarPart.RightLeg] = rightLegId;
            Invalidate();
        }

        public int GetColor(AvatarPart part)
        {
            return ids[(int)part];
        }

        public void SetPartColor(AvatarPart part, int id)
        {
            ids[(int)part] = id;
            Invalidate();
        }

        /// <summary>Where each block sits, in the same order as AvatarPart.</summary>
        private Rectangle[] PartRects()
        {
            const int gap = 4;
            const int headW = 50;
            const int headH = 50;
            const int torsoW = 80;
            const int torsoH = 100;
            const int armW = 31;
            const int armH = 100;
            const int legW = 36;
            const int legH = 100;

            int totalW = armW + gap + torsoW + gap + armW;
            int totalH = headH + gap + torsoH + gap + legH;
            int ox = (Width - totalW) / 2;
            int oy = (Height - totalH) / 2;
            if (ox < 4)
            {
                ox = 4;
            }
            if (oy < 4)
            {
                oy = 4;
            }

            Rectangle torsoRect = new Rectangle(ox + armW + gap, oy + headH + gap, torsoW, torsoH);
            return new Rectangle[]
            {
                new Rectangle(ox + (totalW - headW) / 2, oy, headW, headH),
                torsoRect,
                new Rectangle(ox, torsoRect.Y, armW, armH),
                new Rectangle(ox + armW + gap + torsoW + gap, torsoRect.Y, armW, armH),
                new Rectangle(torsoRect.X + 2, torsoRect.Bottom + gap, legW, legH),
                new Rectangle(torsoRect.Right - 2 - legW, torsoRect.Bottom + gap, legW, legH)
            };
        }

        private int PartAt(Point point)
        {
            Rectangle[] rects = PartRects();
            for (int i = 0; i < rects.Length; i++)
            {
                if (rects[i].Contains(point))
                {
                    return i;
                }
            }
            return -1;
        }

        protected override void OnMouseMove(MouseEventArgs e)
        {
            int part = PartAt(e.Location);
            if (part != hot)
            {
                hot = part;
                Cursor = part >= 0 ? Cursors.Hand : Cursors.Default;
                Invalidate();
            }
            base.OnMouseMove(e);
        }

        protected override void OnMouseLeave(EventArgs e)
        {
            if (hot != -1)
            {
                hot = -1;
                Cursor = Cursors.Default;
                Invalidate();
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

            int part = PartAt(e.Location);
            if (part >= 0 && PartClicked != null)
            {
                PartClicked(this, new AvatarPartEventArgs((AvatarPart)part));
            }
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            Graphics g = e.Graphics;
            g.Clear(BackColor);

            Rectangle[] rects = PartRects();
            for (int i = 0; i < rects.Length; i++)
            {
                DrawPart(g, rects[i], Theme.Brick(ids[i]), i == hot);
            }
        }

        private static void DrawPart(Graphics g, Rectangle rect, Color color, bool hot)
        {
            using (SolidBrush brush = new SolidBrush(color))
            {
                g.FillRectangle(brush, rect);
            }
            using (Pen pen = new Pen(Color.Black, 2f))
            {
                g.DrawRectangle(pen, rect.X, rect.Y, rect.Width - 1, rect.Height - 1);
            }
            if (hot)
            {
                // Two rings so the highlight shows on both light and dark parts.
                using (Pen outer = new Pen(Theme.Header, 3f))
                {
                    g.DrawRectangle(outer, rect.X + 2, rect.Y + 2, rect.Width - 5, rect.Height - 5);
                }
                using (Pen inner = new Pen(Color.White, 1f))
                {
                    g.DrawRectangle(inner, rect.X + 4, rect.Y + 4, rect.Width - 9, rect.Height - 9);
                }
            }
        }
    }

    /// <summary>
    /// The box next to the green buttons. Shows the map picture when one sits
    /// next to the place file, otherwise explains how to add one.
    /// </summary>
    public class PreviewPanel : Control
    {
        private Image image;
        private string caption = "";

        public PreviewPanel()
        {
            SetStyle(ControlStyles.AllPaintingInWmPaint
                | ControlStyles.UserPaint
                | ControlStyles.OptimizedDoubleBuffer
                | ControlStyles.ResizeRedraw, true);
            BackColor = Theme.Paper;
        }

        public void ShowMap(string mapPath, string previewPath)
        {
            if (image != null)
            {
                image.Dispose();
                image = null;
            }

            string fileName = mapPath == null ? "" : Path.GetFileName(mapPath);
            caption = "Game pic for \"" + fileName + "\"\n"
                + "(if present as a .png or a .jpg/.jpeg in the same folder)";

            if (previewPath != null && previewPath.Length > 0)
            {
                try
                {
                    using (Image source = Image.FromFile(previewPath))
                    {
                        image = new Bitmap(source);
                    }
                }
                catch
                {
                    image = null;
                }
            }
            Invalidate();
        }

        public void ShowNotice(string text)
        {
            if (image != null)
            {
                image.Dispose();
                image = null;
            }
            caption = text;
            Invalidate();
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            Graphics g = e.Graphics;
            g.Clear(BackColor);

            using (Pen border = new Pen(Color.Black, 1f))
            {
                g.DrawRectangle(border, 0, 0, Width - 1, Height - 1);
            }

            if (image != null)
            {
                Rectangle inner = new Rectangle(6, 6, Width - 12, Height - 12);
                if (inner.Width > 0 && inner.Height > 0)
                {
                    float scaleX = (float)inner.Width / image.Width;
                    float scaleY = (float)inner.Height / image.Height;
                    float scale = Math.Min(scaleX, scaleY);
                    int w = Math.Max(1, (int)(image.Width * scale));
                    int h = Math.Max(1, (int)(image.Height * scale));
                    int x = inner.X + (inner.Width - w) / 2;
                    int y = inner.Y + (inner.Height - h) / 2;
                    g.InterpolationMode = InterpolationMode.HighQualityBilinear;
                    g.DrawImage(image, new Rectangle(x, y, w, h));
                }
                return;
            }

            Rectangle textRect = new Rectangle(8, 8, Width - 16, Height - 16);
            TextRenderer.DrawText(g, caption, Theme.BodyFont, textRect, Theme.Ink,
                TextFormatFlags.Left | TextFormatFlags.Top | TextFormatFlags.WordBreak);
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing && image != null)
            {
                image.Dispose();
                image = null;
            }
            base.Dispose(disposing);
        }
    }

    /// <summary>
    /// Rules for asset ids that the 2014 client cannot use.
    ///
    /// The site and the launcher both check this. Ids past signed 32-bit are
    /// "new format": fine for shirts, pants and t-shirts, but a hat, gear,
    /// face or body-part mesh saved that way simply does not exist in a
    /// pre-2018 client.
    /// </summary>
    public static class AvatarRules
    {
        public const long MaxOldId = 2147483647L;

        public static bool IsBig(long id)
        {
            return id > MaxOldId;
        }

        public static string NewFormatError(string label)
        {
            return "This " + label
                + " only comes in the new format which isn't supported by Roblox clients prior to 2018.";
        }
    }

    /// <summary>Small modal prompt used by "Save avatar as...".</summary>
    public class NamePromptForm : Form
    {
        private readonly TextBox box;

        public NamePromptForm(string title, string caption, string initial)
        {
            Text = title;
            FormBorderStyle = FormBorderStyle.FixedDialog;
            StartPosition = FormStartPosition.CenterParent;
            MaximizeBox = false;
            MinimizeBox = false;
            ShowInTaskbar = false;
            BackColor = Theme.Paper;
            Font = Theme.BodyFont;
            ClientSize = new Size(360, 126);

            Label label = new Label();
            label.Text = caption;
            label.AutoSize = false;
            label.Bounds = new Rectangle(14, 12, 332, 20);
            label.ForeColor = Theme.Ink;
            Controls.Add(label);

            box = new TextBox();
            box.Bounds = new Rectangle(14, 36, 332, 24);
            box.BorderStyle = BorderStyle.FixedSingle;
            box.Text = initial == null ? "" : initial;
            Controls.Add(box);

            Button cancel = new Button();
            cancel.Text = "Cancel";
            cancel.Bounds = new Rectangle(14, 76, 84, 32);
            cancel.FlatStyle = FlatStyle.Flat;
            cancel.BackColor = Theme.Paper;
            cancel.ForeColor = Theme.Ink;
            cancel.DialogResult = DialogResult.Cancel;
            Controls.Add(cancel);

            Button ok = new Button();
            ok.Text = "Save";
            ok.Bounds = new Rectangle(246, 76, 100, 32);
            ok.FlatStyle = FlatStyle.Flat;
            ok.BackColor = Theme.Green;
            ok.ForeColor = Color.White;
            ok.Font = Theme.SmallButtonFont;
            ok.DialogResult = DialogResult.OK;
            Controls.Add(ok);

            AcceptButton = ok;
            CancelButton = cancel;
            box.SelectAll();
        }

        public string Value
        {
            get { return box.Text.Trim(); }
        }

        /// <summary>True and a non-empty name when the user pressed Save.</summary>
        public static bool Ask(IWin32Window owner, string title, string caption,
            string initial, out string value)
        {
            value = "";
            using (NamePromptForm form = new NamePromptForm(title, caption, initial))
            {
                if (form.ShowDialog(owner) != DialogResult.OK)
                {
                    return false;
                }
                value = form.Value;
                return value.Length > 0;
            }
        }
    }
}

