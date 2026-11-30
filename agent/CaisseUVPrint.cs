// Caisse UV Print — agent d'impression du poste de caisse.
//
// Reçoit les tickets ESC/POS envoyés par l'application web Caisse UV (navigateur) sur
// http://127.0.0.1:9310 et les transmet en « RAW » à l'imprimante ticket Windows :
// pas de fenêtre d'impression, coupe du papier, ouverture du tiroir-caisse.
//
// Sécurité : écoute uniquement sur la boucle locale (injoignable depuis le réseau),
// n'accepte que les pages des adresses autorisées (en-tête Origin) et refuse tout
// autre nom d'hôte (protection contre le « DNS rebinding »).
//
// Compilé avec le compilateur C# fourni avec Windows (.NET Framework 4) : voir build.ps1.
// Volontairement écrit en C# 5 (pas d'interpolation $"", pas de ?.) pour ce compilateur.

using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Printing;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;
using System.Windows.Forms;
using Microsoft.Win32;

[assembly: AssemblyTitle("Caisse UV Print")]
[assembly: AssemblyDescription("Agent d'impression des tickets Caisse UV")]
[assembly: AssemblyProduct("Caisse UV")]
[assembly: AssemblyVersion("1.0.1.0")]
[assembly: AssemblyFileVersion("1.0.1.0")]

namespace CaisseUV
{
    static class Program
    {
        public const string Version = "1.0.1";
        public const string AppName = "Caisse UV Print";
        public const string RunKey = @"Software\Microsoft\Windows\CurrentVersion\Run";
        public const string RunValue = "CaisseUVPrint";

