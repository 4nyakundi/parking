using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Imaging;
using System.Drawing.Text;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace MombasaMallParking
{
    internal sealed class LauncherConfig
    {
        public string XamppPath = @"C:\xampp";
        public string AppUrl = "http://localhost/parking/guard/";
        public string HealthUrl = "http://localhost/parking/api/health.php";
        public int ApachePort = 80;
        public int MySqlPort = 3306;
        public string WindowMode = "app"; // "app" (Edge/Chrome standalone window) or "browser"
        public int StartupTimeoutSeconds = 25;

        public static LauncherConfig Load()
        {
            var cfg = new LauncherConfig();
            try
            {
                string exeDir = AppDomain.CurrentDomain.BaseDirectory;
                string iniPath = Path.Combine(exeDir, "launcher.config.ini");
                if (!File.Exists(iniPath))
                {
                    return cfg;
                }

                foreach (string rawLine in File.ReadAllLines(iniPath))
                {
                    string line = rawLine.Trim();
                    if (line.Length == 0 || line.StartsWith(";") || line.StartsWith("#"))
                    {
                        continue;
                    }

                    int idx = line.IndexOf('=');
                    if (idx <= 0)
                    {
                        continue;
                    }

                    string key = line.Substring(0, idx).Trim();
                    string val = line.Substring(idx + 1).Trim();
                    if (val.Length == 0)
                    {
                        continue;
                    }

                    switch (key.ToLowerInvariant())
                    {
                        case "xampppath":
                            cfg.XamppPath = val.TrimEnd('\\');
                            break;
                        case "appurl":
                            cfg.AppUrl = val;
                            break;
                        case "healthurl":
                            cfg.HealthUrl = val;
                            break;
                        case "apacheport":
                            int ap;
                            if (int.TryParse(val, out ap) && ap > 0 && ap <= 65535) cfg.ApachePort = ap;
                            break;
                        case "mysqlport":
                            int mp;
                            if (int.TryParse(val, out mp) && mp > 0 && mp <= 65535) cfg.MySqlPort = mp;
                            break;
                        case "windowmode":
                            cfg.WindowMode = val.ToLowerInvariant();
                            break;
                        case "startuptimeoutseconds":
                            int timeout;
                            if (int.TryParse(val, out timeout) && timeout >= 5 && timeout <= 120) cfg.StartupTimeoutSeconds = timeout;
                            break;
                    }
                }
            }
            catch
            {
                // Fall back cleanly to built-in defaults
            }

            return cfg;
        }
    }

    internal sealed class SplashForm : Form
    {
        private const int CS_DROPSHADOW = 0x00020000;
        private const int WM_NCHITTEST = 0x0084;
        private const int HTCLIENT = 1;
        private const int HTCAPTION = 2;

        private readonly LauncherConfig _config;
        private readonly bool _previewOnly;
        private readonly string _capturePath;

        private Image _logoWordmark;
        private Image _logoIcon;

        private readonly System.Windows.Forms.Timer _animTimer;
        private float _displayProgress = 0f;
        private float _targetProgress = 6f;
        private float _shimmerPhase = 0f;

        private string _headlineText = "Loading application...";
        private string _detailText = "Initializing Mombasa Mall Basement Parking...";
        private bool _hasError = false;
        private string _errorMessage = string.Empty;
        private bool _closingSmoothly = false;
        private bool _capturedScreenshot = false;

        private RectangleF _footerLinkRect = RectangleF.Empty;
        private bool _hoveringFooterLink = false;

        private readonly Button _retryButton;
        private readonly Button _closeButton;
        private readonly float _dpiScale;

        public SplashForm(LauncherConfig config, bool previewOnly, string capturePath)
        {
            _config = config;
            _previewOnly = previewOnly;
            _capturePath = capturePath;

            using (Graphics g = CreateGraphics())
            {
                _dpiScale = Math.Max(1.0f, g.DpiX / 96.0f);
            }

            Text = "Mombasa Mall Basement Parking";
            FormBorderStyle = FormBorderStyle.None;
            StartPosition = FormStartPosition.CenterScreen;
            ShowInTaskbar = true;
            TopMost = true;
            BackColor = Color.White;
            DoubleBuffered = true;
            ClientSize = new Size(S(560), S(336));
            Opacity = _previewOnly ? 1.0 : 0.0;

            LoadEmbeddedAssets();
            ApplyRoundedRegion();

            _retryButton = new Button
            {
                Text = "Retry",
                Visible = false,
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(17, 111, 199),
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                Size = new Size(S(96), S(32)),
                Cursor = Cursors.Hand
            };
            _retryButton.FlatAppearance.BorderSize = 0;
            _retryButton.Click += delegate { RestartStartup(); };

            _closeButton = new Button
            {
                Text = "Close",
                Visible = false,
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(241, 245, 249),
                ForeColor = Color.FromArgb(13, 43, 78),
                Font = new Font("Segoe UI", 9.5f, FontStyle.Regular),
                Size = new Size(S(88), S(32)),
                Cursor = Cursors.Hand
            };
            _closeButton.FlatAppearance.BorderColor = Color.FromArgb(176, 207, 236);
            _closeButton.FlatAppearance.BorderSize = 1;
            _closeButton.Click += delegate { Close(); };

            Controls.Add(_retryButton);
            Controls.Add(_closeButton);
            PositionErrorButtons();

            _animTimer = new System.Windows.Forms.Timer { Interval = 16 };
            _animTimer.Tick += OnAnimTick;
            _animTimer.Start();

            Shown += OnSplashShown;
            MouseMove += OnSplashMouseMove;
            MouseClick += OnSplashMouseClick;
        }

        private int S(int px)
        {
            return (int)Math.Round(px * _dpiScale);
        }

        private float Sf(float px)
        {
            return px * _dpiScale;
        }

        protected override CreateParams CreateParams
        {
            get
            {
                CreateParams cp = base.CreateParams;
                cp.ClassStyle |= CS_DROPSHADOW;
                return cp;
            }
        }

        protected override void WndProc(ref Message m)
        {
            if (m.Msg == WM_NCHITTEST && !_hoveringFooterLink)
            {
                Point pt = PointToClient(new Point(m.LParam.ToInt32()));
                if (!_footerLinkRect.Contains(pt) && !_retryButton.Visible)
                {
                    m.Result = (IntPtr)HTCAPTION;
                    return;
                }
            }
            base.WndProc(ref m);
        }

        private void ApplyRoundedRegion()
        {
            int radius = S(14);
            using (GraphicsPath path = CreateRoundedRectPath(new Rectangle(0, 0, Width, Height), radius))
            {
                Region = new Region(path);
            }
        }

        private void PositionErrorButtons()
        {
            int y = Height - S(88);
            int rightEdge = Width - S(36);
            _closeButton.Location = new Point(rightEdge - _closeButton.Width, y);
            _retryButton.Location = new Point(_closeButton.Left - S(10) - _retryButton.Width, y);
        }

        private void LoadEmbeddedAssets()
        {
            Assembly asm = Assembly.GetExecutingAssembly();

            try
            {
                using (Stream s = asm.GetManifestResourceStream("MombasaMallParking.app.ico"))
                {
                    if (s != null) Icon = new Icon(s);
                }
            }
            catch { }

            _logoWordmark = LoadResourceImage(asm, "MombasaMallParking.logo-wordmark.png")
                ?? LoadDiskImage(@"assets\img\logo-wordmark.png");

            _logoIcon = LoadResourceImage(asm, "MombasaMallParking.logo-icon.png")
                ?? LoadDiskImage(@"assets\img\logo-icon.png");
        }

        private static Image LoadResourceImage(Assembly asm, string name)
        {
            try
            {
                using (Stream s = asm.GetManifestResourceStream(name))
                {
                    if (s == null) return null;
                    using (var ms = new MemoryStream())
                    {
                        s.CopyTo(ms);
                        ms.Position = 0;
                        return Image.FromStream(ms);
                    }
                }
            }
            catch
            {
                return null;
            }
        }

        private static Image LoadDiskImage(string relativePath)
        {
            try
            {
                string baseDir = AppDomain.CurrentDomain.BaseDirectory;
                string[] candidates =
                {
                    Path.Combine(baseDir, relativePath),
                    Path.Combine(baseDir, "..", relativePath)
                };
                foreach (string c in candidates)
                {
                    if (File.Exists(c))
                    {
                        using (var fs = new FileStream(c, FileMode.Open, FileAccess.Read, FileShare.ReadWrite))
                        using (var ms = new MemoryStream())
                        {
                            fs.CopyTo(ms);
                            ms.Position = 0;
                            return Image.FromStream(ms);
                        }
                    }
                }
            }
            catch { }
            return null;
        }

        private void OnSplashShown(object sender, EventArgs e)
        {
            if (_previewOnly)
            {
                _displayProgress = 64f;
                _targetProgress = 64f;
                _shimmerPhase = 0.55f;
                _headlineText = "Loading application...";
                _detailText = "Starting web server and verifying database...";
                Invalidate();

                if (!string.IsNullOrEmpty(_capturePath))
                {
                    var captureTimer = new System.Windows.Forms.Timer { Interval = 250 };
                    captureTimer.Tick += delegate
                    {
                        captureTimer.Stop();
                        captureTimer.Dispose();
                        CaptureSplashToFile(_capturePath);
                        Close();
                    };
                    captureTimer.Start();
                }
                return;
            }

            StartStartupPipeline();
        }

        private void CaptureSplashToFile(string path)
        {
            if (_capturedScreenshot) return;
            _capturedScreenshot = true;
            try
            {
                string dir = Path.GetDirectoryName(path);
                if (!string.IsNullOrEmpty(dir) && !Directory.Exists(dir))
                {
                    Directory.CreateDirectory(dir);
                }
                using (var bmp = new Bitmap(Width, Height, PixelFormat.Format32bppArgb))
                {
                    DrawToBitmap(bmp, new Rectangle(0, 0, Width, Height));
                    bmp.Save(path, ImageFormat.Png);
                }
            }
            catch { }
        }

        private void RestartStartup()
        {
            _hasError = false;
            _errorMessage = string.Empty;
            _retryButton.Visible = false;
            _closeButton.Visible = false;
            _displayProgress = 0f;
            _targetProgress = 8f;
            _headlineText = "Loading application...";
            _detailText = "Retrying service startup...";
            Invalidate();
            StartStartupPipeline();
        }

        private void OnAnimTick(object sender, EventArgs e)
        {
            bool dirty = false;

            if (!_closingSmoothly && Opacity < 1.0)
            {
                Opacity = Math.Min(1.0, Opacity + 0.08);
            }
            else if (_closingSmoothly)
            {
                Opacity = Math.Max(0.0, Opacity - 0.09);
                if (Opacity <= 0.01)
                {
                    _animTimer.Stop();
                    Close();
                    return;
                }
            }

            if (!_hasError)
            {
                float diff = _targetProgress - _displayProgress;
                if (Math.Abs(diff) > 0.08f)
                {
                    float step = Math.Max(0.45f, diff * 0.14f);
                    _displayProgress = Math.Min(_targetProgress, _displayProgress + step);
                    dirty = true;
                }
                else if (_displayProgress < _targetProgress)
                {
                    _displayProgress = _targetProgress;
                    dirty = true;
                }

                _shimmerPhase += 0.025f;
                if (_shimmerPhase > 1.6f) _shimmerPhase = -0.4f;
                dirty = true;
            }

            if (dirty)
            {
                Invalidate();
            }
        }

        private void UpdateStage(float targetPercent, string detail)
        {
            if (IsDisposed) return;
            if (InvokeRequired)
            {
                BeginInvoke((Action)(() => UpdateStage(targetPercent, detail)));
                return;
            }

            _targetProgress = Math.Max(_targetProgress, Math.Min(100f, targetPercent));
            _headlineText = "Loading application...";
            _detailText = detail;
            Invalidate();
        }

        private void ShowStartupError(string message)
        {
            if (IsDisposed) return;
            if (InvokeRequired)
            {
                BeginInvoke((Action)(() => ShowStartupError(message)));
                return;
            }

            _hasError = true;
            _errorMessage = message;
            _headlineText = "Unable to start application";
            _detailText = message;
            _retryButton.Visible = true;
            _closeButton.Visible = true;
            PositionErrorButtons();
            Invalidate();
        }

        private void BeginSmoothClose()
        {
            if (IsDisposed) return;
            if (InvokeRequired)
            {
                BeginInvoke((Action)BeginSmoothClose);
                return;
            }

            _closingSmoothly = true;
        }

        private void StartStartupPipeline()
        {
            Task.Run(() =>
            {
                try
                {
                    Stopwatch totalWatch = Stopwatch.StartNew();

                    UpdateStage(12f, "Checking local database and web services...");

                    bool mysqlAlreadyUp = IsTcpPortOpen("127.0.0.1", _config.MySqlPort, 300);
                    bool apacheAlreadyUp = IsTcpPortOpen("127.0.0.1", _config.ApachePort, 300);

                    // 1. Start MySQL silently if not running
                    if (!mysqlAlreadyUp)
                    {
                        UpdateStage(26f, "Starting MySQL database service...");
                        StartMySqlHidden();

                        UpdateStage(42f, "Waiting for MySQL database to become ready...");
                        if (!WaitForPort("127.0.0.1", _config.MySqlPort, _config.StartupTimeoutSeconds, 42f, 56f, "Waiting for MySQL database..."))
                        {
                            ShowStartupError("MySQL failed to start on port " + _config.MySqlPort + ". Check XAMPP MySQL configuration or port conflicts.");
                            return;
                        }
                    }
                    else
                    {
                        UpdateStage(48f, "Database service is running...");
                        Thread.Sleep(220);
                    }

                    // 2. Start Apache silently if not running
                    if (!apacheAlreadyUp)
                    {
                        UpdateStage(62f, "Starting Apache web server...");
                        StartApacheHidden();

                        UpdateStage(72f, "Waiting for Apache web server to become ready...");
                        if (!WaitForPort("127.0.0.1", _config.ApachePort, _config.StartupTimeoutSeconds, 72f, 84f, "Waiting for Apache web server..."))
                        {
                            ShowStartupError("Apache failed to start on port " + _config.ApachePort + ". Check if another program is using port " + _config.ApachePort + ".");
                            return;
                        }
                    }
                    else
                    {
                        UpdateStage(76f, "Web server is running...");
                        Thread.Sleep(220);
                    }

                    // 3. Verify PHP + DB health endpoint
                    UpdateStage(86f, "Verifying system health...");
                    WaitForApplicationHealth(12);

                    // Ensure splash stays visible briefly so the loading bar feels smooth even on warm restarts
                    long minDisplayMs = (mysqlAlreadyUp && apacheAlreadyUp) ? 1050 : 600;
                    long remaining = minDisplayMs - totalWatch.ElapsedMilliseconds;
                    if (remaining > 0)
                    {
                        Thread.Sleep((int)remaining);
                    }

                    // 4. Launch Guard Control Station in standalone desktop app window
                    UpdateStage(96f, "Opening Guard Control Station...");
                    LaunchApplicationWindow();

                    UpdateStage(100f, "Application ready");
                    Thread.Sleep(750);

                    BeginSmoothClose();
                }
                catch (Exception ex)
                {
                    ShowStartupError(ex.Message);
                }
            });
        }

        private void StartMySqlHidden()
        {
            string mysqlBin = Path.Combine(_config.XamppPath, @"mysql\bin");
            string mysqldExe = Path.Combine(mysqlBin, "mysqld.exe");
            string myIni = Path.Combine(mysqlBin, "my.ini");

            if (!File.Exists(mysqldExe))
            {
                throw new FileNotFoundException("MySQL executable not found at: " + mysqldExe);
            }

            if (Process.GetProcessesByName("mysqld").Length > 0)
            {
                return;
            }

            string args = File.Exists(myIni)
                ? string.Format("--defaults-file=\"{0}\" --standalone", myIni)
                : "--standalone";

            var psi = new ProcessStartInfo
            {
                FileName = mysqldExe,
                Arguments = args,
                WorkingDirectory = mysqlBin,
                UseShellExecute = false,
                CreateNoWindow = true,
                WindowStyle = ProcessWindowStyle.Hidden
            };

            Process.Start(psi);
        }

        private void StartApacheHidden()
        {
            string apacheBin = Path.Combine(_config.XamppPath, @"apache\bin");
            string httpdExe = Path.Combine(apacheBin, "httpd.exe");

            if (!File.Exists(httpdExe))
            {
                throw new FileNotFoundException("Apache executable not found at: " + httpdExe);
            }

            if (Process.GetProcessesByName("httpd").Length > 0)
            {
                return;
            }

            var psi = new ProcessStartInfo
            {
                FileName = httpdExe,
                WorkingDirectory = apacheBin,
                UseShellExecute = false,
                CreateNoWindow = true,
                WindowStyle = ProcessWindowStyle.Hidden
            };

            Process.Start(psi);
        }

        private bool WaitForPort(string host, int port, int timeoutSeconds, float startPct, float endPct, string detail)
        {
            Stopwatch sw = Stopwatch.StartNew();
            long timeoutMs = timeoutSeconds * 1000L;

            while (sw.ElapsedMilliseconds < timeoutMs)
            {
                if (IsTcpPortOpen(host, port, 300))
                {
                    return true;
                }

                float ratio = Math.Min(1f, (float)sw.ElapsedMilliseconds / Math.Max(1f, timeoutMs * 0.5f));
                UpdateStage(startPct + (endPct - startPct) * ratio, detail);
                Thread.Sleep(250);
            }

            return IsTcpPortOpen(host, port, 400);
        }

        private static bool IsTcpPortOpen(string host, int port, int timeoutMs)
        {
            try
            {
                using (var client = new TcpClient())
                {
                    IAsyncResult ar = client.BeginConnect(host, port, null, null);
                    bool success = ar.AsyncWaitHandle.WaitOne(timeoutMs, false);
                    if (!success)
                    {
                        return false;
                    }
                    client.EndConnect(ar);
                    return true;
                }
            }
            catch
            {
                return false;
            }
        }

        private void WaitForApplicationHealth(int timeoutSeconds)
        {
            Stopwatch sw = Stopwatch.StartNew();
            long timeoutMs = timeoutSeconds * 1000L;

            while (sw.ElapsedMilliseconds < timeoutMs)
            {
                try
                {
                    var req = (HttpWebRequest)WebRequest.Create(_config.HealthUrl);
                    req.Method = "GET";
                    req.Timeout = 2000;
                    req.ReadWriteTimeout = 2000;
                    req.Proxy = null;

                    using (var resp = (HttpWebResponse)req.GetResponse())
                    {
                        if ((int)resp.StatusCode >= 200 && (int)resp.StatusCode < 400)
                        {
                            using (var reader = new StreamReader(resp.GetResponseStream()))
                            {
                                string body = reader.ReadToEnd();
                                if (body.Contains("\"database\"") && body.Contains("\"OK\""))
                                {
                                    return;
                                }
                            }
                            return;
                        }
                    }
                }
                catch
                {
                    // Keep polling until Apache/PHP finishes booting
                }

                Thread.Sleep(350);
            }
        }

        private void LaunchApplicationWindow()
        {
            if (_config.WindowMode == "app")
            {
                string browserExe = FindAppModeBrowser();
                if (!string.IsNullOrEmpty(browserExe))
                {
                    string profileDir = Path.Combine(
                        Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                        "MombasaMallParking",
                        "AppProfile"
                    );
                    try
                    {
                        if (!Directory.Exists(profileDir))
                        {
                            Directory.CreateDirectory(profileDir);
                        }
                    }
                    catch { }

                    string args = string.Format(
                        "--app=\"{0}\" --user-data-dir=\"{1}\" --start-maximized --no-first-run --no-default-browser-check --disable-features=Translate",
                        _config.AppUrl,
                        profileDir
                    );

                    var psi = new ProcessStartInfo
                    {
                        FileName = browserExe,
                        Arguments = args,
                        UseShellExecute = false
                    };
                    Process.Start(psi);
                    return;
                }
            }

            Process.Start(new ProcessStartInfo
            {
                FileName = _config.AppUrl,
                UseShellExecute = true
            });
        }

        private static string FindAppModeBrowser()
        {
            string pf86 = Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86);
            string pf = Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles);
            string localApp = Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData);

            string[] candidates =
            {
                Path.Combine(pf86, @"Microsoft\Edge\Application\msedge.exe"),
                Path.Combine(pf, @"Microsoft\Edge\Application\msedge.exe"),
                Path.Combine(pf, @"Google\Chrome\Application\chrome.exe"),
                Path.Combine(pf86, @"Google\Chrome\Application\chrome.exe"),
                Path.Combine(localApp, @"Google\Chrome\Application\chrome.exe"),
                Path.Combine(localApp, @"Microsoft\Edge\Application\msedge.exe")
            };

            foreach (string path in candidates)
            {
                if (!string.IsNullOrEmpty(path) && File.Exists(path))
                {
                    return path;
                }
            }

            return null;
        }

        private void OnSplashMouseMove(object sender, MouseEventArgs e)
        {
            bool over = _footerLinkRect.Contains(e.Location);
            if (over != _hoveringFooterLink)
            {
                _hoveringFooterLink = over;
                Cursor = over ? Cursors.Hand : Cursors.Default;
                Invalidate();
            }
        }

        private void OnSplashMouseClick(object sender, MouseEventArgs e)
        {
            if (e.Button == MouseButtons.Left && _footerLinkRect.Contains(e.Location))
            {
                try
                {
                    Process.Start(new ProcessStartInfo
                    {
                        FileName = "https://dpinc.top",
                        UseShellExecute = true
                    });
                }
                catch { }
            }
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            Graphics g = e.Graphics;
            g.SmoothingMode = SmoothingMode.AntiAlias;
            g.InterpolationMode = InterpolationMode.HighQualityBicubic;
            g.CompositingQuality = CompositingQuality.HighQuality;
            g.PixelOffsetMode = PixelOffsetMode.HighQuality;
            g.TextRenderingHint = TextRenderingHint.ClearTypeGridFit;

            int w = ClientSize.Width;
            int h = ClientSize.Height;

            using (GraphicsPath clipPath = CreateRoundedRectPath(new Rectangle(0, 0, w, h), S(14)))
            {
                g.SetClip(clipPath);

            // Soft subtle background gradient
            using (var bgBrush = new LinearGradientBrush(
                new Rectangle(0, 0, w, h),
                Color.White,
                Color.FromArgb(245, 249, 254),
                LinearGradientMode.Vertical))
            {
                g.FillRectangle(bgBrush, 0, 0, w, h);
            }

            // Top Mombasa Mall brand accent bar
            int topBarH = S(6);
            using (var accentBrush = new LinearGradientBrush(
                new Rectangle(0, 0, w, topBarH),
                Color.FromArgb(17, 111, 199),
                Color.FromArgb(13, 92, 168),
                LinearGradientMode.Horizontal))
            {
                g.FillRectangle(accentBrush, 0, 0, w, topBarH);
            }

            // Center-top Mombasa Mall Logo
            int padX = S(42);
            int logoAreaTop = S(34);
            int logoBottomY = logoAreaTop + S(82);

            if (_logoWordmark != null)
            {
                float maxW = w - S(116);
                float maxH = S(78);
                float scale = Math.Min(maxW / _logoWordmark.Width, maxH / _logoWordmark.Height);
                float drawW = _logoWordmark.Width * scale;
                float drawH = _logoWordmark.Height * scale;
                float drawX = (w - drawW) / 2f;
                float drawY = logoAreaTop + (maxH - drawH) / 2f;
                g.DrawImage(_logoWordmark, drawX, drawY, drawW, drawH);
                logoBottomY = (int)(drawY + drawH);
            }
            else
            {
                using (var titleFont = new Font("Segoe UI", 22f, FontStyle.Bold))
                using (var titleBrush = new SolidBrush(Color.FromArgb(13, 43, 78)))
                using (var sf = new StringFormat { Alignment = StringAlignment.Center })
                {
                    g.DrawString("MOMBASA MALL", titleFont, titleBrush, new RectangleF(padX, logoAreaTop + S(12), w - padX * 2, S(44)), sf);
                }
            }

            // Subtitle & Station Pill
            int subtitleY = logoBottomY + S(14);
            using (var subFont = new Font("Segoe UI", 9.0f, FontStyle.Bold))
            using (var subBrush = new SolidBrush(Color.FromArgb(90, 123, 158)))
            using (var sf = new StringFormat { Alignment = StringAlignment.Center })
            {
                g.DrawString("BASEMENT PARKING MANAGEMENT SYSTEM", subFont, subBrush, new RectangleF(padX, subtitleY, w - padX * 2, S(20)), sf);
            }

            // Pill badge: Guard Control Station
            string badgeText = "GUARD CONTROL STATION";
            using (var badgeFont = new Font("Segoe UI", 7.8f, FontStyle.Bold))
            {
                SizeF badgeSize = g.MeasureString(badgeText, badgeFont);
                float pillW = badgeSize.Width + S(22);
                float pillH = S(22);
                float pillX = (w - pillW) / 2f;
                float pillY = subtitleY + S(24);
                var pillRect = new RectangleF(pillX, pillY, pillW, pillH);

                using (GraphicsPath pillPath = CreateRoundedRectPath(Rectangle.Round(pillRect), S(11)))
                using (var pillFill = new SolidBrush(Color.FromArgb(238, 245, 252)))
                using (var pillPen = new Pen(Color.FromArgb(176, 207, 236), 1f))
                using (var badgeBrush = new SolidBrush(Color.FromArgb(17, 111, 199)))
                using (var sf = new StringFormat { Alignment = StringAlignment.Center, LineAlignment = StringAlignment.Center })
                {
                    g.FillPath(pillFill, pillPath);
                    g.DrawPath(pillPen, pillPath);
                    g.DrawString(badgeText, badgeFont, badgeBrush, pillRect, sf);
                }
            }

            // Progress Section
            int barX = padX;
            int barW = w - padX * 2;
            int labelY = S(196);
            int barY = labelY + S(26);
            int barH = S(10);

            // Headline ("Loading application...") + Percentage
            using (var headFont = new Font("Segoe UI", 10.5f, FontStyle.Bold))
            using (var headBrush = new SolidBrush(_hasError ? Color.FromArgb(185, 28, 28) : Color.FromArgb(13, 43, 78)))
            {
                g.DrawString(_headlineText, headFont, headBrush, barX, labelY);
            }

            if (!_hasError)
            {
                string pctText = string.Format("{0}%", (int)Math.Round(_displayProgress));
                using (var pctFont = new Font("Segoe UI", 10f, FontStyle.Bold))
                using (var pctBrush = new SolidBrush(Color.FromArgb(17, 111, 199)))
                using (var sfRight = new StringFormat { Alignment = StringAlignment.Far })
                {
                    g.DrawString(pctText, pctFont, pctBrush, new RectangleF(barX, labelY, barW, S(22)), sfRight);
                }
            }

            // Rounded Progress Bar Track
            var trackRect = new Rectangle(barX, barY, barW, barH);
            using (GraphicsPath trackPath = CreateRoundedRectPath(trackRect, barH / 2))
            {
                using (var trackBrush = new SolidBrush(Color.FromArgb(226, 238, 249)))
                {
                    g.FillPath(trackBrush, trackPath);
                }

                // Progress Fill
                float fillRatio = Math.Max(0f, Math.Min(1f, _displayProgress / 100f));
                int fillW = (int)Math.Round(barW * fillRatio);
                if (fillW > barH / 2)
                {
                    var fillRect = new Rectangle(barX, barY, Math.Max(barH, fillW), barH);
                    GraphicsState barState = g.Save();
                    g.SetClip(trackPath, CombineMode.Intersect);

                    using (GraphicsPath fillPath = CreateRoundedRectPath(fillRect, barH / 2))
                    using (var fillBrush = new LinearGradientBrush(
                        fillRect,
                        _hasError ? Color.FromArgb(220, 38, 38) : Color.FromArgb(17, 111, 199),
                        _hasError ? Color.FromArgb(185, 28, 28) : Color.FromArgb(46, 145, 235),
                        LinearGradientMode.Horizontal))
                    {
                        g.FillPath(fillBrush, fillPath);
                    }

                    // Smooth shimmer highlight while loading
                    if (!_hasError && fillRatio < 1.0f)
                    {
                        float shimmerW = Math.Max(Sf(44f), fillRect.Width * 0.35f);
                        float shimmerX = fillRect.Left + (_shimmerPhase * (fillRect.Width + shimmerW)) - shimmerW;
                        var shimmerRect = new RectangleF(shimmerX, barY, shimmerW, barH);
                        using (var shimmerBrush = new LinearGradientBrush(
                            shimmerRect,
                            Color.FromArgb(0, 255, 255, 255),
                            Color.FromArgb(0, 255, 255, 255),
                            LinearGradientMode.Horizontal))
                        {
                            var cb = new ColorBlend
                            {
                                Positions = new[] { 0f, 0.5f, 1f },
                                Colors = new[]
                                {
                                    Color.FromArgb(0, 255, 255, 255),
                                    Color.FromArgb(95, 255, 255, 255),
                                    Color.FromArgb(0, 255, 255, 255)
                                }
                            };
                            shimmerBrush.InterpolationColors = cb;
                            g.FillRectangle(shimmerBrush, shimmerRect);
                        }
                    }

                    g.Restore(barState);
                }
            }

            // Live Stage Detail / Error Text
            int detailY = barY + barH + S(10);
            int detailW = _hasError ? (barW - S(205)) : barW;
            using (var detailFont = new Font("Segoe UI", 8.5f, FontStyle.Regular))
            using (var detailBrush = new SolidBrush(_hasError ? Color.FromArgb(153, 27, 27) : Color.FromArgb(107, 146, 184)))
            {
                g.DrawString(_detailText, detailFont, detailBrush, new RectangleF(barX, detailY, detailW, S(36)));
            }

            // Footer Bar Divider & Bottom-Left Credit: "Powered by Dataport.inc (dpinc.top)"
            int footerHeight = S(42);
            int footerTop = h - footerHeight;
            using (var footerBg = new SolidBrush(Color.FromArgb(241, 247, 253)))
            {
                g.FillRectangle(footerBg, 0, footerTop, w, footerHeight);
            }
            using (var divPen = new Pen(Color.FromArgb(214, 231, 246), 1f))
            {
                g.DrawLine(divPen, 0, footerTop, w, footerTop);
            }

            int footerTextY = footerTop + S(13);
            int footerLeftX = S(20);

            using (var mutedFont = new Font("Segoe UI", 8.5f, FontStyle.Regular))
            using (var boldFont = new Font("Segoe UI", 8.5f, FontStyle.Bold))
            using (var linkFont = new Font("Segoe UI", 8.5f, _hoveringFooterLink ? (FontStyle.Bold | FontStyle.Underline) : FontStyle.Bold))
            using (var mutedBrush = new SolidBrush(Color.FromArgb(90, 123, 158)))
            using (var darkBrush = new SolidBrush(Color.FromArgb(13, 43, 78)))
            using (var linkBrush = new SolidBrush(Color.FromArgb(17, 111, 199)))
            using (var typo = new StringFormat(StringFormat.GenericTypographic) { FormatFlags = StringFormatFlags.MeasureTrailingSpaces })
            {
                string p1 = "Powered by ";
                string p2 = "Dataport.inc ";
                string p3 = "(dpinc.top)";

                float x = footerLeftX;
                g.DrawString(p1, mutedFont, mutedBrush, x, footerTextY, typo);
                x += g.MeasureString(p1, mutedFont, PointF.Empty, typo).Width;

                g.DrawString(p2, boldFont, darkBrush, x, footerTextY, typo);
                x += g.MeasureString(p2, boldFont, PointF.Empty, typo).Width;

                g.DrawString(p3, linkFont, linkBrush, x, footerTextY, typo);
                float p3W = g.MeasureString(p3, linkFont, PointF.Empty, typo).Width;

                _footerLinkRect = new RectangleF(footerLeftX, footerTop + S(6), (x - footerLeftX) + p3W + S(4), footerHeight - S(12));
            }

            // Bottom-Right Version Stamp
            using (var verFont = new Font("Segoe UI", 8f, FontStyle.Regular))
            using (var verBrush = new SolidBrush(Color.FromArgb(138, 165, 194)))
            using (var sfRight = new StringFormat { Alignment = StringAlignment.Far })
            {
                g.DrawString("v1.0", verFont, verBrush, new RectangleF(w - S(100), footerTextY + S(1), S(80), S(18)), sfRight);
            }

            g.ResetClip();
            }

            // Outer Rounded Border
            using (GraphicsPath borderPath = CreateRoundedRectPath(new Rectangle(0, 0, w - 1, h - 1), S(14)))
            using (var borderPen = new Pen(Color.FromArgb(176, 207, 236), 1.2f))
            {
                g.DrawPath(borderPen, borderPath);
            }
        }

        private static GraphicsPath CreateRoundedRectPath(Rectangle bounds, int radius)
        {
            var path = new GraphicsPath();
            int diameter = Math.Max(2, radius * 2);
            var arc = new Rectangle(bounds.Location, new Size(diameter, diameter));

            path.AddArc(arc, 180, 90);
            arc.X = bounds.Right - diameter;
            path.AddArc(arc, 270, 90);
            arc.Y = bounds.Bottom - diameter;
            path.AddArc(arc, 0, 90);
            arc.X = bounds.Left;
            path.AddArc(arc, 90, 90);
            path.CloseFigure();
            return path;
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing)
            {
                if (_animTimer != null)
                {
                    _animTimer.Stop();
                    _animTimer.Dispose();
                }
                if (_logoWordmark != null) _logoWordmark.Dispose();
                if (_logoIcon != null) _logoIcon.Dispose();
            }
            base.Dispose(disposing);
        }
    }

    internal static class Program
    {
        [DllImport("user32.dll")]
        private static extern bool SetProcessDPIAware();

        [STAThread]
        private static void Main(string[] args)
        {
            bool previewOnly = false;
            string capturePath = null;

            for (int i = 0; i < args.Length; i++)
            {
                if (string.Equals(args[i], "--preview", StringComparison.OrdinalIgnoreCase))
                {
                    previewOnly = true;
                }
                else if (string.Equals(args[i], "--capture", StringComparison.OrdinalIgnoreCase) && i + 1 < args.Length)
                {
                    previewOnly = true;
                    capturePath = args[++i];
                }
            }

            bool createdNew;
            using (var mutex = new Mutex(true, "Local\\MombasaMallParkingLauncher_SingleInstance", out createdNew))
            {
                if (!createdNew && !previewOnly)
                {
                    // Another instance is already booting; silently exit
                    return;
                }

                try { SetProcessDPIAware(); } catch { }

                Application.EnableVisualStyles();
                Application.SetCompatibleTextRenderingDefault(false);

                LauncherConfig config = LauncherConfig.Load();
                Application.Run(new SplashForm(config, previewOnly, capturePath));
            }
        }
    }
}
