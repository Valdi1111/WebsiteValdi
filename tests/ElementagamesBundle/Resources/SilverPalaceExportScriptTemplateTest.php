<?php

namespace App\Tests\ElementagamesBundle\Resources;

use App\ElementagamesBundle\Controller\PublicPowershellScriptController;
use App\ElementagamesBundle\Service\SilverPalaceService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Static checks of the PowerShell export script, which cannot run in the suite (no PowerShell, no .NET): the C# it
 * compiles must stay C# 5 (Windows PowerShell 5.1 compiles Add-Type code with the .NET Framework compiler), the system
 * changes must be undone in the `finally` of the main `try`, and nothing may end the player's PowerShell session.
 */
class SilverPalaceExportScriptTemplateTest extends TestCase
{
    private static function template(): string
    {
        $template = file_get_contents(PublicPowershellScriptController::SCRIPT_TEMPLATE_PATH);
        self::assertIsString($template);

        return $template;
    }

    /**
     * The C# source of the single-quoted here-string given to Add-Type.
     */
    private static function csharpSource(): string
    {
        self::assertSame(1, preg_match("/^    \\\$CSharpSource = @'\\n(.*?)\\n'@\\n/ms", self::template(), $match), 'The C# source is a single-quoted here-string');

        return $match[1];
    }

    /**
     * The C# source without its string and character literals and its comments, so that their text (regular
     * expressions, URLs) is not taken for code.
     */
    private static function csharpCode(): string
    {
        $code = preg_replace('~"(?:\\\\.|[^"\\\\\n])*"|\'(?:\\\\.|[^\'\\\\\n])+\'|//[^\n]*|/\*.*?\*/~s', '""', self::csharpSource());
        self::assertIsString($code);

        return $code;
    }

    /**
     * The PowerShell part: everything but the C# source.
     */
    private static function powershellCode(): string
    {
        return str_replace(self::csharpSource(), '', self::template());
    }

    /**
     * The body of the main `try` and of its `finally`.
     *
     * @return array{string, string}
     */
    private static function mainTry(): array
    {
        self::assertSame(1, preg_match('/^    try \{\n(.*?)^    \} catch \{\n.*?^    \} finally \{\n(.*?)^    \}\n/ms', self::powershellCode(), $match), 'The main try has a catch and a finally');

        return [$match[1], $match[2]];
    }