        public static string InstallDir
        {
            get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "CaisseUVPrint"); }
        }
        public static string InstalledExe
        {
            get { return Path.Combine(InstallDir, "CaisseUVPrint.exe"); }
        }

        [STAThread]
        static int Main(string[] args)
        {
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);

            bool uninstall = Array.IndexOf(args, "/desinstaller") >= 0;
            string self = Assembly.GetExecutingAssembly().Location;
            bool installed = string.Equals(Path.GetFullPath(self), Path.GetFullPath(InstalledExe), StringComparison.OrdinalIgnoreCase);

            if (uninstall) { return Installer.Uninstall(); }
            // Lancé depuis le téléchargement : on s'installe (ou on se met à jour) puis on lance la copie installée
            if (!installed && Array.IndexOf(args, "/portable") < 0) { return Installer.Install(self); }

            bool first;
            using (Mutex m = new Mutex(true, @"Local\CaisseUVPrint.Instance", out first))
            {
                if (!first) { return 0; }   // déjà en marche
                Config cfg = Config.Load();
                PrintServer server = new PrintServer(cfg);
                try { server.Start(); }
                catch (Exception ex)
                {
                    MessageBox.Show("Impossible d'ouvrir le port " + cfg.Port + " :\n" + ex.Message +
                        "\n\nUn autre programme l'utilise peut-être.", AppName, MessageBoxButtons.OK, MessageBoxIcon.Error);
                    return 1;
                }
                using (TrayApp tray = new TrayApp(cfg, server, Array.IndexOf(args, "/installe") >= 0))
                {
                    Application.Run(tray);
                }
                server.Stop();
            }
            return 0;
        }
    }

    // ------------------------------------------------------------------ Configuration
    class Config
    {
        public int Port = 9310;
        public string Printer = "";   // vide = imprimante par défaut de Windows
        public List<string> Origins = new List<string>(new string[] { "https://caisse.sydraci.ml" });
        public string AppUrl = "https://caisse.sydraci.ml";

        public static string FilePath { get { return Path.Combine(Program.InstallDir, "config.ini"); } }

        public static Config Load()
        {
            Config c = new Config();
            try
            {
                if (!File.Exists(FilePath)) { c.Save(); return c; }
                foreach (string raw in File.ReadAllLines(FilePath, Encoding.UTF8))
                {
                    string line = raw.Trim();
                    if (line.Length == 0 || line.StartsWith("#") || line.StartsWith(";")) continue;
                    int eq = line.IndexOf('=');
                    if (eq < 0) continue;
                    string k = line.Substring(0, eq).Trim().ToLowerInvariant();
                    string v = line.Substring(eq + 1).Trim();
                    if (k == "port") { int p; if (int.TryParse(v, out p) && p > 1024 && p < 65536) c.Port = p; }
                    else if (k == "imprimante") c.Printer = v;
                    else if (k == "application") { if (v.Length > 0) c.AppUrl = v.TrimEnd('/'); }
                    else if (k == "origines")
                    {
                        c.Origins.Clear();
                        foreach (string o in v.Split(new char[] { ',', ' ', ';' }, StringSplitOptions.RemoveEmptyEntries))
                            c.Origins.Add(o.Trim().TrimEnd('/').ToLowerInvariant());
                    }
                }
            }
            catch { }
            return c;
        }

        public void Save()
        {
            try
            {
                Directory.CreateDirectory(Program.InstallDir);
                StringBuilder sb = new StringBuilder();
                sb.AppendLine("# Caisse UV Print — configuration (redémarrer l'agent après modification)");
                sb.AppendLine("# Imprimante ticket : nom exact de l'imprimante Windows (vide = imprimante par défaut)");
                sb.AppendLine("imprimante=" + Printer);
                sb.AppendLine("# Adresses de l'application autorisées à imprimer (séparées par des virgules)");
                sb.AppendLine("origines=" + string.Join(",", Origins.ToArray()));
                sb.AppendLine("# Adresse ouverte par le menu « Ouvrir la caisse »");
                sb.AppendLine("application=" + AppUrl);
                sb.AppendLine("# Port local d'écoute (doit correspondre à celui de l'application)");
                sb.AppendLine("port=" + Port);
                File.WriteAllText(FilePath, sb.ToString(), new UTF8Encoding(false));
            }
            catch { }
        }

        public bool OriginAllowed(string origin)
        {
            if (string.IsNullOrEmpty(origin)) return false;
            return Origins.Contains(origin.Trim().TrimEnd('/').ToLowerInvariant());
        }

        public string EffectivePrinter()
        {
            if (!string.IsNullOrEmpty(Printer)) return Printer;
            try { return new PrinterSettings().PrinterName; } catch { return ""; }
        }
    }

    // ------------------------------------------------------------------ Installation
    static class Installer
    {
        public static int Install(string self)
        {
            try
            {
                Directory.CreateDirectory(Program.InstallDir);
                StopRunning();
                // Copie avec quelques essais : l'ancienne version peut mettre un instant à se fermer
                for (int i = 0; ; i++)
                {
                    try { File.Copy(self, Program.InstalledExe, true); break; }
                    catch (IOException) { if (i >= 20) throw; Thread.Sleep(250); }
                }
                SetAutoStart(true);
                Process.Start(Program.InstalledExe, "/installe");
                return 0;
            }
            catch (Exception ex)
            {
                MessageBox.Show("Installation impossible :\n" + ex.Message, Program.AppName, MessageBoxButtons.OK, MessageBoxIcon.Error);
                return 1;
            }
        }

        public static int Uninstall()
        {
            StopRunning();
            SetAutoStart(false);
            MessageBox.Show("Caisse UV Print est arrêté et ne démarrera plus avec Windows.\n\nVous pouvez supprimer le dossier :\n" + Program.InstallDir,
                Program.AppName, MessageBoxButtons.OK, MessageBoxIcon.Information);
            return 0;
        }

        /** Demande à l'agent déjà en marche de se fermer (mise à jour, désinstallation). */
        static void StopRunning()
        {
            try
            {
                EventWaitHandle quit;
                if (EventWaitHandle.TryOpenExisting(TrayApp.QuitEventName, out quit))
                {
                    quit.Set();
                    quit.Dispose();
                    Thread.Sleep(800);
                }
            }
            catch { }
        }

        public static bool AutoStart
        {
            get
            {
                using (RegistryKey k = Registry.CurrentUser.OpenSubKey(Program.RunKey))
                {
                    return k != null && k.GetValue(Program.RunValue) != null;
                }
            }
        }

        public static void SetAutoStart(bool on)
        {
            using (RegistryKey k = Registry.CurrentUser.CreateSubKey(Program.RunKey))
            {
                if (on) k.SetValue(Program.RunValue, "\"" + Program.InstalledExe + "\"");
                else if (k.GetValue(Program.RunValue) != null) k.DeleteValue(Program.RunValue);
            }
        }
    }

    // ------------------------------------------------------------------ Impression RAW (spouleur Windows)
    static class RawPrinter
    {
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        class DOCINFO
        {
            [MarshalAs(UnmanagedType.LPWStr)] public string pDocName;
            [MarshalAs(UnmanagedType.LPWStr)] public string pOutputFile;
            [MarshalAs(UnmanagedType.LPWStr)] public string pDataType;
        }

        [DllImport("winspool.drv", EntryPoint = "OpenPrinterW", SetLastError = true, CharSet = CharSet.Unicode)]
        static extern bool OpenPrinter(string name, out IntPtr h, IntPtr defaults);
        [DllImport("winspool.drv", SetLastError = true)]
        static extern bool ClosePrinter(IntPtr h);
        [DllImport("winspool.drv", EntryPoint = "StartDocPrinterW", SetLastError = true, CharSet = CharSet.Unicode)]
        static extern int StartDocPrinter(IntPtr h, int level, [In] DOCINFO di);
        [DllImport("winspool.drv", SetLastError = true)]
        static extern bool EndDocPrinter(IntPtr h);
        [DllImport("winspool.drv", SetLastError = true)]
        static extern bool StartPagePrinter(IntPtr h);
        [DllImport("winspool.drv", SetLastError = true)]
        static extern bool EndPagePrinter(IntPtr h);
        [DllImport("winspool.drv", SetLastError = true)]
        static extern bool WritePrinter(IntPtr h, IntPtr bytes, int count, out int written);

        static readonly object Lock = new object();

        public static void Send(string printer, byte[] data, string docName)
        {
            if (string.IsNullOrEmpty(printer)) throw new Exception("Aucune imprimante : choisissez l'imprimante ticket dans le menu de l'agent.");
            lock (Lock)
            {
                IntPtr h;
                if (!OpenPrinter(printer, out h, IntPtr.Zero)) throw Win32("Imprimante « " + printer + " » introuvable");
                try
                {
                    DOCINFO di = new DOCINFO();
                    di.pDocName = docName;
                    di.pDataType = "RAW";
                    if (StartDocPrinter(h, 1, di) == 0) throw Win32("Début d'impression refusé");
                    try
                    {
                        if (!StartPagePrinter(h)) throw Win32("Page refusée");
                        IntPtr p = Marshal.AllocCoTaskMem(data.Length);
                        try
                        {
                            Marshal.Copy(data, 0, p, data.Length);
                            int written;
                            if (!WritePrinter(h, p, data.Length, out written) || written != data.Length) throw Win32("Envoi à l'imprimante incomplet");
                        }
                        finally { Marshal.FreeCoTaskMem(p); EndPagePrinter(h); }
                    }
                    finally { EndDocPrinter(h); }
                }
                finally { ClosePrinter(h); }
            }
        }

        static Exception Win32(string msg)
        {
            return new Exception(msg + " (code " + Marshal.GetLastWin32Error() + ").");
        }

        public static string[] List()
        {
            List<string> l = new List<string>();
            try { foreach (string p in PrinterSettings.InstalledPrinters) l.Add(p); } catch { }
            return l.ToArray();
        }

        /** Ticket de test produit par l'agent lui-même (sans l'application). */
        public static byte[] TestTicket(string printer)
        {
            List<byte> b = new List<byte>();
            Encoding cp850 = Encoding.GetEncoding(850);
            Action<string> raw = delegate (string s) { foreach (char c in s) b.Add((byte)c); };
            Action<string> line = delegate (string s) { b.AddRange(cp850.GetBytes(s + "\n")); };
            // NB : \u001B = ESC, \u001D = GS (pas de \x en C# : sa longueur est variable)
            raw("\u001B@" + "\u001Ba\u0001" + "\u001BE\u0001" + "\u001D!\u0011");
            line("CAISSE UV PRINT");
            raw("\u001D!\u0000" + "\u001BE\u0000");
            line("Ticket de test de l'agent");
            line("Version " + Program.Version);
            line("------------------------------------------------");
            raw("\u001Ba\u0000");
            line("Imprimante : " + printer);
            line("Poste      : " + Environment.MachineName);
            line("Date       : " + DateTime.Now.ToString("dd/MM/yyyy HH:mm"));
            line("Texte sans accents : compatible toutes imprimantes");
            raw("\u001Ba\u0001");
            line("------------------------------------------------");
            line("L'impression directe fonctionne.");
            raw("\n\n\n\n" + "\u001DVB\u0000");
            return b.ToArray();
        }
    }

    // ------------------------------------------------------------------ Serveur HTTP local (minimal)
    class PrintServer
    {
        const int MaxBody = 1024 * 1024;
        readonly Config cfg;
        TcpListener listener;
        volatile bool running;
        public event Action<string, bool> Printed;   // (message, succès)

        public PrintServer(Config cfg) { this.cfg = cfg; }

        public void Start()
        {
            listener = new TcpListener(IPAddress.Loopback, cfg.Port);
            listener.Start();
            running = true;
            Thread t = new Thread(Loop);
            t.IsBackground = true;
            t.Start();
        }

        public void Stop()
        {
            running = false;
            try { listener.Stop(); } catch { }
        }

        void Loop()
        {
            while (running)
            {
                try
                {
                    TcpClient c = listener.AcceptTcpClient();
                    ThreadPool.QueueUserWorkItem(delegate { Handle(c); });
                }
                catch { if (!running) return; }
            }
        }

        class Req
        {
            public string Method = "", Path = "";
            public Dictionary<string, string> Headers = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            public byte[] Body = new byte[0];
        }

        void Handle(TcpClient c)
        {
            using (c)
            {
                try
                {
                    c.ReceiveTimeout = 10000;
                    c.SendTimeout = 10000;
                    NetworkStream s = c.GetStream();
                    Req r = Read(s);
                    if (r == null) return;
                    Route(r, s);
                }
                catch { }
            }
        }

        static Req Read(NetworkStream s)
        {
            // En-têtes (jusqu'à 16 Ko)
            MemoryStream head = new MemoryStream();
            int matched = 0;
            while (head.Length < 16384)
            {
                int b = s.ReadByte();
                if (b < 0) return null;
                head.WriteByte((byte)b);
                matched = (b == "\r\n\r\n"[matched]) ? matched + 1 : (b == '\r' ? 1 : 0);
                if (matched == 4) break;
            }
            if (matched != 4) return null;
            string[] lines = Encoding.ASCII.GetString(head.ToArray()).Split(new string[] { "\r\n" }, StringSplitOptions.None);
            string[] first = lines[0].Split(' ');
            if (first.Length < 2) return null;
            Req r = new Req();
            r.Method = first[0].ToUpperInvariant();
            r.Path = first[1].Split('?')[0];
            for (int i = 1; i < lines.Length; i++)
            {
                int colon = lines[i].IndexOf(':');
                if (colon > 0) r.Headers[lines[i].Substring(0, colon).Trim()] = lines[i].Substring(colon + 1).Trim();
            }
            string cl;
            int len = 0;
            if (r.Headers.TryGetValue("Content-Length", out cl)) int.TryParse(cl, out len);
            if (len < 0 || len > MaxBody) return null;
            r.Body = new byte[len];
            int read = 0;
            while (read < len)
            {
                int n = s.Read(r.Body, read, len - read);
                if (n <= 0) return null;
                read += n;
            }
            return r;
        }

        void Route(Req r, NetworkStream s)
        {
            string origin;
            r.Headers.TryGetValue("Origin", out origin);
            bool fromBrowser = !string.IsNullOrEmpty(origin);
            bool allowed = cfg.OriginAllowed(origin);

            // Protection « DNS rebinding » : seul l'accès direct à l'adresse locale est accepté
            string host;
            r.Headers.TryGetValue("Host", out host);
            host = (host ?? "").ToLowerInvariant();
            if (host != "127.0.0.1:" + cfg.Port && host != "localhost:" + cfg.Port)
            {
                Send(s, 403, null, "{\"ok\":false,\"error\":\"Hôte refusé.\"}");
                return;
            }
            // Une page d'un autre site n'a droit à rien (pas même de savoir que l'agent existe)
            if (fromBrowser && !allowed)
            {
                Send(s, 403, null, "{\"ok\":false,\"error\":\"Site non autorisé : " + Esc(origin) + "\"}");
                return;
            }

            if (r.Method == "OPTIONS") { Send(s, 204, origin, null); return; }

            JavaScriptSerializer js = new JavaScriptSerializer();
            if (r.Method == "GET" && r.Path == "/status")
            {
                Dictionary<string, object> o = new Dictionary<string, object>();
                o["ok"] = true;
                o["app"] = "CaisseUVPrint";
                o["version"] = Program.Version;
                o["printer"] = cfg.EffectivePrinter();
                o["printers"] = RawPrinter.List();
                o["poste"] = Environment.MachineName;
                Send(s, 200, origin, js.Serialize(o));
                return;
            }

            if (r.Method == "POST" && r.Path == "/print")
            {
                string printer = cfg.EffectivePrinter();
                try
                {
                    Dictionary<string, object> body = js.Deserialize<Dictionary<string, object>>(Encoding.UTF8.GetString(r.Body));
                    object d;
                    if (body == null || !body.TryGetValue("data", out d) || !(d is string)) throw new Exception("Ticket manquant.");
                    byte[] data = Convert.FromBase64String((string)d);
                    if (data.Length == 0) throw new Exception("Ticket vide.");
                    object name;
                    string doc = body.TryGetValue("titre", out name) && name is string ? "Caisse UV - " + (string)name : "Caisse UV - Ticket";
                    RawPrinter.Send(printer, data, doc);
                    Notify(doc.Replace("Caisse UV - ", "") + " imprimé sur " + printer, true);
                    Send(s, 200, origin, "{\"ok\":true,\"printer\":\"" + Esc(printer) + "\"}");
                }
                catch (Exception ex)
                {
                    Notify("Échec d'impression : " + ex.Message, false);
                    Send(s, 500, origin, "{\"ok\":false,\"error\":\"" + Esc(ex.Message) + "\"}");
                }
                return;
            }

            Send(s, 404, origin, "{\"ok\":false,\"error\":\"Introuvable.\"}");
        }

        void Notify(string msg, bool ok)
        {
            Action<string, bool> h = Printed;
            if (h != null) h(msg, ok);
        }

        static string Esc(string v)
        {
            return new JavaScriptSerializer().Serialize(v ?? "").Trim('"');
        }

        static void Send(NetworkStream s, int code, string origin, string json)
        {
            string status = code == 200 ? "OK" : code == 204 ? "No Content" : code == 403 ? "Forbidden" : code == 404 ? "Not Found" : "Error";
            byte[] body = json == null ? new byte[0] : Encoding.UTF8.GetBytes(json);
            StringBuilder h = new StringBuilder();
            h.Append("HTTP/1.1 ").Append(code).Append(' ').Append(status).Append("\r\n");
            if (!string.IsNullOrEmpty(origin))
            {
                h.Append("Access-Control-Allow-Origin: ").Append(origin).Append("\r\n");
                h.Append("Vary: Origin\r\n");
                h.Append("Access-Control-Allow-Methods: GET, POST, OPTIONS\r\n");
                h.Append("Access-Control-Allow-Headers: Content-Type\r\n");
                // Accès d'un site HTTPS à un service local (Chrome / Edge : Private / Local Network Access)
                h.Append("Access-Control-Allow-Private-Network: true\r\n");
                h.Append("Access-Control-Max-Age: 600\r\n");
            }
            if (json != null) h.Append("Content-Type: application/json; charset=utf-8\r\n");
            h.Append("Cache-Control: no-store\r\n");
            h.Append("Content-Length: ").Append(body.Length).Append("\r\n");
            h.Append("Connection: close\r\n\r\n");
            byte[] head = Encoding.ASCII.GetBytes(h.ToString());
            s.Write(head, 0, head.Length);
            if (body.Length > 0) s.Write(body, 0, body.Length);
            s.Flush();
        }
    }

    // ------------------------------------------------------------------ Icône de la zone de notification
    class TrayApp : ApplicationContext
    {
        public const string QuitEventName = @"Local\CaisseUVPrint.Quit";
        readonly Config cfg;
        readonly NotifyIcon icon;
        readonly ToolStripMenuItem printerMenu, autoStart;
        readonly EventWaitHandle quitEvent;
        readonly SynchronizationContext ui;

        public TrayApp(Config cfg, PrintServer server, bool justInstalled)
        {
            this.cfg = cfg;
            ui = new WindowsFormsSynchronizationContext();

            ContextMenuStrip menu = new ContextMenuStrip();
            ToolStripMenuItem title = new ToolStripMenuItem(Program.AppName + " " + Program.Version + " · port " + cfg.Port);
            title.Enabled = false;
            menu.Items.Add(title);
            menu.Items.Add(new ToolStripSeparator());
            printerMenu = new ToolStripMenuItem("Imprimante ticket");
            menu.Items.Add(printerMenu);
            menu.Items.Add("Imprimer un ticket de test", null, delegate { PrintTest(); });
            menu.Items.Add("Ouvrir la caisse", null, delegate { Open(cfg.AppUrl); });
            menu.Items.Add(new ToolStripSeparator());
            autoStart = new ToolStripMenuItem("Démarrer avec Windows");
            autoStart.Click += delegate { Installer.SetAutoStart(!Installer.AutoStart); autoStart.Checked = Installer.AutoStart; };
            menu.Items.Add(autoStart);
            menu.Items.Add("Modifier la configuration…", null, delegate { Open(Config.FilePath); });
            menu.Items.Add("Quitter", null, delegate { ExitThread(); });
            menu.Opening += delegate { RefreshMenu(); };

            icon = new NotifyIcon();
            icon.Icon = MakeIcon();
            icon.Text = Program.AppName;
            icon.ContextMenuStrip = menu;
            icon.Visible = true;
            icon.DoubleClick += delegate { PrintTest(); };

            server.Printed += delegate (string msg, bool ok)
            {
                ui.Post(delegate { if (!ok) icon.ShowBalloonTip(5000, Program.AppName, msg, ToolTipIcon.Error); }, null);
            };

            // Fermeture demandée par une mise à jour ou une désinstallation
            quitEvent = new EventWaitHandle(false, EventResetMode.AutoReset, QuitEventName);
            Thread w = new Thread(delegate () { quitEvent.WaitOne(); ui.Post(delegate { ExitThread(); }, null); });
            w.IsBackground = true;
            w.Start();

            if (justInstalled)
            {
                string p = cfg.EffectivePrinter();
                icon.ShowBalloonTip(8000, Program.AppName + " est installé",
                    "Les tickets de la caisse s'impriment directement sur : " + (p.Length > 0 ? p : "(aucune imprimante)") +
                    ".\nClic droit sur cette icône pour changer d'imprimante.", ToolTipIcon.Info);
            }
        }

        void RefreshMenu()
        {
            autoStart.Checked = Installer.AutoStart;
            printerMenu.DropDownItems.Clear();
            string def = "";
            try { def = new PrinterSettings().PrinterName; } catch { }
            ToolStripMenuItem d = new ToolStripMenuItem("Imprimante par défaut de Windows" + (def.Length > 0 ? " (" + def + ")" : ""));
            d.Checked = cfg.Printer.Length == 0;
            d.Click += delegate { cfg.Printer = ""; cfg.Save(); };
            printerMenu.DropDownItems.Add(d);
            printerMenu.DropDownItems.Add(new ToolStripSeparator());
            foreach (string p in RawPrinter.List())
            {
                string name = p;
                ToolStripMenuItem it = new ToolStripMenuItem(name);
                it.Checked = string.Equals(cfg.Printer, name, StringComparison.OrdinalIgnoreCase);
                it.Click += delegate { cfg.Printer = name; cfg.Save(); };
                printerMenu.DropDownItems.Add(it);
            }
        }

        void PrintTest()
        {
            string p = cfg.EffectivePrinter();
            try
            {
                RawPrinter.Send(p, RawPrinter.TestTicket(p), "Caisse UV - Ticket de test");
                icon.ShowBalloonTip(3000, Program.AppName, "Ticket de test envoyé à " + p + ".", ToolTipIcon.Info);
            }
            catch (Exception ex)
            {
                icon.ShowBalloonTip(6000, Program.AppName, ex.Message, ToolTipIcon.Error);
            }
        }

        static void Open(string target)
        {
            try { Process.Start(target); } catch { }
        }

        static Icon MakeIcon()
        {
            using (Bitmap bmp = new Bitmap(32, 32))
            {
                using (Graphics g = Graphics.FromImage(bmp))
                {
                    g.SmoothingMode = System.Drawing.Drawing2D.SmoothingMode.AntiAlias;
                    g.Clear(Color.Transparent);
                    using (Brush orange = new SolidBrush(Color.FromArgb(255, 121, 0)))
                        g.FillRectangle(orange, 2, 2, 28, 28);
                    using (Brush white = new SolidBrush(Color.White))
                    {
                        g.FillRectangle(white, 8, 7, 16, 18);           // papier du ticket
                        using (Pen ink = new Pen(Color.Black, 2))
                        {
                            g.DrawLine(ink, 11, 12, 21, 12);
                            g.DrawLine(ink, 11, 16, 21, 16);
                            g.DrawLine(ink, 11, 20, 18, 20);
                        }
                    }
                }
                return Icon.FromHandle(bmp.GetHicon());
            }
        }

        protected override void ExitThreadCore()
        {
            icon.Visible = false;
            icon.Dispose();
            base.ExitThreadCore();
        }
    }
}
