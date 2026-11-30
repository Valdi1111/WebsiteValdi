# Wuthering Waves - Convene History link finder.
#
# Reads the log of the game (read-only) and copies the link of the Convene History to the clipboard.
# Nothing is sent anywhere: the link is only printed (masked) and copied.
#
# Usage:  irm <site>/api/kurogames/pulls/script/powershell | iex
# Switches (when saved to a file): -NoClipboard writes the link to the output instead of the clipboard,
#                                  -GamePath "<folder>" skips the search of the game folder.
#
# Written for Windows PowerShell 5.1 (the C# below is C# 5). ASCII only.
param(
    [switch]$NoClipboard,
    [string]$GamePath = ''
)

# Everything runs in a child scope: piped to Invoke-Expression, nothing leaks into the session of the user
& {
    param(
        [bool]$NoClipboard,
        [string]$GamePath
    )

    $ErrorActionPreference = 'Stop'

    $UrlPattern = 'https://aki-gm-resources(-oversea)?\.aki-game\.(net|com)/aki/gacha/index\.html#/record[^"\s,]*'
    $ExeName = 'client-win64-shipping.exe'
    $ClientLogRelative = 'Client\Saved\Logs\Client.log'
    $DebugLogRelative = 'Client\Binaries\Win64\ThirdParty\KrPcSdk_Global\KRSDKRes\KRSDKWebView\debug.log'
    $LinkLifetimeMinutes = 60

    Write-Host ''
    Write-Host 'Wuthering Waves - Convene History link' -ForegroundColor Cyan
    Write-Host ''

    # Client.log is obfuscated: each byte is XORed with 0xA5 when its value is odd and with 0xEF when it is even
    # (the rule reads the value of the stored byte). A decoded file starts with the UTF-8 BOM.
    # About 11 MB: decoded in C#, byte by byte PowerShell would take minutes.
    if (-not ('WwConveneLogReader' -as [type])) {
        Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Text;
using System.Text.RegularExpressions;

public static class WwConveneLogReader
{
    private static byte Decode(byte value)
    {
        return (byte)((value & 1) == 1 ? value ^ 0xA5 : value ^ 0xEF);
    }

    // Returns { url, "yyyy.MM.dd-HH.mm.ss" of the log line or "" } for the LAST link of the file, or null.
    public static string[] FindLastUrl(string path, string pattern)
    {
        byte[] data;
        // The game keeps the log open while it runs: share every access
        using (FileStream stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete))
        {
            data = new byte[stream.Length];
            int offset = 0;
            while (offset < data.Length)
            {
                int read = stream.Read(data, offset, data.Length - offset);
                if (read <= 0)
                {
                    break;
                }
                offset += read;
            }
        }

        if (data.Length >= 3 && Decode(data[0]) == 0xEF && Decode(data[1]) == 0xBB && Decode(data[2]) == 0xBF)
        {
            for (int i = 0; i < data.Length; i++)
            {
                data[i] = Decode(data[i]);
            }
        }

        // One char per byte: the link is ASCII and the offsets stay those of the file
        string text = Encoding.GetEncoding(28591).GetString(data);
        MatchCollection matches = Regex.Matches(text, pattern);
        if (matches.Count == 0)
        {
            return null;
        }

        Match last = matches[matches.Count - 1];
        int lineStart = last.Index == 0 ? 0 : text.LastIndexOf('\n', last.Index - 1) + 1;
        Match stamp = Regex.Match(text.Substring(lineStart, last.Index - lineStart), @"^[^\[]{0,3}\[(\d{4}\.\d{2}\.\d{2}-\d{2}\.\d{2}\.\d{2})");

        return new string[] { last.Value, stamp.Success ? stamp.Groups[1].Value : "" };
    }
}
'@
    }

    # Join-Path resolves the drive of its first argument and fails on a missing one (a terminating error here):
    # the paths are joined as plain text instead. Null when the text is no path at all.
    function Join-GamePath([string]$parent, [string]$child) {
        try {
            return [System.IO.Path]::Combine($parent, $child)
        } catch {
            return $null
        }
    }

    # Root ("E:\") of a path whose drive does not exist or is not connected, null otherwise
    function Get-MissingDrive([string]$path) {
        try {
            $drive = [System.IO.Path]::GetPathRoot($path)
            if ([string]::IsNullOrEmpty($drive)) { return $null }
            if ([System.IO.Directory]::Exists($drive)) { return $null }
            return $drive
        } catch {
            return $null
        }
    }

    # Folder typed by the user (or its "Wuthering Waves Game" subfolder) when it is a game folder, null otherwise
    function Resolve-GivenRoot([string]$given) {
        foreach ($candidate in @($given, (Join-GamePath $given 'Wuthering Waves Game'))) {
            if (Test-GameRoot $candidate) { return $candidate }
        }
        return $null
    }

    function Get-GameRootFromExe([string]$exePath) {
        # <root>\Client\Binaries\Win64\Client-Win64-Shipping.exe
        $index = $exePath.ToLowerInvariant().IndexOf('\client\binaries\')
        if ($index -gt 0) { return $exePath.Substring(0, $index) }
        return $null
    }

    function Test-GameRoot([string]$root) {
        if ([string]::IsNullOrWhiteSpace($root)) { return $false }
        try {
            foreach ($relative in @($ClientLogRelative, $DebugLogRelative)) {
                $file = Join-GamePath $root $relative
                if ($null -ne $file -and (Test-Path -LiteralPath $file)) { return $true }
            }
            return $false
        } catch {
            return $false
        }
    }

    # 1. MuiCache: the names of the programs the user has started
    function Find-FromMuiCache {
        $found = @()
        try {
            $key = Get-Item -LiteralPath 'HKCU:\Software\Classes\Local Settings\Software\Microsoft\Windows\Shell\MuiCache' -ErrorAction Stop
            foreach ($name in $key.GetValueNames()) {
                if ($name.ToLowerInvariant().Contains($ExeName) -and ([string]$key.GetValue($name)).ToLowerInvariant().Contains('wuthering')) {
                    $found += Get-GameRootFromExe $name
                }
            }
        } catch { }
        return $found
    }

    # 2. Windows firewall rules: the game asks for one on its first start
    function Find-FromFirewall {
        $found = @()
        try {
            $key = Get-Item -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SharedAccess\Parameters\FirewallPolicy\FirewallRules' -ErrorAction Stop
            foreach ($name in $key.GetValueNames()) {
                $rule = [string]$key.GetValue($name)
                $lower = $rule.ToLowerInvariant()
                if ($lower.Contains($ExeName) -and $lower.Contains('wuthering')) {
                    foreach ($part in $rule.Split('|')) {
                        if ($part.StartsWith('App=', [System.StringComparison]::OrdinalIgnoreCase)) {
                            $found += Get-GameRootFromExe ([Environment]::ExpandEnvironmentVariables($part.Substring(4)))
                        }
                    }
                }
            }
        } catch { }
        return $found
    }

    # 3. Uninstall entries (64-bit, 32-bit, per user)
    function Find-FromUninstall {
        $found = @()
        $roots = @(
            'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall',
            'HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall',
            'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall'
        )
        foreach ($root in $roots) {
            try {
                foreach ($entry in (Get-ChildItem -LiteralPath $root -ErrorAction Stop)) {
                    try {
                        $displayName = [string]$entry.GetValue('DisplayName')
                        if (-not $displayName.ToLowerInvariant().Contains('wuthering')) { continue }
                        foreach ($valueName in @('InstallPath', 'InstallLocation')) {
                            $path = ([string]$entry.GetValue($valueName)).Trim().Trim('"').TrimEnd('\')
                            if ($path -ne '') {
                                $found += $path
                                $found += (Join-GamePath $path 'Wuthering Waves Game')
                            }
                        }
                    } catch { }
                }
            } catch { }
        }
        return $found
    }

    # 4. Usual folders on every fixed drive (standalone launcher, Epic Games, Steam)
    function Find-FromCommonPaths {
        $found = @()
        $relatives = @(
            'Wuthering Waves Game',
            'Wuthering Waves\Wuthering Waves Game',
            'Games\Wuthering Waves\Wuthering Waves Game',
            'Program Files\Wuthering Waves\Wuthering Waves Game',
            'Program Files\Epic Games\WutheringWavesj3oFh',
            'Program Files\Epic Games\WutheringWavesj3oFh\Wuthering Waves Game',
            'Epic Games\WutheringWavesj3oFh',
            'Epic Games\WutheringWavesj3oFh\Wuthering Waves Game',
            'SteamLibrary\steamapps\common\Wuthering Waves',
            'SteamLibrary\steamapps\common\Wuthering Waves\Wuthering Waves Game',
            'Program Files (x86)\Steam\steamapps\common\Wuthering Waves',
            'Program Files (x86)\Steam\steamapps\common\Wuthering Waves\Wuthering Waves Game'
        )
        try {
            foreach ($drive in [System.IO.DriveInfo]::GetDrives()) {
                if ($drive.DriveType -ne [System.IO.DriveType]::Fixed -or -not $drive.IsReady) { continue }
                foreach ($relative in $relatives) {
                    $found += (Join-GamePath $drive.RootDirectory.FullName $relative)
                }
            }
        } catch { }
        return $found
    }

    # First search step that gives at least one folder holding a log; several installs: the most recent log wins
    function Find-GameRoot {
        $steps = @(
            @{ Name = 'recent programs'; Find = { Find-FromMuiCache } },
            @{ Name = 'firewall rules'; Find = { Find-FromFirewall } },
            @{ Name = 'installed programs'; Find = { Find-FromUninstall } },
            @{ Name = 'usual folders'; Find = { Find-FromCommonPaths } }
        )
        foreach ($step in $steps) {
            $best = $null
            $bestTime = [DateTime]::MinValue
            foreach ($candidate in @(& $step.Find)) {
                if (-not (Test-GameRoot $candidate)) { continue }
                $time = [DateTime]::MinValue
                foreach ($relative in @($ClientLogRelative, $DebugLogRelative)) {
                    try {
                        $file = Join-GamePath $candidate $relative
                        if ($null -ne $file -and (Test-Path -LiteralPath $file)) {
                            $written = (Get-Item -LiteralPath $file).LastWriteTime
                            if ($written -gt $time) { $time = $written }
                        }
                    } catch { }
                }
                if ($null -eq $best -or $time -gt $bestTime) {
                    $best = $candidate
                    $bestTime = $time
                }
            }
            if ($null -ne $best) {
                Write-Host ("Game folder found ({0}): {1}" -f $step.Name, $best) -ForegroundColor DarkGray
                return $best
            }
        }
        return $null
    }

    $root = $null
    if (-not [string]::IsNullOrWhiteSpace($GamePath)) {
        $given = $GamePath.Trim().Trim('"').TrimEnd('\')
        $missingDrive = Get-MissingDrive $given
        if ($null -ne $missingDrive) {
            Write-Host ("The drive {0} of the given folder does not exist or is not connected." -f $missingDrive) -ForegroundColor Red
            return
        }
        $root = Resolve-GivenRoot $given
        if ($null -eq $root) {
            Write-Host 'The given folder is not a Wuthering Waves game folder (no Client\Saved\Logs\Client.log in it).' -ForegroundColor Red
            return
        }
    } else {
        $root = Find-GameRoot
    }

    if ($null -eq $root) {
        Write-Host 'The game folder was not found automatically.' -ForegroundColor Yellow
        Write-Host 'It is the folder holding "Client" and "Engine", usually named "Wuthering Waves Game".'
        $answer = ''
        if ([Environment]::UserInteractive) {
            try { $answer = [string](Read-Host 'Paste the path of the game folder (empty to cancel)') } catch { $answer = '' }
        }
        $answer = $answer.Trim().Trim('"').TrimEnd('\')
        if ($answer -ne '') {
            $missingDrive = Get-MissingDrive $answer
            if ($null -ne $missingDrive) {
                Write-Host ("The drive {0} of that folder does not exist or is not connected." -f $missingDrive) -ForegroundColor Red
                return
            }
            $root = Resolve-GivenRoot $answer
        }
        if ($null -eq $root) {
            Write-Host 'Wuthering Waves was not found. Start the game once, open the Convene History, then run this command again.' -ForegroundColor Red
            return
        }
    }

    # { url, time of the log line } of the last link of a log, null when it has none or cannot be read
    function Read-LastUrl([string]$path) {
        try {
            return [WwConveneLogReader]::FindLastUrl($path, $UrlPattern)
        } catch {
            Write-Host ("Could not read {0}: {1}" -f $path, $_.Exception.Message) -ForegroundColor Yellow
            return $null
        }
    }

    $clientLog = Join-GamePath $root $ClientLogRelative
    $debugLog = Join-GamePath $root $DebugLogRelative
    $hasClientLog = ($null -ne $clientLog) -and (Test-Path -LiteralPath $clientLog)
    $hasDebugLog = ($null -ne $debugLog) -and (Test-Path -LiteralPath $debugLog)

    # Client.log first: it is the log the game writes today.
    $result = $null
    if ($hasClientLog) { $result = Read-LastUrl $clientLog }

    # The web view log is only a fallback, read when Client.log holds no link and the web view log is the newer
    # file: on many installs it stopped being written long ago and still holds an expired link
    if ($null -eq $result -and $hasDebugLog) {
        $debugIsNewer = $true
        if ($hasClientLog) {
            try {
                $debugIsNewer = (Get-Item -LiteralPath $debugLog).LastWriteTime -gt (Get-Item -LiteralPath $clientLog).LastWriteTime
            } catch {
                $debugIsNewer = $false
            }
        }
        if ($debugIsNewer) { $result = Read-LastUrl $debugLog }
    }

    if ($null -eq $result) {
        Write-Host 'No Convene History link found.' -ForegroundColor Red
        Write-Host 'Open the Convene History in game first (Convene > History), wait for the list to load, then run this command again.' -ForegroundColor Yellow
        return
    }

    $url = [string]$result[0]
    $masked = [regex]::Replace($url, '(record_id=)[^&]*', '$1***')

    # The record id of the link lasts about an hour (the times of the log are local times)
    $ageMinutes = $null
    if ($result[1] -ne '') {
        try {
            $writtenAt = [DateTime]::ParseExact($result[1], 'yyyy.MM.dd-HH.mm.ss', [System.Globalization.CultureInfo]::InvariantCulture)
            $ageMinutes = [int][Math]::Floor(((Get-Date) - $writtenAt).TotalMinutes)
        } catch { $ageMinutes = $null }
    }

    Write-Host 'Convene History link found:' -ForegroundColor Green
    Write-Host $masked
    Write-Host ''
    if ($null -ne $ageMinutes -and $ageMinutes -ge $LinkLifetimeMinutes) {
        Write-Host ("This link was written {0} minutes ago and has probably expired (it lasts about an hour)." -f $ageMinutes) -ForegroundColor Yellow
        Write-Host 'Open the Convene History in game first, then run this command again.' -ForegroundColor Yellow
        Write-Host ''
    } elseif ($null -ne $ageMinutes -and $ageMinutes -ge 0) {
        Write-Host ("Written {0} minutes ago: it lasts about an hour, import it now." -f $ageMinutes) -ForegroundColor DarkGray
    }

    if ($NoClipboard) {
        # The full link goes to the output stream only
        Write-Output $url
        return
    }

    try {
        Set-Clipboard -Value $url
        Write-Host 'The link has been copied to the clipboard: paste it into the import window of the site.' -ForegroundColor Green
    } catch {
        Write-Host 'The link could not be copied to the clipboard. Run the script with -NoClipboard to print it.' -ForegroundColor Red
    }
} $NoClipboard.IsPresent $GamePath
