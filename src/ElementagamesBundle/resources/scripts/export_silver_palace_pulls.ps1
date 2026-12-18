#Requires -Version 5.1
<#
.SYNOPSIS
    Exports the Silver Palace pull ("Revelation") history of your role to a JSON file that WebsiteValdi imports.

.DESCRIPTION
    Served by WebsiteValdi at __SCRIPT_URL__ : read it in the browser before running it.
    Run it in Windows PowerShell 5.1 (or PowerShell 7) as a normal user, no administrator rights needed:

        irm "__SCRIPT_URL__" | iex

    Why a proxy: the game shows the pull history in an embedded browser, and the history server only answers to a
    single-use link signed by the game. The history can therefore only be read while the game opens it. The script
    places a small temporary proxy between the game and its pull history pages, notes the access token the game
    receives for each banner tab you open, then downloads every page of those banners itself, from this PC, the way
    the game page does.

    What it changes, and puts back before it downloads the history:
      - a temporary certificate for *.silverpalacegame.com in your user certificate stores (Personal, and Trusted
        Root Certification Authorities). It is valid for 2 hours and is not a certification authority, so it cannot
        be used to sign certificates for any other site. Windows asks you to confirm when it is added and when it is
        removed. Its private key cannot be exported and is deleted with it.
      - your user "automatic proxy setup script" (AutoConfigURL in HKCU\Software\Microsoft\Windows\CurrentVersion\
        Internet Settings), pointed at the temporary proxy on 127.0.0.1. Only the game's pull history pages
        (*-gacha.silverpalacegame.com) go through it; everything else stays direct. Your previous value, if any, is
        saved in %LOCALAPPDATA%\WebsiteValdi while the script runs and put back afterwards. The manual proxy
        settings (ProxyEnable, ProxyServer) are never touched, but a manual proxy is not used while the script runs:
        if you have one, the script says so and asks you first.

    Privacy: the access tokens never leave this PC and are never shown. Besides the game itself, the script only talks
    to the game's own pull history servers (*-gacha.silverpalacegame.com). Nothing is sent to WebsiteValdi: you upload
    the file yourself.

    Interruptions: Ctrl+C runs the whole cleanup. Closing this window with its X button puts the proxy setting back,
    but leaves the certificate (removing it needs a Windows dialog): run the script again (it first removes whatever an
    interrupted run left behind), or run this line in PowerShell:

        Get-ChildItem Cert:\CurrentUser\My | Where-Object Subject -eq 'CN=WebsiteValdi Silver Palace temporary proxy' | Remove-Item -DeleteKey; Get-ChildItem Cert:\CurrentUser\Root | Where-Object Subject -eq 'CN=WebsiteValdi Silver Palace temporary proxy' | Remove-Item; $k = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Internet Settings'; if ((Get-ItemProperty $k).AutoConfigURL -like '*/websitevaldi-sp.pac') { Remove-ItemProperty $k AutoConfigURL }

    That line cannot put back a previous automatic proxy setup script of yours: its value is kept in
    %LOCALAPPDATA%\WebsiteValdi\silver-palace-proxy-state.json, and a run of the script within 24 hours puts it back.
    The certificate stops working on its own after 2 hours in any case.

    Credits: the approach (a temporary local proxy on *-gacha.silverpalacegame.com, one access token per banner, the
    page and cursor download loop and the format_version 2 output) follows silver-palace-exporter by an2nin
    (https://github.com/an2nin/silver-palace-exporter, MIT licence). No code of it is copied: this is a separate
    implementation that only uses what Windows and .NET already provide.

    Using third-party tools with the game may be against its terms of service: the same risk as with
    silver-palace-exporter.
#>

& {
    # Checked first, as "#Requires" is not enforced in every way of running the script. Major and Minor read the same on
    # PowerShell 7, where PSVersion is a SemanticVersion.
    if ($PSVersionTable.PSVersion.Major -lt 5 -or ($PSVersionTable.PSVersion.Major -eq 5 -and $PSVersionTable.PSVersion.Minor -lt 1)) {
        Write-Host 'This script needs Windows PowerShell 5.1 or later. Nothing was changed.' -ForegroundColor Red
        return
    }
    Set-StrictMode -Version 2
    $ErrorActionPreference = 'Stop'

    $ScriptVersion = '1.0.0'
    $ExporterName = '__EXPORTER_NAME__'
    $ScriptUrl = '__SCRIPT_URL__'
    $SiteUrl = '__SITE_URL__'
    $ManualCleanup = 'Get-ChildItem Cert:\CurrentUser\My | Where-Object Subject -eq ''CN=WebsiteValdi Silver Palace temporary proxy'' | Remove-Item -DeleteKey; Get-ChildItem Cert:\CurrentUser\Root | Where-Object Subject -eq ''CN=WebsiteValdi Silver Palace temporary proxy'' | Remove-Item; $k = ''HKCU:\Software\Microsoft\Windows\CurrentVersion\Internet Settings''; if ((Get-ItemProperty $k).AutoConfigURL -like ''*/websitevaldi-sp.pac'') { Remove-ItemProperty $k AutoConfigURL }'
    $CertificateSubject = 'CN=WebsiteValdi Silver Palace temporary proxy'
    $CertificateDnsName = '*.silverpalacegame.com'
    $PacFileName = 'websitevaldi-sp.pac'
    $OwnPacUrlPattern = '^http://127\.0\.0\.1:\d{1,5}/websitevaldi-sp\.pac$'
    $InternetSettingsKey = 'Software\Microsoft\Windows\CurrentVersion\Internet Settings'
    $CaptureMinutes = 15
    $MaxConnections = 64
    $MaxPagesPerBanner = 2000
    # The server answers "too many requests" (HTTP 429) after about 35 list requests in 25 seconds, the game's own
    # included: one page a second stays below that
    $PageDelayMilliseconds = 1000
    # Pauses before trying a page again after "too many requests" (HTTP 429), a server error or a broken connection;
    # the server's Retry-After wins when it asks for longer (up to 5 minutes)
    $RetryPauseSeconds = @(5, 15, 30, 60)
    # Keys never written to the file, should the game ever add them to its rows
    $SensitiveKeys = @('ticket', 'sign', 'token', 'access_token', 'udid', 'user_id', 'openid', 'device_id')
    # Names of the game's banner pools, for the messages (the site keeps the same list: SilverPalaceService)
    $KnownPools = @{
        '1001' = 'Standard Repertoire'
        '1002' = 'Standard Monologue'
        '2001' = 'Limited-Time Repertoire'
        '3001' = 'Limited-Time Monologue'
        '4001' = 'Debut Performance'
    }

    if ($ExecutionContext.SessionState.LanguageMode -ne 'FullLanguage') {
        Write-Host 'PowerShell runs in Constrained Language mode on this PC, so the script cannot load its helper code. Nothing was changed.' -ForegroundColor Red
        return
    }
    if ([Environment]::OSVersion.Platform -ne [PlatformID]::Win32NT) {
        Write-Host 'This script only runs on Windows, where the game runs. Nothing was changed.' -ForegroundColor Red
        return
    }

    $StateDirectory = Join-Path $env:LOCALAPPDATA 'WebsiteValdi'
    $StateFile = Join-Path $StateDirectory 'silver-palace-proxy-state.json'

    # Everything the cleanup needs, set before anything is changed
    # What the download saw, saved next to the export (no token, no cookie value): read when pages come back wrong
    $DiagnosticLines = [System.Collections.Generic.List[string]]::new()
    # The pause between pages, longer for the rest of the run once the server has said "too many requests"
    $Pacing = @{ DelayMilliseconds = $PageDelayMilliseconds }

    $State = @{
        Thumbprint = $null
        Certificate = $null
        ExpiresAt = $null
        RootTrustAttempted = $false
        ProxyStarted = $false
        Port = 0
        PacUrl = $null
        PacBaseline = 0
        ProxyChanged = $false
        StateFileWritten = $false
        PreviousAutoConfigUrl = $null
        PreviousAutoConfigUrlKind = 'String'
        HadPreviousAutoConfigUrl = $false
    }

    # Helper code compiled by Add-Type. It must stay C# 5 (Windows PowerShell 5.1 compiles it with the .NET Framework
    # compiler): no string interpolation, no "?.", no nameof, no expression-bodied members, no "out var", no lambdas.
    $CSharpSource = @'
using Microsoft.Win32;
using System;
using System.Collections;
using System.Collections.Generic;
using System.Collections.Specialized;
using System.Globalization;
using System.IO;
using System.IO.Compression;
using System.Net;
using System.Net.Security;
using System.Net.Sockets;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Authentication;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;

namespace WebsiteValdi.SpExport1
{
    // Called by Windows, on a thread of its own, when the console window is closed, the user logs off or Windows shuts
    // down. True stops the other handlers (PowerShell's own among them) from seeing the event.
    [UnmanagedFunctionPointer(CallingConvention.Winapi)]
    public delegate bool ConsoleCtrlHandler(int ctrlType);

    public static class NativeMethods
    {
        private const int InternetOptionRefresh = 37;
        private const int InternetOptionSettingsChanged = 39;

        [DllImport("wininet.dll", SetLastError = true)]
        private static extern bool InternetSetOption(IntPtr hInternet, int dwOption, IntPtr lpBuffer, int dwBufferLength);

        [DllImport("kernel32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        internal static extern bool SetConsoleCtrlHandler(ConsoleCtrlHandler handler, [MarshalAs(UnmanagedType.Bool)] bool add);

        // Tells WinINet, and the programs that follow its settings, that the proxy settings changed
        public static void RefreshInternetSettings()
        {
            InternetSetOption(IntPtr.Zero, InternetOptionSettingsChanged, IntPtr.Zero, 0);
            InternetSetOption(IntPtr.Zero, InternetOptionRefresh, IntPtr.Zero, 0);
        }
    }

    // Puts the automatic proxy setting back in one call, without any dialog or console output. The script calls it
    // first in its cleanup; Windows calls it through the console control handler when this window is closed with its X
    // button (the certificate then stays until the next run: removing it needs a Windows dialog).
    public static class Cleanup
    {
        private const string InternetSettingsKey = "Software\\Microsoft\\Windows\\CurrentVersion\\Internet Settings";
        private const string AutoConfigUrlName = "AutoConfigURL";
        private const int CtrlCloseEvent = 2;
        private const int CtrlLogoffEvent = 5;
        private const int CtrlShutdownEvent = 6;
        private static readonly object Sync = new object();
        // One instance, kept in a static field for as long as the session lasts: Windows holds a pointer to it, so the
        // garbage collector must never free it
        private static ConsoleCtrlHandler handler;
        private static bool handlerRegistered;
        private static bool armed;
        private static string pacUrl;
        private static bool hadPrevious;
        private static string previousValue;
        private static RegistryValueKind previousKind = RegistryValueKind.String;
        private static string stateFile;
        private static string lastOutcome;

        // What the last Restore did: "restored" (the previous value is back), "removed" (there was none), "unchanged"
        // (the setting was no longer the temporary one) or "not armed"
        public static string LastOutcome
        {
            get
            {
                lock (Sync)
                {
                    return lastOutcome;
                }
            }
        }

        // Remembers what Restore must put back, before the setting is changed. PowerShell passes a null string as an
        // empty one: hadPreviousValue alone says whether there was a previous value. stateFilePath is the state file the
        // script wrote: the close handler deletes it once the setting is back, so that a later run never restores the
        // saved value again (the player may have changed their setting since).
        public static void Arm(string ownPacUrl, bool hadPreviousValue, string previous, string previousKindName, string stateFilePath)
        {
            if (string.IsNullOrEmpty(ownPacUrl))
            {
                throw new ArgumentException("No address of the proxy setup script.");
            }
            lock (Sync)
            {
                pacUrl = ownPacUrl;
                hadPrevious = hadPreviousValue;
                previousValue = previous == null ? "" : previous;
                previousKind = string.Equals(previousKindName, "ExpandString", StringComparison.OrdinalIgnoreCase) ? RegistryValueKind.ExpandString : RegistryValueKind.String;
                stateFile = string.IsNullOrEmpty(stateFilePath) ? null : stateFilePath;
                armed = true;
            }
            // Outside the lock: Windows may be running the handler at this very moment, and it takes the lock
            try
            {
                if (handler == null)
                {
                    handler = new ConsoleCtrlHandler(OnConsoleControl);
                }
                if (!handlerRegistered)
                {
                    handlerRegistered = NativeMethods.SetConsoleCtrlHandler(handler, true);
                }
            }
            catch (Exception)
            {
                // No console to close (or no such API): the cleanup of the script still runs
            }
        }

        public static void Disarm()
        {
            lock (Sync)
            {
                armed = false;
                pacUrl = null;
                previousValue = null;
                stateFile = null;
            }
            try
            {
                if (handlerRegistered && handler != null)
                {
                    NativeMethods.SetConsoleCtrlHandler(handler, false);
                    handlerRegistered = false;
                }
            }
            catch (Exception)
            {
            }
        }

        // Null when the setting is back (or no longer the temporary one), otherwise the error. Then tells Windows that
        // the setting changed and stops the temporary proxy, whatever happened.
        public static string Restore()
        {
            string error = null;
            lock (Sync)
            {
                if (!armed)
                {
                    lastOutcome = "not armed";
                }
                else
                {
                    try
                    {
                        lastOutcome = PutBack();
                    }
                    catch (Exception failure)
                    {
                        lastOutcome = null;
                        error = Http.Describe(failure);
                    }
                }
            }
            try
            {
                NativeMethods.RefreshInternetSettings();
            }
            catch (Exception)
            {
                // The registry is what counts: programs read it again when they next start
            }
            try
            {
                CaptureProxy.Stop();
            }
            catch (Exception)
            {
            }
            return error;
        }

        // Called with the lock held
        private static string PutBack()
        {
            using (RegistryKey key = Registry.CurrentUser.OpenSubKey(InternetSettingsKey, true))
            {
                if (key == null)
                {
                    return "unchanged";
                }
                string current = key.GetValue(AutoConfigUrlName, null, RegistryValueOptions.DoNotExpandEnvironmentNames) as string;
                if (!string.Equals(current, pacUrl, StringComparison.Ordinal))
                {
                    return "unchanged";
                }
                if (hadPrevious)
                {
                    key.SetValue(AutoConfigUrlName, previousValue, previousKind);
                    return "restored";
                }
                key.DeleteValue(AutoConfigUrlName, false);
                return "removed";
            }
        }

        // Nothing may escape it: an exception on this thread would end PowerShell at once
        private static bool OnConsoleControl(int ctrlType)
        {
            try
            {
                if (ctrlType == CtrlCloseEvent || ctrlType == CtrlLogoffEvent || ctrlType == CtrlShutdownEvent)
                {
                    string path;
                    lock (Sync)
                    {
                        path = stateFile;
                    }
                    if (Restore() == null && path != null && File.Exists(path))
                    {
                        File.Delete(path);
                    }
                }
            }
            catch (Exception)
            {
            }
            // Ctrl+C and Ctrl+Break stay with PowerShell, which runs the whole cleanup of the script
            return false;
        }
    }

    // A banner seen while the game opened it. The token stays inside this helper code: PowerShell never reads it.
    public sealed class BannerCapture
    {
        public int Sequence { get; internal set; }
        public string HostName { get; internal set; }
        public string PoolId { get; internal set; }
        public string RoleId { get; internal set; }
        public string WorldId { get; internal set; }
        public string Region { get; internal set; }
        public string Lang { get; internal set; }
        public string ListUrl { get; internal set; }
        public string Source { get; internal set; }
        public DateTime CapturedAtUtc { get; internal set; }
        internal string Token { get; set; }
        internal string UserAgent { get; set; }
        // The headers (cookies included) of the game's own latest list request with this token, replayed by the
        // download, and the cookies the server set on the script's own requests since: never read by PowerShell
        internal List<string[]> GameHeaders { get; set; }
        internal Dictionary<string, string> Cookies { get; set; }
        // The game's own latest request for a page after the first one with this token (its target holds the page,
        // the cursor and a time only), sent again unchanged when a page of the script comes back empty
        internal string GamePageTarget { get; set; }
        internal List<string[]> GamePageHeaders { get; set; }
    }

    public sealed class ProxyStatus
    {
        public int Port { get; internal set; }
        public int PacRequests { get; internal set; }
        public int GameConnections { get; internal set; }
        public int TlsFailures { get; internal set; }
        public int BannerPages { get; internal set; }
        public int TokensFound { get; internal set; }
        public int ListRequests { get; internal set; }
        public int ForwardErrors { get; internal set; }
        public int RefusedConnections { get; internal set; }
        public string LastError { get; internal set; }
    }

    public sealed class GachaPage
    {
        public int StatusCode { get; internal set; }
        public string Body { get; internal set; }
        public string Error { get; internal set; }
        // For the console when a page comes back wrong: cookie names only, never their values
        public bool Replayed { get; internal set; }
        public string SentTarget { get; internal set; }
        public string SentCookies { get; internal set; }
        public string SetCookies { get; internal set; }
        // The Retry-After header of the answer, as sent (null without one)
        public string RetryAfter { get; internal set; }
        // An Error worth another try (a broken or timed out connection); never one about the request itself
        public bool Retryable { get; internal set; }
    }

    internal sealed class RedirectInfo
    {
        public string PoolId;
        public string RoleId;
        public string WorldId;
        public string Region;
        public string Lang;
        public DateTime AtUtc;
    }

    // One HTTP/1.1 message head (request or answer) and its body
    internal sealed class HttpMessage
    {
        public string StartLine = "";
        public List<string[]> Headers = new List<string[]>();
        public byte[] Body = new byte[0];
        public int StatusCode;

        public static HttpMessage ParseHead(string head)
        {
            HttpMessage message = new HttpMessage();
            string[] lines = head.TrimStart('\r', '\n').Split(new string[] { "\r\n" }, StringSplitOptions.None);
            message.StartLine = lines[0];
            for (int i = 1; i < lines.Length; i++)
            {
                string line = lines[i];
                if (line.Length == 0)
                {
                    continue;
                }
                if ((line[0] == ' ' || line[0] == '\t') && message.Headers.Count > 0)
                {
                    string[] previous = message.Headers[message.Headers.Count - 1];
                    previous[1] = previous[1] + " " + line.Trim();
                    continue;
                }
                int colon = line.IndexOf(':');
                if (colon <= 0)
                {
                    continue;
                }
                message.Headers.Add(new string[] { line.Substring(0, colon).Trim(), line.Substring(colon + 1).Trim() });
            }
            return message;
        }

        public string Get(string name)
        {
            foreach (string[] header in Headers)
            {
                if (string.Equals(header[0], name, StringComparison.OrdinalIgnoreCase))
                {
                    return header[1];
                }
            }
            return null;
        }

        public void Remove(string name)
        {
            for (int i = Headers.Count - 1; i >= 0; i--)
            {
                if (string.Equals(Headers[i][0], name, StringComparison.OrdinalIgnoreCase))
                {
                    Headers.RemoveAt(i);
                }
            }
        }
    }

    // Buffered reads of HTTP/1.1 messages: heads up to the empty line, exact bodies, chunked bodies
    internal sealed class HttpReader
    {
        private readonly Stream stream;
        private readonly byte[] buffer = new byte[16384];
        private int position;
        private int length;

        public HttpReader(Stream stream)
        {
            this.stream = stream;
        }

        public int Buffered
        {
            get { return length - position; }
        }

        private bool Fill()
        {
            if (position < length)
            {
                return true;
            }
            position = 0;
            length = stream.Read(buffer, 0, buffer.Length);
            if (length <= 0)
            {
                length = 0;
                return false;
            }
            return true;
        }

        // The head as Latin-1 text without its final empty line; null when the peer closed before sending anything
        public string ReadHead(int maxBytes)
        {
            MemoryStream head = new MemoryStream();
            int matched = 0;
            while (true)
            {
                if (!Fill())
                {
                    if (head.Length == 0)
                    {
                        return null;
                    }
                    throw new IOException("The connection closed in the middle of a message head.");
                }
                byte b = buffer[position];
                position++;
                head.WriteByte(b);
                if (b == 10 && (matched == 1 || matched == 3))
                {
                    matched++;
                }
                else if (b == 13 && (matched == 0 || matched == 2))
                {
                    matched++;
                }
                else
                {
                    matched = b == 13 ? 1 : 0;
                }
                if (matched == 4)
                {
                    break;
                }
                if (head.Length > maxBytes)
                {
                    throw new IOException("The message head is too large.");
                }
            }
            byte[] bytes = head.ToArray();
            return Http.Latin1.GetString(bytes, 0, bytes.Length - 4);
        }

        public string ReadLine(int maxBytes)
        {
            StringBuilder line = new StringBuilder();
            while (true)
            {
                if (!Fill())
                {
                    throw new IOException("The connection closed in the middle of a line.");
                }
                byte b = buffer[position];
                position++;
                if (b == 10)
                {
                    break;
                }
                if (b != 13)
                {
                    line.Append((char)b);
                }
                if (line.Length > maxBytes)
                {
                    throw new IOException("The line is too long.");
                }
            }
            return line.ToString();
        }

        public byte[] ReadExact(long count)
        {
            if (count < 0 || count > Http.MaxBody)
            {
                throw new IOException("The body is too large.");
            }
            byte[] result = new byte[(int)count];
            int done = 0;
            while (done < result.Length)
            {
                if (!Fill())
                {
                    throw new IOException("The connection closed in the middle of a body.");
                }
                int take = Math.Min(length - position, result.Length - done);
                Buffer.BlockCopy(buffer, position, result, done, take);
                position += take;
                done += take;
            }
            return result;
        }

        public byte[] ReadToEnd()
        {
            MemoryStream all = new MemoryStream();
            while (Fill())
            {
                int take = length - position;
                all.Write(buffer, position, take);
                position += take;
                if (all.Length > Http.MaxBody)
                {
                    throw new IOException("The body is too large.");
                }
            }
            return all.ToArray();
        }

        public byte[] ReadChunked()
        {
            MemoryStream all = new MemoryStream();
            while (true)
            {
                string sizeLine = ReadLine(1024);
                int extension = sizeLine.IndexOf(';');
                if (extension >= 0)
                {
                    sizeLine = sizeLine.Substring(0, extension);
                }
                long size;
                if (!long.TryParse(sizeLine.Trim(), NumberStyles.AllowHexSpecifier, CultureInfo.InvariantCulture, out size) || size < 0)
                {
                    throw new IOException("Invalid chunk size.");
                }
                if (size == 0)
                {
                    // Trailer fields, up to the empty line
                    while (ReadLine(8192).Length > 0)
                    {
                    }
                    break;
                }
                if (all.Length + size > Http.MaxBody)
                {
                    throw new IOException("The body is too large.");
                }
                byte[] chunk = ReadExact(size);
                all.Write(chunk, 0, chunk.Length);
                ReadLine(16);
            }
            return all.ToArray();
        }
    }

    internal static class Http
    {
        public static readonly Encoding Latin1 = Encoding.GetEncoding(28591);
        public const long MaxBody = 64L * 1024 * 1024;
        public const int MaxHead = 65536;
        public const int MaxRequestBody = 16 * 1024 * 1024;
        private static readonly string[] HopByHop = new string[] { "Connection", "Proxy-Connection", "Keep-Alive", "TE", "Trailer", "Transfer-Encoding", "Upgrade", "Proxy-Authorization", "Proxy-Authenticate" };
        private static readonly Regex HostPattern = new Regex("^[a-z0-9.-]{1,253}$", RegexOptions.CultureInvariant);

        public static bool Is(string name, string expected)
        {
            return string.Equals(name, expected, StringComparison.OrdinalIgnoreCase);
        }

        public static bool IsHopByHop(string name)
        {
            foreach (string hop in HopByHop)
            {
                if (Is(name, hop))
                {
                    return true;
                }
            }
            return false;
        }

        // The game's pull history hosts: pd-release-<region>-gacha.silverpalacegame.com
        public static bool IsGachaHost(string host)
        {
            return host != null && HostPattern.IsMatch(host) && host.EndsWith("-gacha.silverpalacegame.com", StringComparison.Ordinal) && host.Length > "-gacha.silverpalacegame.com".Length;
        }

        // Hosts a token may be sent to
        public static bool IsGameHost(string host)
        {
            return host != null && HostPattern.IsMatch(host) && host.EndsWith(".silverpalacegame.com", StringComparison.Ordinal);
        }

        public static bool TryParseAuthority(string authority, out string host, out int port)
        {
            host = null;
            port = 0;
            int colon = authority.LastIndexOf(':');
            if (colon <= 0)
            {
                return false;
            }
            string name = authority.Substring(0, colon).ToLowerInvariant();
            if (!HostPattern.IsMatch(name) || !int.TryParse(authority.Substring(colon + 1), NumberStyles.None, CultureInfo.InvariantCulture, out port) || port < 1 || port > 65535)
            {
                return false;
            }
            host = name;
            return true;
        }

        // "/path?query" from an origin-form or absolute-form request target; null for anything else
        public static string ToOriginForm(string target)
        {
            if (target.StartsWith("/", StringComparison.Ordinal))
            {
                return target;
            }
            int scheme = target.IndexOf("://", StringComparison.Ordinal);
            if (scheme <= 0)
            {
                return null;
            }
            int path = target.IndexOf('/', scheme + 3);
            return path < 0 ? "/" : target.Substring(path);
        }

        public static bool HasToken(string value, string token)
        {
            if (value == null)
            {
                return false;
            }
            foreach (string part in value.Split(','))
            {
                if (Is(part.Trim(), token))
                {
                    return true;
                }
            }
            return false;
        }

        public static bool IsChunked(string transferEncoding)
        {
            return transferEncoding != null && transferEncoding.IndexOf("chunked", StringComparison.OrdinalIgnoreCase) >= 0;
        }

        public static long ParseLength(string value)
        {
            string first = value.Split(',')[0].Trim();
            long result;
            if (!long.TryParse(first, NumberStyles.None, CultureInfo.InvariantCulture, out result))
            {
                throw new IOException("Invalid Content-Length.");
            }
            return result;
        }

        public static int ParseStatusCode(string statusLine)
        {
            string[] parts = statusLine.Split(' ');
            int code;
            if (parts.Length < 2 || !parts[0].StartsWith("HTTP/", StringComparison.Ordinal) || !int.TryParse(parts[1], NumberStyles.None, CultureInfo.InvariantCulture, out code))
            {
                throw new IOException("Invalid status line.");
            }
            return code;
        }

        // The status line given back to the game, always as HTTP/1.1
        public static string StatusLine(HttpMessage response)
        {
            int space = response.StartLine.IndexOf(' ');
            return "HTTP/1.1" + (space >= 0 ? response.StartLine.Substring(space) : " " + response.StatusCode.ToString(CultureInfo.InvariantCulture));
        }

        public static bool HasNoBody(string method, int statusCode)
        {
            return method == "HEAD" || statusCode == 204 || statusCode == 304 || statusCode < 200;
        }

        public static void WriteHead(Stream stream, string startLine, List<string[]> headers)
        {
            StringBuilder head = new StringBuilder();
            head.Append(startLine).Append("\r\n");
            foreach (string[] header in headers)
            {
                head.Append(header[0]).Append(": ").Append(header[1]).Append("\r\n");
            }
            head.Append("\r\n");
            byte[] bytes = Latin1.GetBytes(head.ToString());
            stream.Write(bytes, 0, bytes.Length);
        }

        public static void WriteSimple(Stream stream, int code, string reason, string text)
        {
            byte[] body = Encoding.UTF8.GetBytes(text);
            List<string[]> headers = new List<string[]>();
            headers.Add(new string[] { "Content-Type", "text/plain; charset=utf-8" });
            headers.Add(new string[] { "Content-Length", body.Length.ToString(CultureInfo.InvariantCulture) });
            headers.Add(new string[] { "Connection", "close" });
            WriteHead(stream, "HTTP/1.1 " + code.ToString(CultureInfo.InvariantCulture) + " " + reason, headers);
            stream.Write(body, 0, body.Length);
            stream.Flush();
        }

        // Undoes a gzip or deflate content coding (sent although "identity" was asked); other codings are kept as they are
        public static void DecodeContent(HttpMessage message)
        {
            string coding = message.Get("Content-Encoding");
            if (coding == null)
            {
                return;
            }
            coding = coding.Trim().ToLowerInvariant();
            if (coding.Length == 0 || coding == "identity" || message.Body.Length == 0)
            {
                message.Remove("Content-Encoding");
                return;
            }
            if (coding != "gzip" && coding != "x-gzip" && coding != "deflate")
            {
                return;
            }
            MemoryStream source = new MemoryStream(message.Body);
            Stream decoder;
            if (coding == "deflate")
            {
                // HTTP "deflate" is usually zlib-wrapped: skip its 2-byte header
                if (message.Body.Length >= 2 && (message.Body[0] & 0x0F) == 8 && ((message.Body[0] << 8) | message.Body[1]) % 31 == 0)
                {
                    source.Position = 2;
                }
                decoder = new DeflateStream(source, CompressionMode.Decompress);
            }
            else
            {
                decoder = new GZipStream(source, CompressionMode.Decompress);
            }
            MemoryStream plain = new MemoryStream();
            try
            {
                byte[] chunk = new byte[16384];
                int read;
                while ((read = decoder.Read(chunk, 0, chunk.Length)) > 0)
                {
                    plain.Write(chunk, 0, read);
                    if (plain.Length > MaxBody)
                    {
                        throw new IOException("The body is too large.");
                    }
                }
            }
            finally
            {
                decoder.Dispose();
            }
            message.Body = plain.ToArray();
            message.Remove("Content-Encoding");
        }

        public static string Describe(Exception error)
        {
            string text = error.Message;
            if (error.InnerException != null && error.InnerException.Message != error.Message)
            {
                text = text + " (" + error.InnerException.Message + ")";
            }
            return text;
        }
    }

    // A request to a game host over a new, normally validated TLS connection (no proxy), and its whole answer
    internal static class Upstream
    {
        public static HttpMessage Send(string host, string requestLine, List<string[]> headers, byte[] body, bool noBody)
        {
            TcpClient client = new TcpClient();
            SslStream tls = null;
            try
            {
                IAsyncResult connecting = client.BeginConnect(host, 443, null, null);
                if (!connecting.AsyncWaitHandle.WaitOne(15000))
                {
                    throw new IOException("Timed out connecting to " + host + ".");
                }
                client.EndConnect(connecting);
                client.ReceiveTimeout = 30000;
                client.SendTimeout = 30000;
                tls = new SslStream(client.GetStream(), false);
                tls.AuthenticateAsClient(host, null, SslProtocols.Tls12, false);

                MemoryStream request = new MemoryStream();
                Http.WriteHead(request, requestLine, headers);
                if (body != null && body.Length > 0)
                {
                    request.Write(body, 0, body.Length);
                }
                byte[] requestBytes = request.ToArray();
                tls.Write(requestBytes, 0, requestBytes.Length);
                tls.Flush();

                HttpReader reader = new HttpReader(tls);
                HttpMessage response;
                while (true)
                {
                    string head = reader.ReadHead(Http.MaxHead);
                    if (head == null)
                    {
                        throw new IOException(host + " closed the connection without answering.");
                    }
                    response = HttpMessage.ParseHead(head);
                    response.StatusCode = Http.ParseStatusCode(response.StartLine);
                    // Interim answers (100 Continue, 103 Early Hints): the real one follows
                    if (response.StatusCode >= 100 && response.StatusCode < 200 && response.StatusCode != 101)
                    {
                        continue;
                    }
                    break;
                }

                if (noBody || Http.HasNoBody("", response.StatusCode))
                {
                    response.Body = new byte[0];
                }
                else if (Http.IsChunked(response.Get("Transfer-Encoding")))
                {
                    response.Body = reader.ReadChunked();
                }
                else if (response.Get("Content-Length") != null)
                {
                    response.Body = reader.ReadExact(Http.ParseLength(response.Get("Content-Length")));
                }
                else
                {
                    response.Body = reader.ReadToEnd();
                }
                Http.DecodeContent(response);
                return response;
            }
            finally
            {
                if (tls != null)
                {
                    tls.Dispose();
                }
                client.Close();
            }
        }
    }

    // The temporary proxy on 127.0.0.1: serves the PAC file, decrypts the game's pull history hosts only, notes the
    // banner of each page and its access token
    public static class CaptureProxy
    {
        private const string PacPath = "/websitevaldi-sp.pac";
        private static readonly object Sync = new object();
        private static readonly Regex TokenPattern = new Regex("(?:window\\.)?GACHA_ACCESS_TOKEN\\s*=\\s*[\"']([^\"'\\r\\n]{8,4096})[\"']", RegexOptions.CultureInvariant);
        private static readonly Regex ListUrlPattern = new Regex("(?:window\\.)?GACHA_LIST_URL\\s*=\\s*[\"']([^\"'\\r\\n]{1,1024})[\"']", RegexOptions.CultureInvariant);
        private static readonly Regex ValuePattern = new Regex("^[A-Za-z0-9_.-]{1,64}$", RegexOptions.CultureInvariant);
        private static readonly Regex RegionPattern = new Regex("^pd-release-([a-z0-9]+)-gacha\\.", RegexOptions.CultureInvariant);

        private static TcpListener listener;
        private static X509Certificate2 certificate;
        private static volatile bool running;
        private static int port;
        private static int maxConnections = 64;
        private static int activeConnections;
        private static int sequence;
        private static List<BannerCapture> captures = new List<BannerCapture>();
        private static readonly Dictionary<string, RedirectInfo> followedRedirects = new Dictionary<string, RedirectInfo>(StringComparer.Ordinal);
        // The last banner the game opened on each host, whatever the answer: for tokens only seen on a list request
        private static readonly Dictionary<string, RedirectInfo> lastRedirects = new Dictionary<string, RedirectInfo>(StringComparer.Ordinal);
        private static readonly List<TcpClient> clients = new List<TcpClient>();
        private static int pacRequests;
        private static int gameConnections;
        private static int tlsFailures;
        private static int bannerPages;
        private static int tokensFound;
        private static int listRequests;
        private static int forwardErrors;
        private static int refusedConnections;
        private static string lastError;
        private static readonly List<string> gameListNotes = new List<string>();

        public static int Start(X509Certificate2 serverCertificate, int connectionLimit)
        {
            if (serverCertificate == null || !serverCertificate.HasPrivateKey)
            {
                throw new ArgumentException("The temporary certificate has no private key.");
            }
            Stop();
            lock (Sync)
            {
                captures = new List<BannerCapture>();
                followedRedirects.Clear();
                lastRedirects.Clear();
                gameListNotes.Clear();
                sequence = 0;
                pacRequests = 0;
                gameConnections = 0;
                tlsFailures = 0;
                bannerPages = 0;
                tokensFound = 0;
                listRequests = 0;
                forwardErrors = 0;
                refusedConnections = 0;
                lastError = null;
            }
            certificate = serverCertificate;
            maxConnections = connectionLimit > 0 ? connectionLimit : 64;
            TcpListener created = new TcpListener(IPAddress.Loopback, 0);
            created.Start(64);
            listener = created;
            port = ((IPEndPoint)created.LocalEndpoint).Port;
            running = true;
            Thread acceptThread = new Thread(new ParameterizedThreadStart(AcceptLoop));
            acceptThread.IsBackground = true;
            acceptThread.Name = "WebsiteValdi capture proxy";
            acceptThread.Start(created);
            return port;
        }

        public static void Stop()
        {
            running = false;
            TcpListener current = listener;
            listener = null;
            if (current != null)
            {
                try { current.Stop(); } catch (Exception) { }
            }
            TcpClient[] open;
            lock (Sync)
            {
                open = clients.ToArray();
                clients.Clear();
            }
            foreach (TcpClient client in open)
            {
                try { client.Close(); } catch (Exception) { }
            }
        }

        // What the game asked for and got on its own list requests since the last call: page, cursor, cookie names
        // (never values) and the shape of the answer, for the console
        public static string[] TakeGameListNotes()
        {
            lock (Sync)
            {
                string[] notes = gameListNotes.ToArray();
                gameListNotes.Clear();
                return notes;
            }
        }

        public static BannerCapture[] GetCaptures()
        {
            lock (Sync)
            {
                return captures.ToArray();
            }
        }

        public static ProxyStatus GetStatus()
        {
            ProxyStatus status = new ProxyStatus();
            lock (Sync)
            {
                status.Port = port;
                status.PacRequests = pacRequests;
                status.GameConnections = gameConnections;
                status.TlsFailures = tlsFailures;
                status.BannerPages = bannerPages;
                status.TokensFound = tokensFound;
                status.ListRequests = listRequests;
                status.ForwardErrors = forwardErrors;
                status.RefusedConnections = refusedConnections;
                status.LastError = lastError;
            }
            return status;
        }

        private static void RecordError(string message)
        {
            lock (Sync)
            {
                lastError = message;
            }
        }

        // Thread entry, bound to its own listener (a later run of the script gets a new one)
        private static void AcceptLoop(object state)
        {
            TcpListener own = (TcpListener)state;
            try
            {
                while (running && object.ReferenceEquals(listener, own))
                {
                    TcpClient client;
                    try
                    {
                        client = own.AcceptTcpClient();
                    }
                    catch (Exception)
                    {
                        if (!running || !object.ReferenceEquals(listener, own))
                        {
                            break;
                        }
                        Thread.Sleep(100);
                        continue;
                    }
                    if (Interlocked.Increment(ref activeConnections) > maxConnections)
                    {
                        Interlocked.Decrement(ref activeConnections);
                        Interlocked.Increment(ref refusedConnections);
                        Refuse(client);
                        continue;
                    }
                    lock (Sync)
                    {
                        clients.Add(client);
                    }
                    Thread worker = new Thread(new ParameterizedThreadStart(HandleClientEntry));
                    worker.IsBackground = true;
                    worker.Start(client);
                }
            }
            catch (Exception error)
            {
                RecordError("The proxy stopped accepting connections: " + Http.Describe(error));
            }
        }

        // A connection over the limit gets a short answer rather than a silent close, which the browser could take for
        // a broken proxy and go direct (nothing captured). Written on the accept thread: a few bytes, short timeouts.
        private static void Refuse(TcpClient client)
        {
            try
            {
                client.SendTimeout = 1000;
                client.ReceiveTimeout = 250;
                NetworkStream network = client.GetStream();
                byte[] answer = Encoding.ASCII.GetBytes("HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                network.Write(answer, 0, answer.Length);
                network.Flush();
                // Closing with the request still unread would reset the connection, and the answer could be lost: end
                // the sending side, then read what the client already sent before closing
                client.Client.Shutdown(SocketShutdown.Send);
                byte[] discard = new byte[4096];
                network.Read(discard, 0, discard.Length);
            }
            catch (Exception)
            {
            }
            finally
            {
                try { client.Close(); } catch (Exception) { }
            }
        }

        // Thread entry: nothing may escape it, an unhandled exception would end PowerShell before its cleanup
        private static void HandleClientEntry(object state)
        {
            TcpClient client = (TcpClient)state;
            try
            {
                HandleClient(client);
            }
            catch (Exception error)
            {
                if (running && !(error is IOException) && !(error is SocketException) && !(error is ObjectDisposedException))
                {
                    RecordError(Http.Describe(error));
                }
            }
            finally
            {
                try { client.Close(); } catch (Exception) { }
                lock (Sync)
                {
                    clients.Remove(client);
                }
                Interlocked.Decrement(ref activeConnections);
            }
        }

        private static void HandleClient(TcpClient client)
        {
            client.ReceiveTimeout = 60000;
            client.SendTimeout = 30000;
            NetworkStream network = client.GetStream();
            HttpReader reader = new HttpReader(network);
            string head = reader.ReadHead(Http.MaxHead);
            if (head == null)
            {
                return;
            }
            HttpMessage request = HttpMessage.ParseHead(head);
            string[] parts = request.StartLine.Split(' ');
            if (parts.Length < 3)
            {
                Http.WriteSimple(network, 400, "Bad Request", "Bad request.");
                return;
            }
            string method = parts[0].ToUpperInvariant();
            string target = parts[1];

            if (method == "CONNECT")
            {
                string host;
                int targetPort;
                if (!Http.TryParseAuthority(target, out host, out targetPort))
                {
                    Http.WriteSimple(network, 400, "Bad Request", "Bad tunnel target.");
                    return;
                }
                // The proxy setup script only sends the pull history hosts here. Nothing else is tunnelled, so the
                // proxy can never serve as an open proxy to other programs of this PC.
                if (targetPort != 443 || !Http.IsGachaHost(host))
                {
                    Http.WriteSimple(network, 403, "Forbidden", "This temporary proxy only serves the game's pull history pages.");
                    return;
                }
                // The client waits for the answer before starting TLS: anything already sent is not a TLS hello
                if (reader.Buffered > 0)
                {
                    return;
                }
                InterceptGacha(network, host);
                return;
            }

            if (method == "GET" && IsPacTarget(target))
            {
                Interlocked.Increment(ref pacRequests);
                ServePac(network);
                return;
            }

            Http.WriteSimple(network, 405, "Method Not Allowed", "This temporary proxy only serves the game's pull history pages.");
        }

        private static bool IsPacTarget(string target)
        {
            string path = Http.ToOriginForm(target);
            if (path == null)
            {
                return false;
            }
            int query = path.IndexOf('?');
            if (query >= 0)
            {
                path = path.Substring(0, query);
            }
            return path == PacPath;
        }

        private static void ServePac(Stream stream)
        {
            string pac = "function FindProxyForURL(url, host) {\n"
                + "    if (shExpMatch(host, \"*-gacha.silverpalacegame.com\")) {\n"
                + "        return \"PROXY 127.0.0.1:" + port.ToString(CultureInfo.InvariantCulture) + "; DIRECT\";\n"
                + "    }\n"
                + "    return \"DIRECT\";\n"
                + "}\n";
            byte[] body = Encoding.ASCII.GetBytes(pac);
            List<string[]> headers = new List<string[]>();
            headers.Add(new string[] { "Content-Type", "application/x-ns-proxy-autoconfig" });
            headers.Add(new string[] { "Content-Length", body.Length.ToString(CultureInfo.InvariantCulture) });
            headers.Add(new string[] { "Cache-Control", "no-store" });
            headers.Add(new string[] { "Connection", "close" });
            Http.WriteHead(stream, "HTTP/1.1 200 OK", headers);
            stream.Write(body, 0, body.Length);
            stream.Flush();
        }

        private static void InterceptGacha(NetworkStream network, string host)
        {
            byte[] established = Encoding.ASCII.GetBytes("HTTP/1.1 200 Connection Established\r\n\r\n");
            network.Write(established, 0, established.Length);
            network.Flush();
            Interlocked.Increment(ref gameConnections);

            SslStream tls = new SslStream(network, false);
            try
            {
                try
                {
                    // No ALPN is offered, so the game's browser speaks HTTP/1.1
                    tls.AuthenticateAsServer(certificate, false, SslProtocols.Tls12, false);
                }
                catch (Exception error)
                {
                    // Refused certificate, or a connection the browser opened ahead and closed: told apart by the caller
                    Interlocked.Increment(ref tlsFailures);
                    RecordError("The secure connection with the game failed for " + host + ": " + Http.Describe(error));
                    return;
                }

                HttpReader reader = new HttpReader(tls);
                while (running)
                {
                    string head;
                    try
                    {
                        head = reader.ReadHead(Http.MaxHead);
                    }
                    catch (IOException)
                    {
                        break;
                    }
                    if (head == null)
                    {
                        break;
                    }
                    if (!HandleGachaRequest(host, HttpMessage.ParseHead(head), reader, tls))
                    {
                        break;
                    }
                }
            }
            finally
            {
                tls.Dispose();
            }
        }

        // Forwards one request of the game to the real host and gives the answer back. False when the connection ends.
        private static bool HandleGachaRequest(string host, HttpMessage request, HttpReader reader, Stream game)
        {
            string[] parts = request.StartLine.Split(' ');
            string target = parts.Length >= 3 ? Http.ToOriginForm(parts[1]) : null;
            if (target == null)
            {
                Http.WriteSimple(game, 400, "Bad Request", "Bad request.");
                return false;
            }
            string method = parts[0].ToUpperInvariant();
            bool close = Http.HasToken(request.Get("Connection"), "close") || parts[2] == "HTTP/1.0";

            if (Http.IsChunked(request.Get("Transfer-Encoding")))
            {
                Http.WriteSimple(game, 411, "Length Required", "Chunked request bodies are not supported.");
                return false;
            }
            byte[] body = new byte[0];
            string lengthHeader = request.Get("Content-Length");
            if (lengthHeader != null)
            {
                long length = Http.ParseLength(lengthHeader);
                if (length > Http.MaxRequestBody)
                {
                    Http.WriteSimple(game, 413, "Payload Too Large", "Request body too large.");
                    return false;
                }
                body = reader.ReadExact(length);
            }

            string path = target;
            string query = "";
            int mark = target.IndexOf('?');
            if (mark >= 0)
            {
                path = target.Substring(0, mark);
                query = target.Substring(mark + 1);
            }
            string userAgent = request.Get("User-Agent");
            RedirectInfo redirect = null;
            // Also "/gacha/redirect/..." and the like, as silver-palace-exporter accepts them
            if (path.StartsWith("/gacha/redirect", StringComparison.OrdinalIgnoreCase))
            {
                Interlocked.Increment(ref bannerPages);
                redirect = ParseRedirect(query);
                lock (Sync)
                {
                    lastRedirects[host] = redirect;
                }
            }
            if (path.EndsWith("/gacha/get_list", StringComparison.OrdinalIgnoreCase))
            {
                Interlocked.Increment(ref listRequests);
                string authorization = request.Get("Authorization");
                if (authorization != null && authorization.StartsWith("Bearer ", StringComparison.OrdinalIgnoreCase))
                {
                    NoteListRequest(host, authorization.Substring(7).Trim(), path, userAgent, ReplayableHeaders(request), target, query);
                }
            }

            // Same request line (byte for byte: the signed, single-use query must reach the server unchanged) and
            // headers, minus the hop-by-hop ones; no compression and no conditional request, so every page comes whole
            List<string[]> headers = new List<string[]>();
            headers.Add(new string[] { "Host", host });
            foreach (string[] header in request.Headers)
            {
                string name = header[0];
                if (Http.IsHopByHop(name) || Http.Is(name, "Host") || Http.Is(name, "Content-Length") || Http.Is(name, "Accept-Encoding")
                    || Http.Is(name, "If-None-Match") || Http.Is(name, "If-Modified-Since") || Http.Is(name, "If-Range") || Http.Is(name, "Expect"))
                {
                    continue;
                }
                headers.Add(new string[] { name, header[1] });
            }
            if (lengthHeader != null || body.Length > 0)
            {
                headers.Add(new string[] { "Content-Length", body.Length.ToString(CultureInfo.InvariantCulture) });
            }
            headers.Add(new string[] { "Accept-Encoding", "identity" });
            headers.Add(new string[] { "Connection", "close" });

            HttpMessage response;
            try
            {
                response = Upstream.Send(host, method + " " + target + " HTTP/1.1", headers, body, method == "HEAD");
            }
            catch (Exception error)
            {
                Interlocked.Increment(ref forwardErrors);
                RecordError("Could not reach " + host + ": " + Http.Describe(error));
                Http.WriteSimple(game, 502, "Bad Gateway", "The temporary proxy could not reach the game server.");
                return false;
            }

            if (redirect != null && response.StatusCode >= 300 && response.StatusCode < 400)
            {
                // The page holding the token comes with the next request: remember which banner it belongs to
                lock (Sync)
                {
                    followedRedirects[host] = redirect;
                }
            }
            if (path.EndsWith("/gacha/get_list", StringComparison.OrdinalIgnoreCase))
            {
                // Only for the console: never in the way of the game's answer
                try
                {
                    NoteGameList(query, request, response);
                }
                catch (Exception)
                {
                }
            }
            string contentType = response.Get("Content-Type");
            if (contentType != null && contentType.IndexOf("text/html", StringComparison.OrdinalIgnoreCase) >= 0
                && response.Get("Content-Encoding") == null && response.Body.Length > 0 && response.Body.Length <= 8 * 1024 * 1024)
            {
                NotePage(host, redirect, response.Body, userAgent);
            }

            List<string[]> answerHeaders = new List<string[]>();
            foreach (string[] header in response.Headers)
            {
                if (Http.IsHopByHop(header[0]) || Http.Is(header[0], "Content-Length"))
                {
                    continue;
                }
                answerHeaders.Add(header);
            }
            bool noBody = Http.HasNoBody(method, response.StatusCode);
            if (method == "HEAD")
            {
                string original = response.Get("Content-Length");
                if (original != null)
                {
                    answerHeaders.Add(new string[] { "Content-Length", original });
                }
            }
            else if (!noBody)
            {
                answerHeaders.Add(new string[] { "Content-Length", response.Body.Length.ToString(CultureInfo.InvariantCulture) });
            }
            answerHeaders.Add(new string[] { "Connection", close ? "close" : "keep-alive" });
            Http.WriteHead(game, Http.StatusLine(response), answerHeaders);
            if (!noBody && response.Body.Length > 0)
            {
                game.Write(response.Body, 0, response.Body.Length);
            }
            game.Flush();
            return !close;
        }

        // The game's own headers of a list request, as the download replays them (the connection ones left out)
        private static List<string[]> ReplayableHeaders(HttpMessage request)
        {
            List<string[]> kept = new List<string[]>();
            foreach (string[] header in request.Headers)
            {
                string name = header[0];
                if (Http.IsHopByHop(name) || Http.Is(name, "Host") || Http.Is(name, "Content-Length") || Http.Is(name, "Accept-Encoding")
                    || Http.Is(name, "If-None-Match") || Http.Is(name, "If-Modified-Since") || Http.Is(name, "If-Range") || Http.Is(name, "Expect"))
                {
                    continue;
                }
                kept.Add(new string[] { name, header[1] });
            }
            return kept;
        }

        // One line about a list request of the game and its answer. The query holds the page, the cursor and a time
        // only (the token is in a header); cookies give their names only.
        private static void NoteGameList(string query, HttpMessage request, HttpMessage response)
        {
            StringBuilder note = new StringBuilder();
            string page = QueryValue(query, "page");
            string cursor = QueryValue(query, "cursor");
            note.Append("page ").Append(page == null ? "(not sent)" : Diagnostics.Preview(page, 8));
            note.Append(", cursor ").Append(cursor == null ? "(not sent)" : Diagnostics.DescribeText(cursor));
            note.Append(", query '").Append(Diagnostics.SafeQuery(query)).Append('\'');
            note.Append(", headers ").Append(Diagnostics.HeaderNames(request.Headers));
            note.Append(", cookies ").Append(Diagnostics.CookieNames(request.Get("Cookie")));
            note.Append(" -> HTTP ").Append(response.StatusCode.ToString(CultureInfo.InvariantCulture));
            note.Append(", ").Append(Diagnostics.DescribeAnswer(response.Get("Content-Encoding") == null ? response.Body : null));
            string setCookies = Diagnostics.SetCookieNames(response.Headers);
            if (setCookies != "none")
            {
                note.Append(", sets cookies ").Append(setCookies);
            }
            lock (Sync)
            {
                if (gameListNotes.Count < 80)
                {
                    gameListNotes.Add(note.ToString());
                }
            }
        }

        private static string QueryValue(string query, string name)
        {
            foreach (string pair in query.Split('&'))
            {
                int equals = pair.IndexOf('=');
                string key = Unescape(equals < 0 ? pair : pair.Substring(0, equals));
                if (key == name)
                {
                    return equals < 0 ? "" : Unescape(pair.Substring(equals + 1));
                }
            }
            return null;
        }

        private static RedirectInfo ParseRedirect(string query)
        {
            RedirectInfo info = new RedirectInfo();
            info.AtUtc = DateTime.UtcNow;
            foreach (string pair in query.Split('&'))
            {
                int equals = pair.IndexOf('=');
                if (equals <= 0)
                {
                    continue;
                }
                string name = Unescape(pair.Substring(0, equals));
                string value = Clean(Unescape(pair.Substring(equals + 1)));
                if (name == "pool_id")
                {
                    info.PoolId = value;
                }
                else if (name == "role_id")
                {
                    info.RoleId = value;
                }
                else if (name == "world_id")
                {
                    info.WorldId = value;
                }
                else if (name == "region")
                {
                    info.Region = value;
                }
                else if (name == "lang")
                {
                    info.Lang = value;
                }
            }
            return info;
        }

        private static string Unescape(string value)
        {
            try
            {
                return Uri.UnescapeDataString(value.Replace('+', ' '));
            }
            catch (Exception)
            {
                return value;
            }
        }

        // Only plain identifiers are kept (they end up in a file name and in the export)
        private static string Clean(string value)
        {
            if (value == null)
            {
                return null;
            }
            value = value.Trim();
            return ValuePattern.IsMatch(value) ? value : null;
        }

        // An HTML page of a pull history host: its token belongs to the banner of the redirect it answers, or of the
        // redirect that sent the game to it
        private static void NotePage(string host, RedirectInfo redirect, byte[] body, string userAgent)
        {
            string html = Encoding.UTF8.GetString(body);
            Match token = TokenPattern.Match(html);
            if (!token.Success)
            {
                return;
            }
            string tokenValue = token.Groups[1].Value.Replace("\\/", "/");
            Match listUrl = ListUrlPattern.Match(html);
            string listValue = listUrl.Success ? listUrl.Groups[1].Value.Replace("\\/", "/") : null;
            lock (Sync)
            {
                if (redirect == null)
                {
                    RedirectInfo followed;
                    if (followedRedirects.TryGetValue(host, out followed))
                    {
                        followedRedirects.Remove(host);
                        if ((DateTime.UtcNow - followed.AtUtc).TotalSeconds <= 120)
                        {
                            redirect = followed;
                        }
                    }
                }
                BannerCapture existing = FindByToken(host, tokenValue);
                if (existing != null)
                {
                    // A page beats a token only seen on a list request (whose banner is at best a guess), never the
                    // other way round
                    if ((existing.PoolId == null || existing.Source != "page") && redirect != null && redirect.PoolId != null)
                    {
                        Apply(existing, redirect);
                        existing.Source = "page";
                    }
                    if (existing.ListUrl == null && listValue != null)
                    {
                        existing.ListUrl = listValue;
                    }
                    return;
                }
                tokensFound++;
                BannerCapture capture = NewCapture(host, tokenValue, listValue, userAgent, "page");
                if (redirect != null)
                {
                    Apply(capture, redirect);
                }
                captures.Add(capture);
            }
        }

        // A list request of the page. A token not seen on a page yet (the page could not be read, or came from the
        // cache) gets the banner the game opened last on this host, if that was at most 2 minutes ago.
        private static void NoteListRequest(string host, string token, string path, string userAgent, List<string[]> gameHeaders, string target, string query)
        {
            if (token.Length < 8)
            {
                return;
            }
            int pageNumber;
            bool laterPage = int.TryParse(QueryValue(query, "page"), NumberStyles.None, CultureInfo.InvariantCulture, out pageNumber) && pageNumber >= 2;
            lock (Sync)
            {
                BannerCapture existing = FindByToken(host, token);
                if (existing != null)
                {
                    // The latest one: it carries the cookies the server set on the game's earlier requests
                    existing.GameHeaders = gameHeaders;
                    if (laterPage)
                    {
                        existing.GamePageTarget = target;
                        existing.GamePageHeaders = gameHeaders;
                    }
                    if (existing.ListUrl == null)
                    {
                        existing.ListUrl = path;
                    }
                    if (existing.UserAgent == null)
                    {
                        existing.UserAgent = userAgent;
                    }
                    return;
                }
                tokensFound++;
                BannerCapture capture = NewCapture(host, token, path, userAgent, "list request");
                capture.GameHeaders = gameHeaders;
                if (laterPage)
                {
                    capture.GamePageTarget = target;
                    capture.GamePageHeaders = gameHeaders;
                }
                RedirectInfo last;
                if (lastRedirects.TryGetValue(host, out last) && (DateTime.UtcNow - last.AtUtc).TotalSeconds <= 120)
                {
                    Apply(capture, last);
                }
                captures.Add(capture);
            }
        }

        private static BannerCapture FindByToken(string host, string token)
        {
            foreach (BannerCapture capture in captures)
            {
                if (string.Equals(capture.Token, token, StringComparison.Ordinal) && string.Equals(capture.HostName, host, StringComparison.Ordinal))
                {
                    return capture;
                }
            }
            return null;
        }

        private static BannerCapture NewCapture(string host, string token, string listUrl, string userAgent, string source)
        {
            BannerCapture capture = new BannerCapture();
            sequence++;
            capture.Sequence = sequence;
            capture.HostName = host;
            capture.Token = token;
            capture.ListUrl = listUrl;
            capture.UserAgent = userAgent;
            capture.Source = source;
            capture.CapturedAtUtc = DateTime.UtcNow;
            Match region = RegionPattern.Match(host);
            if (region.Success)
            {
                capture.Region = region.Groups[1].Value;
            }
            return capture;
        }

        private static void Apply(BannerCapture capture, RedirectInfo redirect)
        {
            capture.PoolId = redirect.PoolId;
            capture.RoleId = redirect.RoleId;
            capture.WorldId = redirect.WorldId;
            capture.Lang = redirect.Lang;
            if (redirect.Region != null)
            {
                capture.Region = redirect.Region;
            }
        }
    }

    // The cookies of a list request: the game's own, then those the server set on the script's requests
    internal static class Cookies
    {
        public static string Merge(string header, Dictionary<string, string> jar)
        {
            List<string> names = new List<string>();
            Dictionary<string, string> values = new Dictionary<string, string>(StringComparer.Ordinal);
            if (!string.IsNullOrEmpty(header))
            {
                foreach (string part in header.Split(';'))
                {
                    string pair = part.Trim();
                    int equals = pair.IndexOf('=');
                    if (equals <= 0)
                    {
                        continue;
                    }
                    string name = pair.Substring(0, equals).Trim();
                    if (!values.ContainsKey(name))
                    {
                        names.Add(name);
                    }
                    values[name] = pair.Substring(equals + 1).Trim();
                }
            }
            if (jar != null)
            {
                foreach (KeyValuePair<string, string> entry in jar)
                {
                    // Null: a cookie the server deleted, dropped from the game's ones too
                    if (entry.Value == null)
                    {
                        values.Remove(entry.Key);
                        names.Remove(entry.Key);
                        continue;
                    }
                    if (!values.ContainsKey(entry.Key))
                    {
                        names.Add(entry.Key);
                    }
                    values[entry.Key] = entry.Value;
                }
            }
            if (names.Count == 0)
            {
                return null;
            }
            StringBuilder output = new StringBuilder();
            foreach (string name in names)
            {
                if (output.Length > 0)
                {
                    output.Append("; ");
                }
                output.Append(name).Append('=').Append(values[name]);
            }
            return output.ToString();
        }

        public static Dictionary<string, string> Remember(Dictionary<string, string> jar, List<string[]> headers)
        {
            if (jar == null)
            {
                jar = new Dictionary<string, string>(StringComparer.Ordinal);
            }
            foreach (string[] header in headers)
            {
                if (!Http.Is(header[0], "Set-Cookie"))
                {
                    continue;
                }
                string pair = header[1].Split(';')[0].Trim();
                int equals = pair.IndexOf('=');
                if (equals <= 0)
                {
                    continue;
                }
                string name = pair.Substring(0, equals).Trim();
                string value = pair.Substring(equals + 1).Trim();
                bool expired = header[1].IndexOf("max-age=0", StringComparison.OrdinalIgnoreCase) >= 0 || value.Length == 0 || value == "deleted";
                if (expired)
                {
                    jar[name] = null;
                }
                else
                {
                    jar[name] = value;
                }
            }
            return jar;
        }
    }

    // Short printable descriptions for the console. No token ever goes through here, and cookies give their names only.
    public static class Diagnostics
    {
        public static string Preview(string text, int max)
        {
            if (text == null)
            {
                return "(none)";
            }
            StringBuilder output = new StringBuilder();
            foreach (char c in text)
            {
                if (output.Length >= max)
                {
                    output.Append("...");
                    break;
                }
                output.Append(c >= ' ' && c <= '~' ? c : '?');
            }
            return output.ToString();
        }

        private static readonly Regex LongRun = new Regex("[A-Za-z0-9+/=_-]{24,}", RegexOptions.CultureInvariant);

        // Free text of the server's answers, should it ever echo a token: any long run of token characters is hidden
        public static string Redact(string text)
        {
            if (string.IsNullOrEmpty(text))
            {
                return text;
            }
            return LongRun.Replace(text, new MatchEvaluator(HideRun));
        }

        private static string HideRun(Match run)
        {
            return "<" + run.Length.ToString(CultureInfo.InvariantCulture) + " chars hidden>";
        }

        public static string DescribeText(string text)
        {
            if (text == null)
            {
                return "(none)";
            }
            if (text.Length == 0)
            {
                return "empty";
            }
            return "'" + Preview(text, 48) + "' (" + text.Length.ToString(CultureInfo.InvariantCulture) + " chars)";
        }

        // A query as sent, with the values of the page, the cursor and the time only (the game's list requests carry
        // nothing else; any other value is replaced by its length)
        public static string SafeQuery(string query)
        {
            if (string.IsNullOrEmpty(query))
            {
                return "";
            }
            List<string> parts = new List<string>();
            foreach (string pair in query.Split('&'))
            {
                int equals = pair.IndexOf('=');
                string name = equals < 0 ? pair : pair.Substring(0, equals);
                if (name == "page" || name == "cursor" || name == "t")
                {
                    parts.Add(pair);
                }
                else if (equals < 0)
                {
                    parts.Add("(" + pair.Length.ToString(CultureInfo.InvariantCulture) + " chars)");
                }
                else
                {
                    parts.Add(name + "=(" + (pair.Length - equals - 1).ToString(CultureInfo.InvariantCulture) + " chars)");
                }
            }
            return Preview(string.Join("&", parts.ToArray()), 400);
        }

        // A request target: its path, and its query as SafeQuery shows it
        public static string SafeTarget(string target)
        {
            if (target == null)
            {
                return "(none)";
            }
            int mark = target.IndexOf('?');
            return mark < 0 ? Preview(target, 200) : Preview(target.Substring(0, mark), 200) + "?" + SafeQuery(target.Substring(mark + 1));
        }

        internal static string HeaderNames(List<string[]> headers)
        {
            List<string> names = new List<string>();
            foreach (string[] header in headers)
            {
                names.Add(Preview(header[0], 40));
            }
            return names.Count == 0 ? "none" : string.Join(", ", names.ToArray());
        }

        public static string CookieNames(string header)
        {
            List<string> names = new List<string>();
            if (!string.IsNullOrEmpty(header))
            {
                foreach (string part in header.Split(';'))
                {
                    string pair = part.Trim();
                    int equals = pair.IndexOf('=');
                    if (equals > 0)
                    {
                        names.Add(Preview(pair.Substring(0, equals).Trim(), 32));
                    }
                }
            }
            return names.Count == 0 ? "none" : string.Join(", ", names.ToArray());
        }

        internal static string SetCookieNames(List<string[]> headers)
        {
            List<string> names = new List<string>();
            foreach (string[] header in headers)
            {
                if (Http.Is(header[0], "Set-Cookie"))
                {
                    string pair = header[1].Split(';')[0];
                    int equals = pair.IndexOf('=');
                    if (equals > 0)
                    {
                        names.Add(Preview(pair.Substring(0, equals).Trim(), 32));
                    }
                }
            }
            return names.Count == 0 ? "none" : string.Join(", ", names.ToArray());
        }

        internal static string DescribeAnswer(byte[] body)
        {
            if (body == null)
            {
                return "compressed answer";
            }
            if (body.Length == 0)
            {
                return "empty answer";
            }
            object parsed;
            try
            {
                parsed = Json.Parse(Encoding.UTF8.GetString(body));
            }
            catch (Exception)
            {
                return "not JSON (" + body.Length.ToString(CultureInfo.InvariantCulture) + " bytes)";
            }
            return DescribeListAnswer(parsed);
        }

        // An answer body: its list answer when it is JSON, else its length and start (an error page)
        public static string DescribeBody(string body)
        {
            if (string.IsNullOrEmpty(body))
            {
                return "empty answer";
            }
            object parsed;
            try
            {
                parsed = Json.Parse(body);
            }
            catch (Exception)
            {
                return "not JSON (" + body.Length.ToString(CultureInfo.InvariantCulture) + " chars): '" + Preview(Diagnostics.Redact(body), 120) + "'";
            }
            return DescribeListAnswer(parsed);
        }

        // The parts of a list answer that drive the paging
        public static string DescribeListAnswer(object parsed)
        {
            IDictionary root = Json.Plain(parsed) as IDictionary;
            if (root == null)
            {
                return "JSON " + Json.Describe(parsed);
            }
            StringBuilder note = new StringBuilder();
            note.Append("code ").Append(root.Contains("code") ? Json.Describe(root["code"]) : "(none)");
            foreach (string messageKey in new string[] { "desc", "msg", "message" })
            {
                string message = root.Contains(messageKey) ? Json.Plain(root[messageKey]) as string : null;
                if (!string.IsNullOrEmpty(message))
                {
                    note.Append(", ").Append(messageKey).Append(" '").Append(Preview(Redact(message), 80)).Append('\'');
                }
            }
            IDictionary data = root.Contains("data") ? Json.Plain(root["data"]) as IDictionary : null;
            if (data == null)
            {
                note.Append(", data ").Append(root.Contains("data") ? Json.Describe(root["data"]) : "(none)");
                return note.ToString();
            }
            note.Append(", data ").Append(Json.Describe(data));
            note.Append(", total_page ").Append(data.Contains("total_page") ? Json.Describe(data["total_page"]) : "(none)");
            note.Append(", next_cursor ").Append(data.Contains("next_cursor") ? Json.Describe(data["next_cursor"]) : "(none)");
            note.Append(", log_data ").Append(data.Contains("log_data") ? Json.Describe(data["log_data"]) : "(none)");
            return note.ToString();
        }
    }

    // Downloads one page of a banner from this PC, with the token captured for it
    public static class GachaClient
    {
        private const string DefaultListUrl = "/server/index.php/gacha/get_list";
        private const string DefaultUserAgent = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36";
        private static readonly Regex LangPattern = new Regex("^[A-Za-z_]{1,16}$", RegexOptions.CultureInvariant);

        public static GachaPage FetchPage(BannerCapture capture, int page, string cursor)
        {
            GachaPage result = new GachaPage();
            try
            {
                if (capture == null || string.IsNullOrEmpty(capture.Token))
                {
                    throw new ArgumentException("No token was captured for this banner.");
                }
                string host = capture.HostName;
                string path = string.IsNullOrEmpty(capture.ListUrl) ? DefaultListUrl : capture.ListUrl;
                if (path.StartsWith("//", StringComparison.Ordinal))
                {
                    path = "https:" + path;
                }
                if (path.StartsWith("https://", StringComparison.OrdinalIgnoreCase))
                {
                    Uri absolute = new Uri(path);
                    host = absolute.Host.ToLowerInvariant();
                    path = absolute.PathAndQuery;
                }
                if (!path.StartsWith("/", StringComparison.Ordinal) || path.IndexOf('#') >= 0)
                {
                    path = DefaultListUrl;
                }
                // The token is only ever sent to the game's own servers
                if (!Http.IsGameHost(host))
                {
                    throw new ArgumentException("Unexpected pull list address: nothing was sent.");
                }
                long now = (long)(DateTime.UtcNow - new DateTime(1970, 1, 1, 0, 0, 0, DateTimeKind.Utc)).TotalMilliseconds;
                string target = path + (path.IndexOf('?') >= 0 ? "&" : "?")
                    + "page=" + page.ToString(CultureInfo.InvariantCulture)
                    + "&cursor=" + Uri.EscapeDataString(cursor == null ? "" : cursor)
                    + "&t=" + now.ToString(CultureInfo.InvariantCulture);
                string lang = capture.Lang != null && LangPattern.IsMatch(capture.Lang) ? capture.Lang : "c_en";

                List<string[]> headers = new List<string[]>();
                headers.Add(new string[] { "Host", host });
                string cookie = null;
                if (capture.GameHeaders != null && capture.GameHeaders.Count > 0 && string.Equals(host, capture.HostName, StringComparison.Ordinal))
                {
                    // The game's own list request, cookies included, with another page: the server may need more than
                    // the token to move on to the next pages
                    foreach (string[] header in capture.GameHeaders)
                    {
                        if (Http.Is(header[0], "Cookie"))
                        {
                            cookie = cookie == null ? header[1] : cookie + "; " + header[1];
                            continue;
                        }
                        headers.Add(new string[] { header[0], header[1] });
                    }
                    result.Replayed = true;
                }
                else
                {
                    headers.Add(new string[] { "User-Agent", string.IsNullOrEmpty(capture.UserAgent) ? DefaultUserAgent : capture.UserAgent });
                    headers.Add(new string[] { "Accept", "application/json, text/plain, */*" });
                    headers.Add(new string[] { "Authorization", "Bearer " + capture.Token });
                    headers.Add(new string[] { "Referer", "https://" + host + "/" + lang + "/gacha" });
                }
                cookie = Cookies.Merge(cookie, capture.Cookies);
                if (cookie != null)
                {
                    headers.Add(new string[] { "Cookie", cookie });
                }
                headers.Add(new string[] { "Accept-Encoding", "identity" });
                headers.Add(new string[] { "Connection", "close" });
                result.SentCookies = Diagnostics.CookieNames(cookie);
                result.SentTarget = target;
                HttpMessage response = Upstream.Send(host, "GET " + target + " HTTP/1.1", headers, null, false);
                // Kept as a browser keeps them, for the next pages
                capture.Cookies = Cookies.Remember(capture.Cookies, response.Headers);
                result.SetCookies = Diagnostics.SetCookieNames(response.Headers);
                result.RetryAfter = response.Get("Retry-After");
                result.StatusCode = response.StatusCode;
                result.Body = Encoding.UTF8.GetString(response.Body);
            }
            catch (Exception error)
            {
                result.Error = Http.Describe(error);
                result.Retryable = error is IOException || error is SocketException || error is TimeoutException;
            }
            return result;
        }

        // Sends again the game's own latest request for a page after the first one, unchanged but for its time: rows
        // in the answer mean that the script's own requests differ from the game's, none that they do not
        public static GachaPage ReplayGamePage(BannerCapture capture)
        {
            GachaPage result = new GachaPage();
            try
            {
                if (capture == null || capture.GamePageTarget == null || capture.GamePageHeaders == null)
                {
                    throw new ArgumentException("the game asked for no page after the first one with this token");
                }
                string host = capture.HostName;
                if (!Http.IsGameHost(host))
                {
                    throw new ArgumentException("Unexpected pull list address: nothing was sent.");
                }
                long now = (long)(DateTime.UtcNow - new DateTime(1970, 1, 1, 0, 0, 0, DateTimeKind.Utc)).TotalMilliseconds;
                string target = capture.GamePageTarget;
                int mark = target.IndexOf('?');
                if (mark >= 0)
                {
                    List<string> parts = new List<string>();
                    foreach (string pair in target.Substring(mark + 1).Split('&'))
                    {
                        parts.Add(pair.StartsWith("t=", StringComparison.Ordinal) ? "t=" + now.ToString(CultureInfo.InvariantCulture) : pair);
                    }
                    target = target.Substring(0, mark + 1) + string.Join("&", parts.ToArray());
                }
                List<string[]> headers = new List<string[]>();
                headers.Add(new string[] { "Host", host });
                string cookie = null;
                foreach (string[] header in capture.GamePageHeaders)
                {
                    if (Http.Is(header[0], "Cookie"))
                    {
                        cookie = header[1];
                    }
                    headers.Add(new string[] { header[0], header[1] });
                }
                headers.Add(new string[] { "Accept-Encoding", "identity" });
                headers.Add(new string[] { "Connection", "close" });
                result.Replayed = true;
                result.SentTarget = target;
                result.SentCookies = Diagnostics.CookieNames(cookie);
                HttpMessage response = Upstream.Send(host, "GET " + target + " HTTP/1.1", headers, null, false);
                result.SetCookies = Diagnostics.SetCookieNames(response.Headers);
                result.StatusCode = response.StatusCode;
                result.Body = Encoding.UTF8.GetString(response.Body);
            }
            catch (Exception error)
            {
                result.Error = Http.Describe(error);
            }
            return result;
        }
    }

    // Minimal JSON reader and writer, the same on Windows PowerShell 5.1 and PowerShell 7: objects keep their key
    // order (OrderedDictionary), integers stay integers (Int64, Decimal beyond), strings are never turned into dates
    public static class Json
    {
        public static object Parse(string text)
        {
            if (text == null)
            {
                throw new FormatException("No JSON text.");
            }
            int index = 0;
            if (text.Length > 0 && text[0] == '\uFEFF')
            {
                index = 1;
            }
            object value = ParseValue(text, ref index, 0);
            SkipWhitespace(text, ref index);
            if (index != text.Length)
            {
                throw new FormatException("Unexpected text after the JSON value.");
            }
            return value;
        }

        public static string Serialize(object value)
        {
            StringBuilder output = new StringBuilder();
            Write(output, value, 0);
            output.Append('\n');
            return output.ToString();
        }

        // The JSON value as Python's str() would print it (used for cursors)
        public static string ToPlainString(object value)
        {
            value = Unwrap(value);
            if (value == null)
            {
                return "";
            }
            if (value is bool)
            {
                return (bool)value ? "True" : "False";
            }
            if (value is double)
            {
                return ((double)value).ToString("R", CultureInfo.InvariantCulture);
            }
            return Convert.ToString(value, CultureInfo.InvariantCulture);
        }

        // The JSON value as the game's page puts it in a query (its fetch helper): strings as they are, numbers and
        // booleans as JavaScript prints them, objects and arrays as compact JSON
        public static string ToQueryValue(object value)
        {
            value = Unwrap(value);
            if (value == null)
            {
                return "";
            }
            string text = value as string;
            if (text != null)
            {
                return text;
            }
            if (value is bool)
            {
                return (bool)value ? "true" : "false";
            }
            if (value is IDictionary || value is IEnumerable)
            {
                StringBuilder output = new StringBuilder();
                WriteCompact(output, value);
                return output.ToString();
            }
            return ToPlainString(value);
        }

        // The type of a JSON value and a short preview, for the console
        public static string Describe(object value)
        {
            value = Unwrap(value);
            if (value == null)
            {
                return "null";
            }
            string text = value as string;
            if (text != null)
            {
                if (text.Length == 0)
                {
                    return "string empty";
                }
                return "string '" + Diagnostics.Preview(Diagnostics.Redact(text), 48) + "' (" + text.Length.ToString(CultureInfo.InvariantCulture) + " chars)";
            }
            if (value is bool)
            {
                return (bool)value ? "true" : "false";
            }
            IDictionary dictionary = value as IDictionary;
            if (dictionary != null)
            {
                List<string> keys = new List<string>();
                foreach (object key in dictionary.Keys)
                {
                    if (keys.Count >= 12)
                    {
                        keys.Add("...");
                        break;
                    }
                    keys.Add(Diagnostics.Preview(Convert.ToString(Unwrap(key), CultureInfo.InvariantCulture), 24));
                }
                return "object {" + string.Join(", ", keys.ToArray()) + "}";
            }
            ICollection collection = value as ICollection;
            if (collection != null)
            {
                return "list of " + collection.Count.ToString(CultureInfo.InvariantCulture);
            }
            return "number " + Diagnostics.Preview(ToPlainString(value), 32);
        }

        internal static object Plain(object value)
        {
            return Unwrap(value);
        }

        // max(1, int(value or 1)), capped
        public static int ToPageCount(object value)
        {
            value = Unwrap(value);
            double number;
            if (value == null || value is bool)
            {
                return 1;
            }
            if (value is string)
            {
                if (!double.TryParse(((string)value).Trim(), NumberStyles.Float, CultureInfo.InvariantCulture, out number))
                {
                    return 1;
                }
            }
            else
            {
                try
                {
                    number = Convert.ToDouble(value, CultureInfo.InvariantCulture);
                }
                catch (Exception)
                {
                    return 1;
                }
            }
            if (double.IsNaN(number) || number < 1)
            {
                return 1;
            }
            return number > 100000 ? 100000 : (int)number;
        }

        public static bool IsZero(object value)
        {
            value = Unwrap(value);
            if (value == null || value is bool)
            {
                return false;
            }
            return Convert.ToString(value, CultureInfo.InvariantCulture).Trim() == "0";
        }

        private static object Unwrap(object value)
        {
            // PowerShell may hand over values wrapped in a PSObject: read its BaseObject without referencing PowerShell
            while (value != null && value.GetType().FullName == "System.Management.Automation.PSObject")
            {
                PropertyInfo baseObject = value.GetType().GetProperty("BaseObject");
                object inner = baseObject == null ? null : baseObject.GetValue(value, null);
                if (inner == null || object.ReferenceEquals(inner, value))
                {
                    break;
                }
                value = inner;
            }
            return value;
        }

        private static void SkipWhitespace(string text, ref int index)
        {
            while (index < text.Length && (text[index] == ' ' || text[index] == '\t' || text[index] == '\n' || text[index] == '\r'))
            {
                index++;
            }
        }

        private static object ParseValue(string text, ref int index, int depth)
        {
            if (depth > 64)
            {
                throw new FormatException("JSON nested too deeply.");
            }
            SkipWhitespace(text, ref index);
            if (index >= text.Length)
            {
                throw new FormatException("Unexpected end of JSON.");
            }
            char c = text[index];
            if (c == '{')
            {
                return ParseObject(text, ref index, depth);
            }
            if (c == '[')
            {
                return ParseArray(text, ref index, depth);
            }
            if (c == '"')
            {
                return ParseString(text, ref index);
            }
            if (c == 't')
            {
                Expect(text, ref index, "true");
                return true;
            }
            if (c == 'f')
            {
                Expect(text, ref index, "false");
                return false;
            }
            if (c == 'n')
            {
                Expect(text, ref index, "null");
                return null;
            }
            return ParseNumber(text, ref index);
        }

        private static void Expect(string text, ref int index, string word)
        {
            if (string.CompareOrdinal(text, index, word, 0, word.Length) != 0)
            {
                throw new FormatException("Invalid JSON value.");
            }
            index += word.Length;
        }

        private static OrderedDictionary ParseObject(string text, ref int index, int depth)
        {
            OrderedDictionary result = new OrderedDictionary(StringComparer.Ordinal);
            index++;
            SkipWhitespace(text, ref index);
            if (index < text.Length && text[index] == '}')
            {
                index++;
                return result;
            }
            while (true)
            {
                SkipWhitespace(text, ref index);
                if (index >= text.Length || text[index] != '"')
                {
                    throw new FormatException("Expected a property name.");
                }
                string key = ParseString(text, ref index);
                SkipWhitespace(text, ref index);
                if (index >= text.Length || text[index] != ':')
                {
                    throw new FormatException("Expected a colon.");
                }
                index++;
                object value = ParseValue(text, ref index, depth + 1);
                if (result.Contains(key))
                {
                    result.Remove(key);
                }
                result.Add(key, value);
                SkipWhitespace(text, ref index);
                if (index >= text.Length)
                {
                    throw new FormatException("Unexpected end of JSON.");
                }
                if (text[index] == ',')
                {
                    index++;
                    continue;
                }
                if (text[index] == '}')
                {
                    index++;
                    return result;
                }
                throw new FormatException("Expected a comma or a closing brace.");
            }
        }

        private static List<object> ParseArray(string text, ref int index, int depth)
        {
            List<object> result = new List<object>();
            index++;
            SkipWhitespace(text, ref index);
            if (index < text.Length && text[index] == ']')
            {
                index++;
                return result;
            }
            while (true)
            {
                result.Add(ParseValue(text, ref index, depth + 1));
                SkipWhitespace(text, ref index);
                if (index >= text.Length)
                {
                    throw new FormatException("Unexpected end of JSON.");
                }
                if (text[index] == ',')
                {
                    index++;
                    continue;
                }
                if (text[index] == ']')
                {
                    index++;
                    return result;
                }
                throw new FormatException("Expected a comma or a closing bracket.");
            }
        }

        private static string ParseString(string text, ref int index)
        {
            index++;
            StringBuilder result = new StringBuilder();
            while (true)
            {
                if (index >= text.Length)
                {
                    throw new FormatException("Unterminated string.");
                }
                char c = text[index];
                index++;
                if (c == '"')
                {
                    return result.ToString();
                }
                if (c != '\\')
                {
                    result.Append(c);
                    continue;
                }
                if (index >= text.Length)
                {
                    throw new FormatException("Unterminated string.");
                }
                char escape = text[index];
                index++;
                switch (escape)
                {
                    case '"': result.Append('"'); break;
                    case '\\': result.Append('\\'); break;
                    case '/': result.Append('/'); break;
                    case 'b': result.Append('\b'); break;
                    case 'f': result.Append('\f'); break;
                    case 'n': result.Append('\n'); break;
                    case 'r': result.Append('\r'); break;
                    case 't': result.Append('\t'); break;
                    case 'u':
                        if (index + 4 > text.Length)
                        {
                            throw new FormatException("Invalid unicode escape.");
                        }
                        result.Append((char)int.Parse(text.Substring(index, 4), NumberStyles.AllowHexSpecifier, CultureInfo.InvariantCulture));
                        index += 4;
                        break;
                    default:
                        throw new FormatException("Invalid escape sequence.");
                }
            }
        }

        private static object ParseNumber(string text, ref int index)
        {
            int start = index;
            while (index < text.Length)
            {
                char c = text[index];
                if ((c >= '0' && c <= '9') || c == '-' || c == '+' || c == '.' || c == 'e' || c == 'E')
                {
                    index++;
                    continue;
                }
                break;
            }
            string number = text.Substring(start, index - start);
            if (number.Length == 0)
            {
                throw new FormatException("Invalid JSON value.");
            }
            bool integer = number.IndexOf('.') < 0 && number.IndexOf('e') < 0 && number.IndexOf('E') < 0;
            if (integer)
            {
                long whole;
                if (long.TryParse(number, NumberStyles.AllowLeadingSign, CultureInfo.InvariantCulture, out whole))
                {
                    return whole;
                }
                decimal large;
                if (decimal.TryParse(number, NumberStyles.AllowLeadingSign, CultureInfo.InvariantCulture, out large))
                {
                    return large;
                }
            }
            double real;
            if (double.TryParse(number, NumberStyles.Float, CultureInfo.InvariantCulture, out real))
            {
                return real;
            }
            throw new FormatException("Invalid number.");
        }

        private static void Write(StringBuilder output, object value, int indent)
        {
            value = Unwrap(value);
            if (value == null || value is DBNull)
            {
                output.Append("null");
                return;
            }
            string text = value as string;
            if (text != null)
            {
                WriteString(output, text);
                return;
            }
            if (value is char)
            {
                WriteString(output, value.ToString());
                return;
            }
            if (value is bool)
            {
                output.Append((bool)value ? "true" : "false");
                return;
            }
            if (value is int || value is long || value is short || value is byte || value is sbyte || value is uint || value is ulong || value is ushort || value is decimal)
            {
                output.Append(Convert.ToString(value, CultureInfo.InvariantCulture));
                return;
            }
            if (value is double || value is float)
            {
                double number = Convert.ToDouble(value, CultureInfo.InvariantCulture);
                if (double.IsNaN(number) || double.IsInfinity(number))
                {
                    output.Append("null");
                }
                else
                {
                    output.Append(number.ToString("R", CultureInfo.InvariantCulture));
                }
                return;
            }
            IDictionary dictionary = value as IDictionary;
            if (dictionary != null)
            {
                WriteObject(output, dictionary, indent);
                return;
            }
            IEnumerable list = value as IEnumerable;
            if (list != null)
            {
                WriteArray(output, list, indent);
                return;
            }
            WriteString(output, Convert.ToString(value, CultureInfo.InvariantCulture));
        }

        private static void WriteCompact(StringBuilder output, object value)
        {
            value = Unwrap(value);
            IDictionary dictionary = value as IDictionary;
            if (dictionary != null)
            {
                output.Append('{');
                bool firstEntry = true;
                foreach (DictionaryEntry entry in dictionary)
                {
                    if (!firstEntry)
                    {
                        output.Append(',');
                    }
                    firstEntry = false;
                    WriteString(output, Convert.ToString(Unwrap(entry.Key), CultureInfo.InvariantCulture));
                    output.Append(':');
                    WriteCompact(output, entry.Value);
                }
                output.Append('}');
                return;
            }
            IEnumerable list = value as IEnumerable;
            if (list != null && !(value is string))
            {
                output.Append('[');
                bool firstItem = true;
                foreach (object item in list)
                {
                    if (!firstItem)
                    {
                        output.Append(',');
                    }
                    firstItem = false;
                    WriteCompact(output, item);
                }
                output.Append(']');
                return;
            }
            Write(output, value, 0);
        }

        private static void WriteObject(StringBuilder output, IDictionary dictionary, int indent)
        {
            if (dictionary.Count == 0)
            {
                output.Append("{}");
                return;
            }
            output.Append("{\n");
            bool first = true;
            foreach (DictionaryEntry entry in dictionary)
            {
                if (!first)
                {
                    output.Append(",\n");
                }
                first = false;
                output.Append(' ', (indent + 1) * 2);
                WriteString(output, Convert.ToString(Unwrap(entry.Key), CultureInfo.InvariantCulture));
                output.Append(": ");
                Write(output, entry.Value, indent + 1);
            }
            output.Append('\n').Append(' ', indent * 2).Append('}');
        }

        private static void WriteArray(StringBuilder output, IEnumerable list, int indent)
        {
            bool first = true;
            foreach (object item in list)
            {
                output.Append(first ? "[\n" : ",\n");
                first = false;
                output.Append(' ', (indent + 1) * 2);
                Write(output, item, indent + 1);
            }
            if (first)
            {
                output.Append("[]");
                return;
            }
            output.Append('\n').Append(' ', indent * 2).Append(']');
        }

        private static void WriteString(StringBuilder output, string text)
        {
            output.Append('"');
            foreach (char c in text)
            {
                switch (c)
                {
                    case '"': output.Append("\\\""); break;
                    case '\\': output.Append("\\\\"); break;
                    case '\n': output.Append("\\n"); break;
                    case '\r': output.Append("\\r"); break;
                    case '\t': output.Append("\\t"); break;
                    case '\b': output.Append("\\b"); break;
                    case '\f': output.Append("\\f"); break;
                    default:
                        if (c < ' ' || c == '\u2028' || c == '\u2029')
                        {
                            output.Append("\\u").Append(((int)c).ToString("x4", CultureInfo.InvariantCulture));
                        }
                        else
                        {
                            output.Append(c);
                        }
                        break;
                }
            }
            output.Append('"');
        }
    }
}
'@

    function Write-Title {
        param([string]$Text)
        Write-Host ''
        Write-Host $Text -ForegroundColor Cyan
    }

    function Write-Done {
        param([string]$Text)
        Write-Host ('  ' + $Text) -ForegroundColor Green
    }

    function Write-Attention {
        param([string]$Text)
        Write-Host $Text -ForegroundColor Yellow
    }

    function Import-HelperTypes {
        # Compiled types cannot be replaced in a PowerShell session: the hash of the source they were compiled from is
        # kept in the session, so that a run of another version of the script in the same window never uses old code
        $sha = [System.Security.Cryptography.SHA256]::Create()
        try {
            $hash = [BitConverter]::ToString($sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($CSharpSource))) -replace '-', ''
        } finally {
            $sha.Dispose()
        }
        $slot = 'WebsiteValdi.SpExport1.SourceHash'
        if ($null -eq ('WebsiteValdi.SpExport1.CaptureProxy' -as [type])) {
            Add-Type -TypeDefinition $CSharpSource -Language CSharp -IgnoreWarnings
            [AppDomain]::CurrentDomain.SetData($slot, $hash)
            return
        }
        # Already compiled in this window by an earlier run: reused only when it is the same helper code
        if ([string][AppDomain]::CurrentDomain.GetData($slot) -ne $hash) {
            throw (New-Object System.OperationCanceledException('This PowerShell window already ran another version of this script, whose helper code cannot be replaced: open a new PowerShell window and run the command there. Nothing was changed.'))
        }
    }

    # The AutoConfigURL value as stored ("%VAR%" left as it is, Value $null when there is none) and its registry type
    function Get-AutoConfigSetting {
        $setting = @{ Value = $null; Kind = 'String' }
        $key = [Microsoft.Win32.Registry]::CurrentUser.OpenSubKey($InternetSettingsKey, $false)
        if ($null -eq $key) {
            return $setting
        }
        try {
            $setting['Value'] = $key.GetValue('AutoConfigURL', $null, [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames)
            # GetValueKind throws when the value does not exist
            if ($null -ne $setting['Value']) {
                $setting['Kind'] = [string]$key.GetValueKind('AutoConfigURL')
            }
        } finally {
            $key.Close()
        }
        return $setting
    }

    # Kind: String or ExpandString, the type of a previous value put back; anything else is written as String
    function Set-AutoConfigUrl {
        param($Value, [string]$Kind = 'String', [switch]$Remove)
        $valueKind = [Microsoft.Win32.RegistryValueKind]::String
        if ($Kind -eq 'ExpandString') {
            $valueKind = [Microsoft.Win32.RegistryValueKind]::ExpandString
        }
        $key = [Microsoft.Win32.Registry]::CurrentUser.CreateSubKey($InternetSettingsKey)
        try {
            if ($Remove) {
                $key.DeleteValue('AutoConfigURL', $false)
            } else {
                $key.SetValue('AutoConfigURL', [string]$Value, $valueKind)
            }
        } finally {
            $key.Close()
        }
        [WebsiteValdi.SpExport1.NativeMethods]::RefreshInternetSettings()
    }

    # A manual proxy (ProxyEnable 1 with a ProxyServer: Clash or v2rayN in system proxy mode, for example) is not used
    # while the automatic setup script points to the temporary proxy, which answers DIRECT for every other host. Read
    # before anything is changed (the helper code is not loaded yet), and never changed. True to go on.
    function Confirm-ManualProxy {
        $server = ''
        try {
            $key = [Microsoft.Win32.Registry]::CurrentUser.OpenSubKey($InternetSettingsKey, $false)
            if ($null -ne $key) {
                try {
                    $enabled = $key.GetValue('ProxyEnable', 0)
                    if ($enabled -is [int] -and $enabled -ne 0) {
                        $server = ([string]$key.GetValue('ProxyServer', '')).Trim()
                    }
                } finally {
                    $key.Close()
                }
            }
        } catch {
            Write-Verbose $_.Exception.Message
        }
        if ($server -eq '') {
            return $true
        }
        Write-Attention ('A manual proxy is set in Windows: ' + $server + ' (Clash or v2rayN in system proxy mode, for example).')
        Write-Host '  While the script runs (a few minutes), programs that follow the Windows proxy settings connect directly'
        Write-Host ('  instead of through ' + $server + ', and the script itself also reaches the game servers directly.')
        Write-Host '  Your manual proxy settings are not changed: they apply again as soon as the script puts everything back.'
        $answer = Read-Host 'Type Y and press Enter to continue anyway, or just Enter to stop'
        return ($answer -match '^\s*[Yy]\s*$')
    }

    function Save-ProxyState {
        $document = [ordered]@{
            note = 'Written by the WebsiteValdi Silver Palace export script while it runs, to put your proxy setting back if it is interrupted. Safe to delete when the script is not running.'
            had_previous_auto_config_url = [bool]$State['HadPreviousAutoConfigUrl']
            previous_auto_config_url = $State['PreviousAutoConfigUrl']
            previous_auto_config_url_kind = [string]$State['PreviousAutoConfigUrlKind']
            pac_url = $State['PacUrl']
            certificate_thumbprint = $State['Thumbprint']
            created_at = [DateTime]::UtcNow.ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", [Globalization.CultureInfo]::InvariantCulture)
        }
        if (-not (Test-Path -LiteralPath $StateDirectory)) {
            $null = New-Item -ItemType Directory -Path $StateDirectory -Force
        }
        [IO.File]::WriteAllText($StateFile, [WebsiteValdi.SpExport1.Json]::Serialize($document), (New-Object System.Text.UTF8Encoding($false)))
    }

    function Read-ProxyState {
        if (-not (Test-Path -LiteralPath $StateFile)) {
            return $null
        }
        try {
            $parsed = [WebsiteValdi.SpExport1.Json]::Parse([IO.File]::ReadAllText($StateFile))
            if ($parsed -is [System.Collections.IDictionary]) {
                return $parsed
            }
        } catch {
            Write-Attention ('Ignored an unreadable state file (' + $StateFile + ').')
        }
        return $null
    }

    # True when the state file was written less than 24 hours ago; an unreadable date is not fresh
    function Test-FreshState {
        param($Saved)
        try {
            $styles = [Globalization.DateTimeStyles]::AssumeUniversal -bor [Globalization.DateTimeStyles]::AdjustToUniversal
            $createdAt = [DateTime]::ParseExact([string]$Saved['created_at'], "yyyy-MM-dd'T'HH:mm:ss'Z'", [Globalization.CultureInfo]::InvariantCulture, $styles)
        } catch {
            return $false
        }
        $age = [DateTime]::UtcNow - $createdAt
        # A few minutes ahead is still fresh: the clock may have been set back a little since
        return ($age.TotalMinutes -gt -10 -and $age.TotalHours -lt 24)
    }

    function Remove-ProxyState {
        try {
            if (Test-Path -LiteralPath $StateFile) {
                Remove-Item -LiteralPath $StateFile -Force
            }
        } catch {
            Write-Attention ('Could not delete ' + $StateFile + ': ' + $_.Exception.GetBaseException().Message)
        }
    }

    function Open-CertificateStore {
        param([string]$Name, [switch]$Write)
        $store = New-Object System.Security.Cryptography.X509Certificates.X509Store($Name, [System.Security.Cryptography.X509Certificates.StoreLocation]::CurrentUser)
        if ($Write) {
            $store.Open([System.Security.Cryptography.X509Certificates.OpenFlags]::ReadWrite)
        } else {
            $store.Open([System.Security.Cryptography.X509Certificates.OpenFlags]::ReadOnly)
        }
        return $store
    }

    # Thumbprints of the certificates of this script (by their subject) in a store of the current user
    function Get-OwnThumbprints {
        param([string]$StoreName)
        $store = Open-CertificateStore -Name $StoreName
        try {
            foreach ($certificate in $store.Certificates) {
                if ($certificate.Subject -eq $CertificateSubject) {
                    [string]$certificate.Thumbprint
                }
            }
        } finally {
            $store.Close()
        }
    }

    function Test-StoreHas {
        param([string]$StoreName, [string]$Thumbprint)
        $store = Open-CertificateStore -Name $StoreName
        try {
            $found = $store.Certificates.Find([System.Security.Cryptography.X509Certificates.X509FindType]::FindByThumbprint, $Thumbprint, $false)
            return ($found.Count -gt 0)
        } finally {
            $store.Close()
        }
    }

    # Personal store: the certificate and its private key (no Windows dialog)
    function Remove-PersonalCertificate {
        param([string]$Thumbprint)
        if (-not (Test-StoreHas -StoreName 'My' -Thumbprint $Thumbprint)) {
            return $false
        }
        try {
            Remove-Item -LiteralPath ('Cert:\CurrentUser\My\' + $Thumbprint) -DeleteKey
        } catch {
            # Without the certificate drive: the certificate goes, its private key file may stay until Windows cleans it
            $store = Open-CertificateStore -Name 'My' -Write
            try {
                foreach ($certificate in $store.Certificates.Find([System.Security.Cryptography.X509Certificates.X509FindType]::FindByThumbprint, $Thumbprint, $false)) {
                    $store.Remove($certificate)
                }
            } finally {
                $store.Close()
            }
        }
        return (-not (Test-StoreHas -StoreName 'My' -Thumbprint $Thumbprint))
    }

    # Trusted root store: Windows asks the user to confirm the removal
    function Remove-RootCertificate {
        param([string]$Thumbprint)
        $store = Open-CertificateStore -Name 'Root' -Write
        try {
            foreach ($certificate in $store.Certificates.Find([System.Security.Cryptography.X509Certificates.X509FindType]::FindByThumbprint, $Thumbprint, $false)) {
                $store.Remove($certificate)
            }
        } finally {
            $store.Close()
        }
        return (-not (Test-StoreHas -StoreName 'Root' -Thumbprint $Thumbprint))
    }

    # What an interrupted run (window closed, power cut) may have left behind
    function Clear-PreviousRun {
        $cleaned = $false
        $saved = Read-ProxyState
        # The player's own previous value kept by the state file, if any (never one of the temporary addresses)
        $savedPrevious = $null
        $savedKind = 'String'
        if ($null -ne $saved -and $saved['had_previous_auto_config_url'] -eq $true -and $null -ne $saved['previous_auto_config_url']) {
            $savedPrevious = [string]$saved['previous_auto_config_url']
            $savedKind = [string]$saved['previous_auto_config_url_kind']
            if ($savedPrevious -match $OwnPacUrlPattern) {
                $savedPrevious = $null
            }
        }
        $current = (Get-AutoConfigSetting)['Value']
        if ($null -ne $current -and ([string]$current) -match $OwnPacUrlPattern) {
            if ($null -ne $savedPrevious) {
                Set-AutoConfigUrl -Value $savedPrevious -Kind $savedKind
                Write-Done 'Put back your automatic proxy setting, saved by an interrupted run.'
            } else {
                Set-AutoConfigUrl -Remove
                Write-Done 'Removed the temporary proxy setting left by an interrupted run.'
            }
            $cleaned = $true
        } elseif (($null -eq $current -or [string]$current -eq '') -and $null -ne $savedPrevious -and (Test-FreshState -Saved $saved)) {
            # The temporary setting was removed by hand shortly before: the saved one still has to come back. Not from
            # an older state file: the player may have removed their own setting since.
            Set-AutoConfigUrl -Value $savedPrevious -Kind $savedKind
            Write-Done 'Put back your automatic proxy setting, saved by an interrupted run.'
            $cleaned = $true
        }
        # Deleted only once it is of no more use: the setting is no longer the temporary one
        $after = (Get-AutoConfigSetting)['Value']
        if ($null -eq $after -or -not (([string]$after) -match $OwnPacUrlPattern)) {
            Remove-ProxyState
        }

        foreach ($thumbprint in @(Get-OwnThumbprints -StoreName 'My')) {
            if (Remove-PersonalCertificate -Thumbprint $thumbprint) {
                Write-Done 'Deleted a temporary certificate left by an interrupted run (Personal store).'
                $cleaned = $true
            }
        }
        $leftInRoot = @(Get-OwnThumbprints -StoreName 'Root')
        if ($leftInRoot.Count -gt 0) {
            Write-Attention 'A temporary certificate of an interrupted run is still trusted. Windows now asks you to confirm its removal ("WebsiteValdi Silver Palace temporary proxy"): click Yes.'
            foreach ($thumbprint in $leftInRoot) {
                try {
                    if (Remove-RootCertificate -Thumbprint $thumbprint) {
                        Write-Done 'Removed it from the trusted root store.'
                        $cleaned = $true
                    }
                } catch {
                    Write-Attention ('  Not removed (' + $_.Exception.GetBaseException().Message + '). Without its private key nobody can use it, and it expires 2 hours after it was made.')
                }
            }
        }
        if (-not $cleaned) {
            Write-Done 'Nothing was left by a previous run.'
        }
    }

    # True when the certificate says it is not a certification authority
    function Test-LeafCertificate {
        param($Certificate)
        $isLeaf = $false
        foreach ($extension in $Certificate.Extensions) {
            if ($extension -is [System.Security.Cryptography.X509Certificates.X509BasicConstraintsExtension]) {
                $isLeaf = -not $extension.CertificateAuthority
            }
        }
        return $isLeaf
    }

    # True when the certificate has a subject alternative name extension naming the game's hosts
    function Test-GameCertificateNames {
        param($Certificate)
        foreach ($extension in $Certificate.Extensions) {
            if ($null -ne $extension.Oid -and $extension.Oid.Value -eq '2.5.29.17') {
                return ($extension.Format($false).IndexOf('silverpalacegame.com', [StringComparison]::OrdinalIgnoreCase) -ge 0)
            }
        }
        return $false
    }

    function New-TemporaryCertificate {
        if ($null -eq (Get-Command -Name 'New-SelfSignedCertificate' -ErrorAction SilentlyContinue)) {
            throw 'New-SelfSignedCertificate is not available in this PowerShell (it comes with Windows 10 and 11).'
        }
        $now = Get-Date
        $parameters = @{
            Subject = $CertificateSubject
            DnsName = $CertificateDnsName
            CertStoreLocation = 'Cert:\CurrentUser\My'
            Type = 'Custom'
            KeyAlgorithm = 'RSA'
            KeyLength = 2048
            HashAlgorithm = 'SHA256'
            KeyUsage = @('DigitalSignature', 'KeyEncipherment')
            KeyExportPolicy = 'NonExportable'
            NotBefore = $now.AddMinutes(-5)
            NotAfter = $now.AddHours(2)
            FriendlyName = 'WebsiteValdi Silver Palace temporary proxy (removed by the script)'
        }
        $failures = [System.Collections.Generic.List[string]]::new()
        # Not a certification authority (critical basic constraints), server authentication only. The text form of the
        # basic constraints is not documented the same way everywhere ("ca=0" is the documented one): each result is
        # checked before it is used.
        foreach ($basicConstraints in @('ca=0', 'ca=false')) {
            $parameters['TextExtension'] = @(('2.5.29.19={critical}{text}' + $basicConstraints), '2.5.29.37={text}1.3.6.1.5.5.7.3.1')
            try {
                $created = @(New-SelfSignedCertificate @parameters)
            } catch {
                $failures.Add($_.Exception.GetBaseException().Message)
                continue
            }
            if ($created.Count -lt 1) {
                $failures.Add('New-SelfSignedCertificate returned no certificate')
                continue
            }
            $thumbprint = [string]$created[0].Thumbprint
            $State['Thumbprint'] = $thumbprint
            $State['ExpiresAt'] = $now.AddHours(2)

            # Read back from the store with its private key (also works when PowerShell 7 runs the command remotely)
            $store = Open-CertificateStore -Name 'My'
            try {
                $found = $store.Certificates.Find([System.Security.Cryptography.X509Certificates.X509FindType]::FindByThumbprint, $thumbprint, $false)
            } finally {
                $store.Close()
            }
            if ($found.Count -gt 0 -and $found[0].HasPrivateKey -and (Test-LeafCertificate -Certificate $found[0]) -and (Test-GameCertificateNames -Certificate $found[0])) {
                $State['Certificate'] = $found[0]
                Write-Done ('Temporary certificate made (valid until ' + $State['ExpiresAt'].ToString('HH:mm', [Globalization.CultureInfo]::InvariantCulture) + ').')
                return
            }
            # Not the certificate asked for (never trusted): deleted at once
            $null = Remove-PersonalCertificate -Thumbprint $thumbprint
            $State['Thumbprint'] = $null
            $failures.Add('the certificate made with "' + $basicConstraints + '" was not a plain server certificate for ' + $CertificateDnsName)
        }
        throw ('Could not make the temporary certificate: ' + ($failures -join '; '))
    }

    function Add-RootTrust {
        $certificate = $State['Certificate']
        $thumbprint = [string]$State['Thumbprint']
        $grouped = ($thumbprint -replace '(.{8})(?!$)', '$1 ')
        Write-Host ''
        Write-Attention 'Windows now shows a "Security Warning": you are about to install a certificate from a certification authority claiming to represent "WebsiteValdi Silver Palace temporary proxy".'
        Write-Attention ('It is the temporary certificate of this script (thumbprint ' + $grouped + '): click Yes.')
        Write-Host '  It only covers *.silverpalacegame.com, cannot sign certificates for other sites (it is not really a'
        Write-Host '  certification authority), expires in 2 hours and is removed before the download. Click No to stop here.'
        Write-Host '  If the dialog does not show up, look for it on the taskbar.'

        $publicPart = [System.Security.Cryptography.X509Certificates.X509Certificate2]::new([byte[]]$certificate.RawData)
        $State['RootTrustAttempted'] = $true
        $store = Open-CertificateStore -Name 'Root' -Write
        try {
            $store.Add($publicPart)
        } catch {
            throw (New-Object System.OperationCanceledException(('The certificate was not trusted (' + $_.Exception.GetBaseException().Message + '): the script stops here.')))
        } finally {
            $store.Close()
        }
        if (-not (Test-StoreHas -StoreName 'Root' -Thumbprint $thumbprint)) {
            throw (New-Object System.OperationCanceledException('The certificate was not trusted: the script stops here.'))
        }
        Write-Done 'Temporary certificate trusted.'
    }

    function Start-CaptureProxy {
        $port = [WebsiteValdi.SpExport1.CaptureProxy]::Start($State['Certificate'], $MaxConnections)
        $State['ProxyStarted'] = $true
        $State['Port'] = $port
        $State['PacUrl'] = 'http://127.0.0.1:' + $port + '/' + $PacFileName
        Write-Done ('Temporary proxy listening on 127.0.0.1:' + $port + ' (this PC only).')
    }

    function Stop-CaptureProxy {
        if (-not $State['ProxyStarted']) {
            return
        }
        try {
            [WebsiteValdi.SpExport1.CaptureProxy]::Stop()
            Write-Done 'Stopped the temporary proxy.'
        } catch {
            Write-Attention ('Could not stop the temporary proxy: ' + $_.Exception.GetBaseException().Message + ' (it ends with this PowerShell window).')
        }
        $State['ProxyStarted'] = $false
    }

    function Enable-SystemProxy {
        $previous = Get-AutoConfigSetting
        if ($null -ne $previous['Value']) {
            $State['PreviousAutoConfigUrl'] = [string]$previous['Value']
            $State['PreviousAutoConfigUrlKind'] = [string]$previous['Kind']
            $State['HadPreviousAutoConfigUrl'] = $true
        }
        if ([string]$State['PreviousAutoConfigUrl'] -ne '') {
            Write-Host ('  Your automatic proxy setup script (' + $State['PreviousAutoConfigUrl'] + ') is replaced while the script runs, and put back before the download.')
        }
        # Saved before the change, so that an interrupted run can be undone by the next one
        Save-ProxyState
        $State['StateFileWritten'] = $true
        # The helper code keeps what to put back too: it does so by itself if this window is closed with its X button
        [WebsiteValdi.SpExport1.Cleanup]::Arm([string]$State['PacUrl'], [bool]$State['HadPreviousAutoConfigUrl'], [string]$State['PreviousAutoConfigUrl'], [string]$State['PreviousAutoConfigUrlKind'], [string]$StateFile)
        $State['ProxyChanged'] = $true
        Set-AutoConfigUrl -Value $State['PacUrl']
        Write-Done 'Windows now sends the game''s pull history pages (only them) to the temporary proxy.'
    }

    # Puts the proxy setting back through the helper code, in one call and without any dialog (it also stops the
    # temporary proxy)
    function Restore-SystemProxy {
        if (-not $State['ProxyChanged']) {
            return
        }
        $failure = $null
        try {
            $failure = [WebsiteValdi.SpExport1.Cleanup]::Restore()
        } catch {
            $failure = $_.Exception.GetBaseException().Message
        }
        if ([string]$failure -ne '') {
            Write-Attention ('Could not put the proxy setting back: ' + $failure)
            Write-Attention ('Run the script again, or this line: ' + $ManualCleanup)
            return
        }
        $outcome = [string]([WebsiteValdi.SpExport1.Cleanup]::LastOutcome)
        if ($outcome -eq 'restored') {
            Write-Done 'Put back your automatic proxy setup script.'
        } elseif ($outcome -eq 'removed') {
            Write-Done 'Removed the temporary proxy setting.'
        } else {
            Write-Attention '  The automatic proxy setting is no longer the temporary one: left as it is.'
        }
        $State['ProxyChanged'] = $false
        try {
            [WebsiteValdi.SpExport1.Cleanup]::Disarm()
        } catch {
            Write-Verbose $_.Exception.Message
        }
        Remove-ProxyState
    }

    function Remove-TemporaryCertificate {
        $thumbprint = [string]$State['Thumbprint']
        if ($thumbprint -eq '') {
            return
        }
        $certificate = $State['Certificate']
        if ($null -ne $certificate) {
            try { $certificate.Reset() } catch { }
            $State['Certificate'] = $null
        }
        try {
            if (Remove-PersonalCertificate -Thumbprint $thumbprint) {
                Write-Done 'Deleted the temporary certificate and its private key.'
            }
        } catch {
            Write-Attention ('Could not delete the temporary certificate from your Personal store: ' + $_.Exception.GetBaseException().Message)
        }
        if ($State['RootTrustAttempted']) {
            try {
                if (Test-StoreHas -StoreName 'Root' -Thumbprint $thumbprint) {
                    Write-Attention 'Windows now asks you to confirm the removal of the temporary certificate from the trusted root store: click Yes.'
                    if (Remove-RootCertificate -Thumbprint $thumbprint) {
                        Write-Done 'Removed the temporary certificate from the trusted root store.'
                    } else {
                        throw 'it is still there'
                    }
                }
            } catch {
                $expiry = 'in 2 hours'
                if ($null -ne $State['ExpiresAt']) {
                    $expiry = 'at ' + $State['ExpiresAt'].ToString('HH:mm', [Globalization.CultureInfo]::InvariantCulture)
                }
                Write-Attention ('The temporary certificate is still in your trusted root store (' + $_.Exception.GetBaseException().Message + ').')
                Write-Attention ('Its private key is deleted, so nobody can use it, and it expires ' + $expiry + '. Run the script again to remove it (irm "' + $ScriptUrl + '" | iex).')
            }
        }
        $State['Thumbprint'] = $null
    }

    # Informational: asks Windows which proxy it would use for a pull history page
    function Test-SystemProxy {
        Write-Host '  Checking that Windows uses the temporary proxy...'
        $confirmed = $false
        try {
            $probe = [System.Net.WebRequest]::GetSystemWebProxy()
            $via = $probe.GetProxy([Uri]'https://pd-release-eu-gacha.silverpalacegame.com/')
            $confirmed = ($null -ne $via -and $via.Authority -eq ('127.0.0.1:' + $State['Port']))
        } catch {
            Write-Verbose $_.Exception.Message
        }
        # The check made PowerShell itself read the proxy setup script: "script read" counts the other programs only
        $State['PacBaseline'] = [int]([WebsiteValdi.SpExport1.CaptureProxy]::GetStatus().PacRequests)
        if ($confirmed) {
            Write-Done 'Windows confirms it.'
        } else {
            Write-Attention '  Windows did not confirm it (this check is not always reliable): go on, and watch the counters below.'
        }
    }

    function Get-PoolLabel {
        param([string]$PoolId)
        if ($PoolId -eq '' -or $PoolId -eq 'unknown') {
            return 'a banner (unknown pool)'
        }
        if ($KnownPools.ContainsKey($PoolId)) {
            return ($KnownPools[$PoolId] + ' (pool ' + $PoolId + ')')
        }
        return ('banner pool ' + $PoolId)
    }

    function Get-CaptureLabel {
        param($Capture)
        $label = Get-PoolLabel -PoolId ([string]$Capture.PoolId)
        if ([string]$Capture.RoleId -ne '') {
            $label = $label + ', role ' + $Capture.RoleId
        }
        if ([string]$Capture.WorldId -ne '') {
            $label = $label + ', server ' + $Capture.WorldId
        }
        return $label
    }

    function Add-Diagnostic {
        param([string]$Text)
        $DiagnosticLines.Add($Text)
    }

    # Called from the finally of the main try, so that a run stopped by an error or by Ctrl+C keeps its details too
    function Save-Diagnostics {
        if ($DiagnosticLines.Count -eq 0) {
            return
        }
        try {
            $diagnosticPath = Join-Path (Get-DownloadsFolder) 'SilverPalace_diagnostics.txt'
            $diagnosticText = 'Silver Palace export ' + $ScriptVersion + ', ' + [DateTime]::UtcNow.ToString('u', [Globalization.CultureInfo]::InvariantCulture) + [Environment]::NewLine + ($DiagnosticLines -join [Environment]::NewLine) + [Environment]::NewLine
            [IO.File]::WriteAllText($diagnosticPath, $diagnosticText, [System.Text.UTF8Encoding]::new($false))
            Write-Host ('  Details of the download (no token, no cookie value): ' + $diagnosticPath) -ForegroundColor DarkGray
        } catch {
            Write-Verbose $_.Exception.Message
        }
    }

    function Write-Diagnostic {
        param([string]$Text)
        $DiagnosticLines.Add($Text)
        Write-Host ('      ' + $Text) -ForegroundColor DarkGray
    }

    function Show-CaptureProgress {
        param($View)
        foreach ($capture in @([WebsiteValdi.SpExport1.CaptureProxy]::GetCaptures())) {
            $key = [string]$capture.Sequence
            if (-not $View['Seen'].ContainsKey($key)) {
                $View['Seen'][$key] = $true
                Write-Done ('Captured: ' + (Get-CaptureLabel -Capture $capture))
            }
        }
        # The game's own list requests (the page loads the next pages ahead by itself): page, cursor, cookie names and
        # the shape of the answer, saved with the details of the download
        foreach ($note in [WebsiteValdi.SpExport1.CaptureProxy]::TakeGameListNotes()) {
            Add-Diagnostic ('game list request: ' + $note)
        }
        $status = [WebsiteValdi.SpExport1.CaptureProxy]::GetStatus()
        # Without the read made by the check of the script itself
        $pacReads = [Math]::Max(0, $status.PacRequests - $View['PacBaseline'])
        $line = ('  [proxy] script read {0}x | game connections {1} | refused by the game {2} | banner pages {3} | tokens {4} | over the limit {5}' -f $pacReads, $status.GameConnections, $status.TlsFailures, $status.BannerPages, $status.TokensFound, $status.RefusedConnections)
        if ($line -ne $View['LastLine']) {
            Write-Host $line -ForegroundColor DarkGray
            $View['LastLine'] = $line
        }
        # A connection the browser closes early also counts as refused: only a hint when no page got through at all
        if ($status.TlsFailures -ge 2 -and $status.BannerPages -eq 0 -and $status.TokensFound -eq 0 -and -not $View['TlsHint']) {
            $View['TlsHint'] = $true
            Write-Attention '  The game seems not to accept the temporary certificate (it closed its secure connections). Make sure you clicked Yes in the Windows dialog, then close the game completely and start it again.'
            if ([string]$status.LastError -ne '') {
                Write-Host ('  Details: ' + $status.LastError) -ForegroundColor DarkGray
            }
        }
        if ($status.ForwardErrors -gt 0 -and -not $View['ForwardHint']) {
            $View['ForwardHint'] = $true
            Write-Attention '  The temporary proxy could not reach the game server for a page: open the tab again.'
            if ([string]$status.LastError -ne '') {
                Write-Host ('  Details: ' + $status.LastError) -ForegroundColor DarkGray
            }
        }
        if ($status.RefusedConnections -gt 0 -and -not $View['LimitHint']) {
            $View['LimitHint'] = $true
            Write-Attention '  Too many connections at once: close and reopen Revelation Records.'
        }
        if ($status.GameConnections -eq 0 -and -not $View['RestartHint'] -and ((Get-Date) - $View['Started']).TotalSeconds -ge 90) {
            $View['RestartHint'] = $true
            Write-Attention '  Nothing from the game yet. If Silver Palace was already running when the script started, close it completely, start it again and open Revelation Records.'
        }
    }

    function Wait-ForCaptures {
        $View = @{ Seen = @{}; LastLine = ''; TlsHint = $false; ForwardHint = $false; LimitHint = $false; RestartHint = $false; Started = (Get-Date); PacBaseline = [int]$State['PacBaseline'] }
        Write-Title 'Now open the pull history in the game'
        Write-Host '  1. Start Silver Palace (if it was already running, closing and starting it again is the safest).'
        Write-Host '  2. Open Revelation Records and click each banner tab once: waiting for the first page is enough, no need to scroll.'
        Write-Host '  3. Watch the banners appear below, then come back here and press Enter.'
        Write-Host ('  The script stops waiting by itself after ' + $CaptureMinutes + ' minutes. Ctrl+C cancels (everything is put back).')
        Write-Host ''

        $canPoll = $true
        try {
            $null = [Console]::KeyAvailable
        } catch {
            $canPoll = $false
        }
        if (-not $canPoll) {
            # No real console (e.g. PowerShell ISE): no live list
            $null = Read-Host 'Press Enter when you have opened every banner tab'
            Show-CaptureProgress -View $View
            return
        }
        # Keys pressed earlier (a second Enter at the start, or while a dialog was open) must not end the wait
        while ([Console]::KeyAvailable) {
            $null = [Console]::ReadKey($true)
        }
        $deadline = (Get-Date).AddMinutes($CaptureMinutes)
        while ((Get-Date) -lt $deadline) {
            Show-CaptureProgress -View $View
            while ([Console]::KeyAvailable) {
                $key = [Console]::ReadKey($true)
                if ($key.Key -eq [ConsoleKey]::Enter) {
                    Show-CaptureProgress -View $View
                    return
                }
            }
            Start-Sleep -Milliseconds 300
        }
        Write-Attention ('Stopped waiting after ' + $CaptureMinutes + ' minutes: going on with what was captured.')
    }

    # The pages of one banner, newest first, as the game page reads them (see silver-palace-exporter)
    function Get-BannerHistory {
        param($Capture)
        $records = [System.Collections.Generic.List[object]]::new()
        $complete = $false
        $failure = $null
        $page = 1
        $total = 1
        $cursor = ''
        $previousPage = $null
        $previousCursor = $null
        $firstAnswer = ''
        while ($page -le $total) {
            if ($page -gt $MaxPagesPerBanner) {
                $failure = 'stopped after ' + $MaxPagesPerBanner + ' pages'
                break
            }
            Write-Host ("`r    page {0} of {1}   " -f $page, $total) -NoNewline
            # "Too many requests" (the game's own requests count too), a server error or a broken connection: the
            # same page again after a pause, and slower pages from then on
            $attempt = 0
            while ($true) {
                $attempt++
                $failure = $null
                $retry = $false
                $json = $null
                $answer = [WebsiteValdi.SpExport1.GachaClient]::FetchPage($Capture, $page, $cursor)
                if ([string]$answer.Error -ne '') {
                    $failure = $answer.Error
                    $retry = [bool]$answer.Retryable
                } elseif ($answer.StatusCode -ne 200) {
                    $failure = 'HTTP status ' + $answer.StatusCode
                    $retry = ($answer.StatusCode -eq 429 -or $answer.StatusCode -ge 500)
                } else {
                    try {
                        $json = [WebsiteValdi.SpExport1.Json]::Parse($answer.Body)
                    } catch {
                        $json = $null
                    }
                    if (-not ($json -is [System.Collections.IDictionary])) {
                        $failure = 'the answer is not the expected JSON'
                    }
                }
                if ($null -eq $failure) {
                    break
                }
                $retryAfterText = 'none'
                if ($null -ne $answer.RetryAfter) {
                    $retryAfterText = [WebsiteValdi.SpExport1.Diagnostics]::Preview($answer.RetryAfter, 40)
                }
                Add-Diagnostic ('pool ' + $Capture.PoolId + ' page ' + $page + ' attempt ' + $attempt + ': sent ' + [WebsiteValdi.SpExport1.Diagnostics]::SafeTarget($answer.SentTarget) + ' -> ' + $failure + ', Retry-After ' + $retryAfterText + ', ' + [WebsiteValdi.SpExport1.Diagnostics]::DescribeBody($answer.Body))
                if (-not $retry -or $attempt -gt $RetryPauseSeconds.Count) {
                    break
                }
                $pause = [int]$RetryPauseSeconds[$attempt - 1]
                $asked = 0
                if ([int]::TryParse([string]$answer.RetryAfter, [ref]$asked) -and $asked -gt $pause) {
                    $pause = [Math]::Min(300, $asked)
                }
                if ($answer.StatusCode -eq 429) {
                    $Pacing['DelayMilliseconds'] = [Math]::Min(3000, [Math]::Max(2000, 2 * [int]$Pacing['DelayMilliseconds']))
                }
                Write-Host ("`r    page {0} of {1}: {2}, trying again in {3} s   " -f $page, $total, $failure, $pause) -NoNewline
                Start-Sleep -Seconds $pause
            }
            if ($null -ne $failure) {
                break
            }
            $data = $json['data']
            if (-not [WebsiteValdi.SpExport1.Json]::IsZero($json['code']) -or -not ($data -is [System.Collections.IDictionary])) {
                $failure = 'the game answered code ' + [WebsiteValdi.SpExport1.Json]::ToPlainString($json['code'])
                foreach ($messageKey in @('desc', 'msg', 'message')) {
                    if ($json[$messageKey] -is [string] -and $json[$messageKey] -ne '') {
                        # Shown on the console: a token the server might echo stays hidden
                        $failure = $failure + ' (' + [WebsiteValdi.SpExport1.Diagnostics]::Preview([WebsiteValdi.SpExport1.Diagnostics]::Redact([string]$json[$messageKey]), 120) + ')'
                        break
                    }
                }
                Add-Diagnostic ('pool ' + $Capture.PoolId + ' page ' + $page + ': sent ' + [WebsiteValdi.SpExport1.Diagnostics]::SafeTarget($answer.SentTarget) + ' -> ' + [WebsiteValdi.SpExport1.Diagnostics]::DescribeListAnswer($json))
                break
            }
            # Paged as the game's own page does: the number of pages comes from the first page, and the cursor of the
            # next page is the "next_cursor" of this one, or empty when the game sends none (the page number is then
            # enough). A missing or empty cursor is therefore not the end of the history.
            if ($page -eq 1) {
                $total = [WebsiteValdi.SpExport1.Json]::ToPageCount($data['total_page'])
                $firstAnswer = [WebsiteValdi.SpExport1.Diagnostics]::DescribeListAnswer($json)
            }
            Add-Diagnostic ('pool ' + $Capture.PoolId + ' page ' + $page + ': sent ' + [WebsiteValdi.SpExport1.Diagnostics]::SafeTarget($answer.SentTarget) + ' (game request replayed: ' + $answer.Replayed + ', cookies ' + $answer.SentCookies + ') -> ' + [WebsiteValdi.SpExport1.Diagnostics]::DescribeListAnswer($json) + ', cookies set: ' + $answer.SetCookies)
            $rows = $data['log_data']
            if (-not ($rows -is [System.Collections.IList])) {
                $rows = [System.Collections.Generic.List[object]]::new()
            }
            $nextCursor = [WebsiteValdi.SpExport1.Json]::ToQueryValue($data['next_cursor'])
            # A page equal to the one before, with the same next cursor, means that the game did not move on: stopped,
            # rather than read for ever. The rows alone may repeat: a 10-pull of the same items split over two pages.
            $pageText = [WebsiteValdi.SpExport1.Json]::Serialize($rows)
            if ($rows.Count -gt 0 -and $pageText -ceq $previousPage -and $nextCursor -ceq $previousCursor) {
                $failure = 'the game sent the same page twice'
                break
            }
            $previousPage = $pageText
            $previousCursor = $nextCursor
            foreach ($row in $rows) {
                if ($row -is [System.Collections.IDictionary]) {
                    foreach ($sensitiveKey in $SensitiveKeys) {
                        if ($row.Contains($sensitiveKey)) {
                            $row.Remove($sensitiveKey)
                        }
                    }
                }
                $records.Add($row)
            }
            if ($rows.Count -eq 0 -and $page -gt 1 -and $page -lt $total) {
                # The game announced more pages than it gave: what was sent and received goes to the console (cursor,
                # cookie names, the shape of the answers; never a token or a cookie value), and the banner stays
                # incomplete, so that the site removes nothing because of it
                $failure = 'page ' + $page + ' of ' + $total + ' came back empty'
                Write-Host ''
                Write-Diagnostic ('page 1 answer: ' + $firstAnswer)
                Write-Diagnostic ('page ' + $page + ' asked with cursor ' + [WebsiteValdi.SpExport1.Diagnostics]::DescribeText($cursor) + ' as ' + [WebsiteValdi.SpExport1.Diagnostics]::SafeTarget($answer.SentTarget))
                Write-Diagnostic ('page ' + $page + ' answer: ' + [WebsiteValdi.SpExport1.Diagnostics]::DescribeListAnswer($json) + '; cookies sent: ' + $answer.SentCookies + ', set: ' + $answer.SetCookies)
                # The game's own request for a later page, sent again unchanged but for its time: rows back mean that
                # the script asks differently from the game
                $replay = [WebsiteValdi.SpExport1.GachaClient]::ReplayGamePage($Capture)
                if ([string]$replay.Error -ne '') {
                    Write-Diagnostic ('game request sent again: not possible (' + $replay.Error + ')')
                } else {
                    $replayJson = $null
                    try {
                        $replayJson = [WebsiteValdi.SpExport1.Json]::Parse($replay.Body)
                    } catch {
                        $replayJson = $null
                    }
                    $replayAnswer = 'not JSON'
                    if ($null -ne $replayJson) {
                        $replayAnswer = [WebsiteValdi.SpExport1.Diagnostics]::DescribeListAnswer($replayJson)
                    }
                    Write-Diagnostic ('game request sent again: ' + [WebsiteValdi.SpExport1.Diagnostics]::SafeTarget($replay.SentTarget) + ' -> HTTP ' + $replay.StatusCode + ', ' + $replayAnswer)
                }
                break
            }
            if ($rows.Count -eq 0 -or $page -ge $total) {
                if ($rows.Count -gt 0 -and $nextCursor -ne '') {
                    # The last page announced by page 1 still points to a next one (the real last page has no cursor):
                    # there may be more pulls than announced, so the banner stays incomplete
                    $failure = 'page ' + $page + ' of ' + $total + ' still points to a next page'
                    Write-Host ''
                    Write-Diagnostic ('page 1 answer: ' + $firstAnswer)
                    Write-Diagnostic ('page ' + $page + ' answer: ' + [WebsiteValdi.SpExport1.Diagnostics]::DescribeListAnswer($json))
                    break
                }
                $complete = $true
                break
            }
            $cursor = $nextCursor
            $page++
            Start-Sleep -Milliseconds ([int]$Pacing['DelayMilliseconds'])
        }
        Write-Host ''
        return @{ Records = $records; Complete = $complete; Failure = $failure }
    }

    function Get-DownloadsFolder {
        try {
            $folder = (New-Object -ComObject Shell.Application).Namespace('shell:Downloads')
            if ($null -ne $folder) {
                $path = [string]$folder.Self.Path
                if ($path -ne '' -and (Test-Path -LiteralPath $path)) {
                    return $path
                }
            }
        } catch {
            Write-Verbose $_.Exception.Message
        }
        $fallback = Join-Path $env:USERPROFILE 'Downloads'
        if (-not (Test-Path -LiteralPath $fallback)) {
            $null = New-Item -ItemType Directory -Path $fallback -Force
        }
        return $fallback
    }

    # Downloads every captured banner and writes one silver-palace-exporter file (format_version 2) per role
    function Export-Captures {
        param($Captures)
        $knownRoles = @($Captures | Where-Object { [string]$_.RoleId -ne '' } | ForEach-Object { [string]$_.RoleId } | Select-Object -Unique)
        # role => pool => captures, newest first. Collections are made with ::new(), never New-Object: New-Object hands
        # them back wrapped in a PSObject, and the array operator @() over such a List[object] read from a dictionary
        # fails on Windows PowerShell 5.1 with "Argument types do not match" (an expression its binder builds is wrong)
        $plan = [System.Collections.Generic.Dictionary[string,object]]::new()
        foreach ($capture in @($Captures | Sort-Object -Property Sequence -Descending)) {
            $captureRole = [string]$capture.RoleId
            if ($captureRole -eq '') {
                if ($knownRoles.Count -ne 1) {
                    Write-Attention ('  Skipped ' + (Get-CaptureLabel -Capture $capture) + ': its role is not known.')
                    continue
                }
                $captureRole = [string]$knownRoles[0]
            }
            $capturePool = [string]$capture.PoolId
            if ($capturePool -eq '') {
                $capturePool = 'unknown'
            }
            if (-not $plan.ContainsKey($captureRole)) {
                $plan[$captureRole] = [System.Collections.Generic.Dictionary[string,object]]::new()
            }
            $rolePools = $plan[$captureRole]
            if (-not $rolePools.ContainsKey($capturePool)) {
                $rolePools[$capturePool] = [System.Collections.Generic.List[object]]::new()
            }
            $rolePools[$capturePool].Add($capture)
        }

        $downloads = Get-DownloadsFolder
        $files = [System.Collections.Generic.List[string]]::new()
        foreach ($roleKey in @($plan.Keys)) {
            $role = [string]$roleKey
            $pools = $plan[$role]
            $updatedAt = [DateTime]::UtcNow.ToString("yyyy-MM-dd'T'HH:mm:ss'+00:00'", [Globalization.CultureInfo]::InvariantCulture)
            $banners = [ordered]@{}
            $header = @{ WorldId = $null; Region = $null; Lang = $null }
            # Sorted as plain strings, in their ordinal order
            $poolIds = [System.Collections.Generic.List[string]]::new()
            foreach ($poolKey in @($pools.Keys)) {
                $poolIds.Add([string]$poolKey)
            }
            $poolIds.Sort([System.StringComparer]::Ordinal)
            foreach ($poolId in $poolIds) {
                $pool = [string]$poolId
                # A method call, as .Add() above: never @() over the list (see above)
                $candidates = $pools[$pool].ToArray()
                if ($pool -eq 'unknown') {
                    # Tokens without a banner may belong to different banners: only the newest one is used
                    if ($candidates.Count -gt 1) {
                        Write-Attention ('  ' + ($candidates.Count - 1) + ' other token(s) without a known banner were left out: open their tabs again to get them.')
                    }
                    $newest = [object[]]::new(1)
                    $newest[0] = $candidates[0]
                    $candidates = $newest
                    Write-Attention '  One banner was seen without its pool id: it is saved as "unknown" and imported as a separate banner.'
                }
                Write-Host ('  Downloading ' + (Get-PoolLabel -PoolId $pool) + '...')
                $result = $null
                $used = $null
                foreach ($candidate in $candidates) {
                    $used = $candidate
                    $result = Get-BannerHistory -Capture $candidate
                    if ($result['Records'].Count -gt 0 -or $result['Complete']) {
                        break
                    }
                }
                $records = $result['Records']
                if ($records.Count -eq 0 -and -not $result['Complete']) {
                    Write-Attention ('    Nothing downloaded (' + $result['Failure'] + '). Open this tab again in the game, then run the script again.')
                    continue
                }
                $name = $null
                if ($records.Count -gt 0 -and $records[0] -is [System.Collections.IDictionary]) {
                    $firstType = $records[0]['pool_type_name']
                    if ($firstType -is [string] -and $firstType.Trim() -ne '') {
                        $name = $firstType.Trim()
                    }
                }
                if ($null -eq $header['WorldId'] -and [string]$used.WorldId -ne '') { $header['WorldId'] = [string]$used.WorldId }
                if ($null -eq $header['Region'] -and [string]$used.Region -ne '') { $header['Region'] = [string]$used.Region }
                if ($null -eq $header['Lang'] -and [string]$used.Lang -ne '') { $header['Lang'] = [string]$used.Lang }
                # A banner known only from the latest tab opened (its own page was not read) may be another banner:
                # saved as incomplete, so that the site adds its records and never removes stored ones because of it
                $guessed = ([string]$used.Source -ne 'page' -and $pool -ne 'unknown')
                $complete = ([bool]$result['Complete'] -and -not $guessed)
                $banner = [ordered]@{
                    name = $name
                    updated_at = $updatedAt
                    last_download_complete = $complete
                    count = [int]$records.Count
                    records = $records
                }
                $banners.Add([string]$pool, $banner)
                if ($complete) {
                    Write-Done ([string]$records.Count + ' Revelations, complete.')
                } elseif ($result['Complete']) {
                    Write-Attention ('    ' + [string]$records.Count + ' Revelations; this banner was told from the latest tab opened, not from its own page, so the site adds them and removes nothing.')
                } else {
                    Write-Attention ('    ' + [string]$records.Count + ' Revelations, incomplete (' + $result['Failure'] + '): the site adds them and removes nothing.')
                }
            }
            if ($banners.Count -eq 0) {
                Write-Attention ('  Nothing to save for role ' + $role + '.')
                continue
            }
            $document = [ordered]@{
                game = 'silver_palace'
                exporter = $ExporterName
                exporter_version = $ScriptVersion
                format_version = 2
                updated_at = $updatedAt
                region = $header['Region']
                world_id = $header['WorldId']
                role_id = $role
                lang = $header['Lang']
                banners = $banners
            }
            $fileName = 'SilverPalace_' + ($role -replace '[^A-Za-z0-9_.-]', '_') + '.json'
            $path = Join-Path $downloads $fileName
            [IO.File]::WriteAllText($path, [WebsiteValdi.SpExport1.Json]::Serialize($document), (New-Object System.Text.UTF8Encoding($false)))
            $files.Add($path)
            Write-Done ('Saved ' + $path)
        }
        return , $files
    }

    Write-Host '==========================================================' -ForegroundColor Cyan
    Write-Host ('   Silver Palace Revelation history export ' + $ScriptVersion) -ForegroundColor Yellow
    Write-Host '==========================================================' -ForegroundColor Cyan
    Write-Host 'What happens:'
    Write-Host '  1. A temporary certificate valid only for *.silverpalacegame.com (2 hours, cannot sign anything) is'
    Write-Host '     made and trusted for your Windows user: Windows asks you to confirm it, click Yes.'
    Write-Host '  2. A temporary proxy on this PC handles only the game''s pull history pages; everything else stays direct.'
    Write-Host '  3. You open Revelation Records in the game and click each banner tab once.'
    Write-Host '  4. Everything is put back: Windows asks you to confirm the certificate removal, click Yes.'
    Write-Host '  5. The script downloads those banners from the game''s server, from this PC, and saves'
    Write-Host '     SilverPalace_<UID>.json in your Downloads folder.'
    Write-Host 'Your access tokens never leave this PC. Nothing is sent to WebsiteValdi: you upload the file yourself.'
    Write-Host ('If the script gets interrupted (window closed, power cut), run it again (irm "' + $ScriptUrl + '" | iex): it cleans up first. Or run this line:') -ForegroundColor DarkGray
    Write-Host ('  ' + $ManualCleanup) -ForegroundColor DarkGray
    Write-Host ''
    if (-not (Confirm-ManualProxy)) {
        Write-Host 'Cancelled: nothing was changed.'
        return
    }
    $start = Read-Host 'Press Enter to start (type N and press Enter to cancel)'
    if ($start -match '^\s*[Nn]') {
        Write-Host 'Cancelled: nothing was changed.'
        return
    }

    $files = $null
    try {
        Write-Title 'Preparing'
        Import-HelperTypes
        Clear-PreviousRun
        New-TemporaryCertificate
        Add-RootTrust
        Start-CaptureProxy
        Enable-SystemProxy
        Test-SystemProxy

        Wait-ForCaptures
        $captures = @([WebsiteValdi.SpExport1.CaptureProxy]::GetCaptures())

        # The tokens are noted: put the proxy setting back (no dialog involved) and remove the certificate (Windows asks
        # to confirm) before downloading, which needs neither. The same calls in the finally then have nothing to do.
        Write-Title 'Putting everything back'
        Restore-SystemProxy
        Stop-CaptureProxy
        Remove-TemporaryCertificate

        if ($captures.Count -eq 0) {
            Write-Attention 'No banner was captured, so there is nothing to download.'
            Write-Host '  - Was Silver Palace started (or restarted) after the script, and Revelation Records opened?'
            Write-Host '  - "refused by the game" above 0 with "banner pages" at 0: the game did not accept the temporary certificate.'
            Write-Host '  - "game connections" at 0: the game did not use the Windows proxy setting.'
        } else {
            Write-Title 'Downloading your Revelation history from the game server'
            $files = Export-Captures -Captures $captures
        }
    } catch {
        if ($_.Exception -is [System.OperationCanceledException]) {
            Write-Attention $_.Exception.Message
        } else {
            Write-Host ('Error: ' + $_.Exception.GetBaseException().Message) -ForegroundColor Red
            # Where it happened, to report it (script lines and function names only: no token is ever in them)
            $failure = $_
            try {
                if ($null -ne $failure.InvocationInfo) {
                    Write-Host ('  ' + ([string]$failure.InvocationInfo.PositionMessage -replace '\r?\n', ' ')) -ForegroundColor DarkGray
                }
                if ([string]$failure.ScriptStackTrace -ne '') {
                    Write-Host ('  ' + ([string]$failure.ScriptStackTrace -replace '\r?\n', ' <- ')) -ForegroundColor DarkGray
                }
            } catch {
                Write-Verbose $_.Exception.Message
            }
        }
    } finally {
        # A second Ctrl+C must not cut the cleanup short: until it ends, Ctrl+C is read as a plain key
        $treatControlC = $null
        try {
            $treatControlC = [Console]::TreatControlCAsInput
            [Console]::TreatControlCAsInput = $true
        } catch {
            # No console (PowerShell ISE, for example)
            $treatControlC = $null
        }
        try {
            # First, as it needs no dialog: the proxy setting matters most
            Restore-SystemProxy
            Write-Title 'Cleaning up'
            Stop-CaptureProxy
            Remove-TemporaryCertificate
            # Deleted only when this run wrote it and the proxy setting is back: otherwise the next run needs it (and a
            # file left by an earlier run, with the player's own previous setting, is never deleted unused)
            if ($State['StateFileWritten'] -and -not $State['ProxyChanged']) {
                Remove-ProxyState
            }
            Save-Diagnostics
            Write-Done 'Done.'
        } finally {
            if ($null -ne $treatControlC) {
                # A Ctrl+C pressed meanwhile is waiting as a key: dropped, it is not meant for the PowerShell prompt
                try {
                    while ([Console]::KeyAvailable) {
                        $null = [Console]::ReadKey($true)
                    }
                } catch {
                    Write-Verbose $_.Exception.Message
                }
                try {
                    [Console]::TreatControlCAsInput = $treatControlC
                } catch {
                    Write-Verbose $_.Exception.Message
                }
            }
        }
    }

    if ($null -ne $files -and $files.Count -gt 0) {
        Write-Title 'Next step'
        Write-Host ('  Upload ' + [IO.Path]::GetFileName($files[0]) + ' on ' + $SiteUrl)
        Write-Host '  (Silver Palace profile > Pulls Tracker > Import > Import via PowerShell, step 2).'
        try {
            Start-Process -FilePath 'explorer.exe' -ArgumentList ('/select,"' + $files[0] + '"')
        } catch {
            Write-Verbose $_.Exception.Message
        }
    }
}