    /**
     * The body of a top-level type of the C# source.
     */
    private static function csharpType(string $declaration): string
    {
        self::assertSame(1, preg_match(sprintf('/^    %s\n    \{\n(.*?)^    \}$/ms', preg_quote($declaration, '/')), self::csharpSource(), $match), sprintf('The C# source declares "%s"', $declaration));

        return $match[1];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function syntaxNewerThanCSharp5(): iterable
    {
        yield 'string interpolation' => ['/\$@?"|@\$"/'];
        yield 'null-conditional member access' => ['/\?\./'];
        yield 'null-conditional index' => ['/\w\?\[/'];
        yield 'null-coalescing assignment' => ['/\?\?=/'];
        yield 'nameof' => ['/\bnameof\s*\(/'];
        yield 'lambda or expression-bodied member' => ['/=>/'];
        // "out var" only: "out int port" is also how out parameters are declared, which C# 5 has
        yield 'out variable declaration' => ['/\bout\s+var\b/'];
        yield 'getter-only auto-property' => ['/\{\s*get;\s*\}/'];
        yield 'auto-property initializer' => ['/\{\s*get;[^}]*\}\s*=/'];
        yield 'exception filter' => ['/\bcatch\s*\([^)]*\)\s*when\b/'];
        yield 'type pattern' => ['/\bis\s+[A-Za-z_][\w.]*\s+[a-z_]\w*\s*[)&|;]/'];
        yield 'using static' => ['/\busing\s+static\b/'];
        yield 'async code' => ['/\b(?:async|await)\b/'];
        yield 'default literal' => ['/=\s*default\s*[;,)]/'];
        yield 'digit separator or binary literal' => ['/\b\d+_\d|\b0[bB][01]/'];
    }

    #[DataProvider('syntaxNewerThanCSharp5')]
    public function testTheCSharpSourceStaysCSharp5(string $pattern): void
    {
        self::assertDoesNotMatchRegularExpression($pattern, self::csharpCode());
    }

    public function testTheCSharpSourceNeedsNoExtraAssembly(): void
    {
        // System.Core is not referenced by default on Windows PowerShell 5.1, and passing -ReferencedAssemblies on
        // PowerShell 7 drops its default references
        self::assertDoesNotMatchRegularExpression('/^using System\.(?:Linq|Net\.Http|Web)\b/m', self::csharpSource());
        self::assertDoesNotMatchRegularExpression('/\bHashSet</', self::csharpCode());
        self::assertStringNotContainsString('-ReferencedAssemblies', self::powershellCode());
        self::assertStringContainsString('Add-Type -TypeDefinition $CSharpSource -Language CSharp -IgnoreWarnings', self::powershellCode());
    }

    public function testTheCSharpBracketsAreBalanced(): void
    {
        // No compiler here: a cheap guard against an edit that drops or doubles a bracket
        $code = self::csharpCode();
        foreach (['{' => '}', '(' => ')', '[' => ']'] as $open => $close) {
            self::assertSame(substr_count($code, $open), substr_count($code, $close), sprintf('As many "%s" as "%s"', $open, $close));
        }
    }

    public function testThePowerShellOnlyUsesPublicMembersOfTheHelperCode(): void
    {
        $powershell = self::powershellCode();

        preg_match_all('/\[WebsiteValdi\.SpExport1\.(\w+)\]::(\w+)/', $powershell, $calls, \PREG_SET_ORDER);
        self::assertNotEmpty($calls);
        foreach ($calls as [, $type, $member]) {
            self::assertSame(1, preg_match(sprintf('/^    public (?:static |sealed )*class %s\n    \{\n(.*?)^    \}$/ms', $type), self::csharpSource(), $class), sprintf('%s is a public class', $type));
            self::assertMatchesRegularExpression(sprintf('/^        public static [\w\[\]<>, ]+ %s\b/m', $member), $class[1], sprintf('%s.%s is public and static', $type, $member));
        }

        // The counters shown while waiting
        preg_match_all('/\$status\.(\w+)/', $powershell, $properties);
        self::assertNotEmpty($properties[1]);
        $status = self::csharpType('public sealed class ProxyStatus');
        foreach (array_unique($properties[1]) as $property) {
            self::assertMatchesRegularExpression(sprintf('/^        public \w+ %s \{ get; internal set; \}$/m', $property), $status, sprintf('ProxyStatus.%s is public', $property));
        }
    }

    public function testTheSystemChangesAreUndoneInTheFinallyOfTheMainTry(): void
    {
        $powershell = self::powershellCode();
        [$try, $finally] = self::mainTry();

        foreach (['New-TemporaryCertificate', 'Add-RootTrust', 'Start-CaptureProxy', 'Enable-SystemProxy'] as $change) {
            self::assertStringContainsString($change, $try, sprintf('%s runs inside the main try', $change));
        }
        foreach (['Restore-SystemProxy', 'Stop-CaptureProxy', 'Remove-TemporaryCertificate', 'Remove-ProxyState'] as $cleanup) {
            self::assertStringContainsString($cleanup, $finally, sprintf('%s runs in the finally', $cleanup));
        }
        // Changes made outside the try could not be undone
        $beforeTry = substr($powershell, 0, (int) strpos($powershell, "\n    try {\n"));
        $calls = substr($beforeTry, (int) strrpos($beforeTry, "\n    }\n"));
        foreach (['New-TemporaryCertificate', 'Add-RootTrust', 'Start-CaptureProxy', 'Enable-SystemProxy', 'Clear-PreviousRun'] as $change) {
            self::assertStringNotContainsString($change, $calls);
        }
    }

    public function testASecondCtrlCCannotCutTheCleanupShort(): void
    {
        [, $finally] = self::mainTry();

        $readAsKey = strpos($finally, '[Console]::TreatControlCAsInput = $true');
        $restore = strpos($finally, 'Restore-SystemProxy');
        self::assertIsInt($readAsKey);
        self::assertIsInt($restore);
        self::assertLessThan($restore, $readAsKey, 'Ctrl+C is read as a key before the cleanup starts');
        // The proxy setting is the first step (no dialog), and the previous Ctrl+C mode comes back in an inner finally
        self::assertMatchesRegularExpression('/^        try \{\n(?:            #[^\n]*\n)*            Restore-SystemProxy\n/m', $finally);
        self::assertSame(1, preg_match('/^        \} finally \{\n(.*?)^        \}\n/ms', $finally, $inner));
        self::assertStringContainsString('[Console]::TreatControlCAsInput = $treatControlC', $inner[1]);
    }

    public function testTheStateFileOfAnEarlierRunIsNeverDeletedUnused(): void
    {
        $powershell = self::powershellCode();
        [, $finally] = self::mainTry();

        // It holds the player's own previous setting: the finally only deletes the file this run wrote, once the
        // setting is back
        self::assertSame(1, substr_count($finally, 'Remove-ProxyState'));
        self::assertMatchesRegularExpression('/^ +if \(\$State\[\'StateFileWritten\'\] -and -not \$State\[\'ProxyChanged\'\]\) \{\n +Remove-ProxyState\n +\}\n/m', $finally);
        self::assertMatchesRegularExpression('/^        Save-ProxyState\n        \$State\[\'StateFileWritten\'\] = \$true\n/m', $powershell);
        // The cleanup of an interrupted run deletes it only once the setting is no longer the temporary one
        self::assertSame(1, preg_match('/^    function Clear-PreviousRun \{\n(.*?)^    \}\n/ms', $powershell, $clear));
        self::assertSame(1, substr_count($clear[1], 'Remove-ProxyState'));
        self::assertMatchesRegularExpression('/^        \$after = \(Get-AutoConfigSetting\)\[\'Value\'\]\n        if \(\$null -eq \$after -or -not \(\(\[string\]\$after\) -match \$OwnPacUrlPattern\)\) \{\n            Remove-ProxyState\n        \}\n/m', $clear[1]);
        // A saved setting only comes back over an empty one when the file is less than 24 hours old
        self::assertStringContainsString('-and (Test-FreshState -Saved $saved)) {', $clear[1]);
    }

    public function testClosingTheWindowPutsTheProxySettingBack(): void
    {
        $source = self::csharpSource();

        // One delegate instance, kept in a static field for Windows, registered when armed and removed when disarmed
        self::assertMatchesRegularExpression('/^    \[UnmanagedFunctionPointer\(CallingConvention\.Winapi\)\]\n    public delegate bool ConsoleCtrlHandler\(int ctrlType\);$/m', $source);
        self::assertMatchesRegularExpression('/\[DllImport\("kernel32\.dll", SetLastError = true\)\]\n(?:        \[return: [^\n]+\n)?        internal static extern bool SetConsoleCtrlHandler\(ConsoleCtrlHandler handler, (?:\[MarshalAs\(UnmanagedType\.Bool\)\] )?bool add\);/', $source);
        $cleanup = self::csharpType('public static class Cleanup');
        self::assertMatchesRegularExpression('/^        private static ConsoleCtrlHandler handler;$/m', $cleanup);
        self::assertStringContainsString('handlerRegistered = NativeMethods.SetConsoleCtrlHandler(handler, true);', $cleanup);
        self::assertStringContainsString('NativeMethods.SetConsoleCtrlHandler(handler, false);', $cleanup);
        // Window closed, logoff, shutdown: the setting is put back, then the state file goes (a later run must not put
        // the saved setting back again); Ctrl+C and Ctrl+Break stay with PowerShell
        self::assertMatchesRegularExpression('/private static bool OnConsoleControl\(int ctrlType\)\n        \{\n.*?if \(ctrlType == CtrlCloseEvent \|\| ctrlType == CtrlLogoffEvent \|\| ctrlType == CtrlShutdownEvent\)\n\s*\{\n.*?if \(Restore\(\) == null && path != null && File\.Exists\(path\)\)\n\s*\{\n\s*File\.Delete\(path\);\n.*?return false;\n        \}/s', $cleanup);
        self::assertStringContainsString('[string]$State[\'PreviousAutoConfigUrlKind\'], [string]$StateFile)', self::powershellCode());

        // Armed before the setting is changed
        $powershell = self::powershellCode();
        $arm = strpos($powershell, '[WebsiteValdi.SpExport1.Cleanup]::Arm(');
        $change = strpos($powershell, "Set-AutoConfigUrl -Value \$State['PacUrl']");
        self::assertIsInt($arm);
        self::assertIsInt($change);
        self::assertLessThan($change, $arm);
    }

    public function testTheProxyTunnelsNothingButThePullHistoryHosts(): void
    {
        // An open CONNECT proxy on 127.0.0.1 would serve any program of the PC: any other target gets a 403
        self::assertMatchesRegularExpression('/if \(targetPort != 443 \|\| !Http\.IsGachaHost\(host\)\)\n\s*\{\n\s*Http\.WriteSimple\(network, 403, "Forbidden", "This temporary proxy only serves the game\'s pull history pages\."\);\n\s*return;\n/', self::csharpSource());
        self::assertDoesNotMatchRegularExpression('/\bclass\s+Pump\b|\bPump\s*\(|\bTunnel\s*\(|\b[Oo]therTunnels\b/', self::csharpCode());
        self::assertStringNotContainsString('OtherTunnels', self::powershellCode());
    }

    public function testTheCertificateMustNameTheGameHosts(): void
    {
        $powershell = self::powershellCode();

        self::assertSame(1, preg_match('/^    function Test-GameCertificateNames \{\n(.*?)^    \}\n/ms', $powershell, $check));
        self::assertStringContainsString("\$extension.Oid.Value -eq '2.5.29.17'", $check[1]);
        self::assertStringContainsString("\$extension.Format(\$false).IndexOf('silverpalacegame.com', [StringComparison]::OrdinalIgnoreCase) -ge 0", $check[1]);
        self::assertStringContainsString('-and (Test-LeafCertificate -Certificate $found[0]) -and (Test-GameCertificateNames -Certificate $found[0])) {', $powershell);
    }

    /**
     * New-Object hands a collection back wrapped in a PSObject, and the array operator @() over such a List[object]
     * read from a dictionary fails on Windows PowerShell 5.1: its binder (PSToObjectArrayBinder, through
     * PSEnumerableBinder.MaybeDebase) builds a conditional expression of mismatched types, "Argument types do not
     * match". Seen in the first Windows runs in Export-Captures and reproduced on Windows PowerShell 5.1; .ToArray() on
     * a list made with ::new() works there. Collections are made with ::new(), and @() is never applied to an indexed
     * value.
     */
    public function testCollectionsAreNeverWrappedThenFlattenedWithTheArrayOperator(): void
    {
        $powershell = self::powershellCode();

        self::assertDoesNotMatchRegularExpression('/New-Object\s+[\'"]?System\.Collections\.Generic\./', $powershell);
        self::assertSame(0, preg_match_all('/@\(\$\w+\[/', $powershell, $matches), 'No @() over an indexed value: ' . implode(', ', $matches[0]));
        self::assertStringContainsString('$candidates = $pools[$pool].ToArray()', $powershell);
    }

    /**
     * The server gives total_page on the first page only (later pages say 1), as the game's own page reads it: the
     * first version read it on every page and stopped after page 2, 10 pulls a banner. The cursor of page N+1 is the
     * next_cursor of page N, empty when there is none; a page that comes back empty before the announced last one
     * leaves the banner incomplete. "Too many requests" (HTTP 429, seen after about 35 requests in 25 seconds), a
     * server error or a broken connection gets the same page again after a pause, and slower pages afterwards.
     */
    public function testThePagesAreReadAsTheGameReadsThem(): void
    {
        self::assertSame(1, preg_match('/^    function Get-BannerHistory \{\n(.*?)^    \}\n/ms', self::powershellCode(), $match));
        $loop = $match[1];

        self::assertStringContainsString("if (\$rows.Count -eq 0 -or \$page -ge \$total) {\n", $loop);
        self::assertStringContainsString("if (\$rows.Count -gt 0 -and \$nextCursor -ne '') {", $loop, 'The announced last page must not point to a next one');
        self::assertStringNotContainsString('$null -eq $next', $loop);
        self::assertSame(1, preg_match('/if \(\$page -eq 1\) \{\s+\$total = \[WebsiteValdi\.SpExport1\.Json\]::ToPageCount\(\$data\[\'total_page\'\]\)/', $loop), 'The number of pages comes from the first page');
        self::assertStringContainsString("\$nextCursor = [WebsiteValdi.SpExport1.Json]::ToQueryValue(\$data['next_cursor'])", $loop);
        self::assertStringContainsString('$cursor = $nextCursor', $loop);
        self::assertSame(1, preg_match('/if \(\$rows\.Count -eq 0 -and \$page -gt 1 -and \$page -lt \$total\) \{\n(?:\s*#[^\n]*\n)*\s*\$failure = /', $loop), 'An empty page before the last one leaves the banner incomplete');
        // Rows alone may repeat (a 10-pull of the same items over two pages): stuck only with the same next cursor too
        self::assertStringContainsString('$pageText -ceq $previousPage -and $nextCursor -ceq $previousCursor', $loop);
        // Only a broken connection is tried again among the errors of the request itself
        self::assertStringContainsString('$retry = [bool]$answer.Retryable', $loop);
        self::assertStringContainsString("'the game sent the same page twice'", $loop);
        self::assertStringContainsString('$retry = ($answer.StatusCode -eq 429 -or $answer.StatusCode -ge 500)', $loop);
        self::assertStringContainsString("Start-Sleep -Seconds \$pause", $loop);
        self::assertStringContainsString("Start-Sleep -Milliseconds ([int]\$Pacing['DelayMilliseconds'])", $loop);
    }

    public function testTheScriptNeverEndsThePlayersSession(): void
    {
        $powershell = self::powershellCode();

        // Run through iex, "exit" would close the player's PowerShell window and a script-wide setting would leak
        // into their session: the whole script is one script block invoked with "&"
        self::assertDoesNotMatchRegularExpression('/^\s*exit\b/mi', $powershell);
        self::assertDoesNotMatchRegularExpression('/\$(?:script|global):/i', $powershell);
        // The version check first, then the session settings
        self::assertSame(1, preg_match('/\A#Requires -Version 5\.1\n<#\n.*?\n#>\n\n& \{\n(?:    #[^\n]*\n)*    if \(\$PSVersionTable\.PSVersion[^\n]*\) \{\n(.*?)^    \}\n    Set-StrictMode -Version 2\n    \$ErrorActionPreference = \'Stop\'\n/ms', $powershell, $match));
        self::assertSame("        Write-Host 'This script needs Windows PowerShell 5.1 or later. Nothing was changed.' -ForegroundColor Red\n        return\n", $match[1]);
        self::assertStringEndsWith("\n}\n", $powershell);
    }

    public function testTheScriptIsPlainAscii(): void
    {
        // Served as text and run through iex: no encoding can go wrong
        self::assertMatchesRegularExpression('/\A[\x0A\x20-\x7E]*\z/', self::template(), 'ASCII only, LF line endings, no tabs');
    }

    public function testTheManualCleanupLineOfTheHelpIsTheOneThatIsPrinted(): void
    {
        self::assertSame(1, preg_match("/^    \\\$ManualCleanup = '((?:[^']|'')*)'\$/m", self::template(), $match));
        $command = str_replace("''", "'", $match[1]);

        self::assertStringContainsString("\n        " . $command . "\n", self::template());
        self::assertStringContainsString("Subject -eq 'CN=WebsiteValdi Silver Palace temporary proxy'", $command);
        self::assertStringContainsString('$CertificateSubject = \'CN=WebsiteValdi Silver Palace temporary proxy\'', self::template());
    }

    public function testTheScriptNamesThePoolsAsTheSiteDoes(): void
    {
        self::assertSame(1, preg_match('/^    \$KnownPools = @\{\n((?:        \'\d+\' = \'[^\'\n]*\'\n)+)    \}$/m', self::template(), $match));
        preg_match_all("/'(\\d+)' = '([^'\\n]*)'/", $match[1], $pairs, PREG_SET_ORDER);
        $names = [];
        foreach ($pairs as [, $poolId, $name]) {
            $names[$poolId] = $name;
        }

        self::assertSame(SilverPalaceService::knownPoolNames(), $names);
    }

    public function testTheTokenNeverReachesPowerShell(): void
    {
        // The capture objects PowerShell reads keep their token internal: it is never printed, even by accident
        self::assertMatchesRegularExpression('/^        internal string Token \{ get; set; \}$/m', self::csharpSource());
        self::assertDoesNotMatchRegularExpression('/^        public string Token\b/m', self::csharpSource());
        // The game's request headers (its Authorization and cookies), its later-page request and the cookie jar too
        foreach (['List<string[]> GameHeaders', 'Dictionary<string, string> Cookies', 'string GamePageTarget', 'List<string[]> GamePageHeaders'] as $member) {
            self::assertStringContainsString('        internal ' . $member . ' { get; set; }', self::csharpSource());
            self::assertStringNotContainsString('        public ' . $member, self::csharpSource());
        }
    }

    public function testThePlaceholdersAreTheOnesTheControllerFillsIn(): void
    {
        preg_match_all('/__[A-Z][A-Z_]*__/', self::template(), $matches);

        self::assertSame(['__EXPORTER_NAME__', '__SCRIPT_URL__', '__SITE_URL__'], array_values(array_unique(self::sorted($matches[0]))));
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
