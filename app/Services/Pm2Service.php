<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;
use Throwable;

class Pm2Service
{
    protected string $appName;

    protected string $ecosystemPath;

    protected ?string $cachedNodeBin = null;

    protected bool $nodeBinResolved = false;

    protected ?string $cachedPm2Bin = null;

    protected bool $pm2BinResolved = false;

    public function __construct()
    {
        $this->appName = (string) env('PM2_APP_NAME', 'wa-baileys');
        $this->ecosystemPath = base_path('ecosystem.config.cjs');
    }

    public function start(?string $app = null): array
    {
        $target = $app ?: $this->appName;

        if (! $this->safeIsFile($this->ecosystemPath)) {
            return ['ok' => false, 'message' => 'File ecosystem.config.cjs tidak ditemukan.'];
        }

        $result = $this->runPm2(['start', $this->ecosystemPath, '--only', $target, '--update-env']);
        $this->clearHealthCache();

        if ($result['ok']) {
            return $this->awaitStartupHealth('start', $target);
        }

        return ['ok' => false, 'message' => "Gagal menjalankan {$target}: ".$result['output']];
    }

    public function restart(?string $app = null): array
    {
        $target = $app ?: $this->appName;

        $result = $this->runPm2(['restart', $target, '--update-env']);

        // If process does not exist in PM2 yet, fall back to starting from ecosystem
        if (! $result['ok'] && str_contains(strtolower($result['output']), 'not found')) {
            return $this->start($target);
        }

        $this->clearHealthCache();

        if ($result['ok']) {
            return $this->awaitStartupHealth('restart', $target);
        }

        return ['ok' => false, 'message' => "Gagal me-restart {$target}: ".$result['output']];
    }

    protected function awaitStartupHealth(string $action, string $target, bool $allowDaemonReset = true): array
    {
        if ($this->waitForHealth(true, 10)) {
            $verb = $action === 'start' ? 'dijalankan' : 'di-restart';

            return ['ok' => true, 'message' => "Proses {$target} berhasil {$verb}."];
        }

        $recentError = $this->getRecentPm2Error(6, includePm2CliFallback: true);

        // Self-heal stale PM2 daemon left over from an older Node/PM2 installation
        if ($allowDaemonReset && $recentError && str_contains($recentError, 'ProcessContainerFork.js')) {
            $this->runPm2(['kill']);
            usleep(500_000);
            if ($this->safeIsFile($this->ecosystemPath)) {
                $retry = $this->runPm2(['start', $this->ecosystemPath, '--only', $target, '--update-env']);
                $this->clearHealthCache();
                if ($retry['ok']) {
                    return $this->awaitStartupHealth('start', $target, allowDaemonReset: false);
                }
            }
        }

        $url = (string) env('BAILEYS_V7_API_URL', 'http://127.0.0.1:3000');
        $msg = "Perintah {$action} PM2 terkirim, namun engine belum merespons di {$url}.";

        $listeningUrl = $this->getLastListeningUrl();
        if ($listeningUrl && rtrim($listeningUrl, '/') !== rtrim($url, '/')) {
            $msg .= " Terdeteksi engine berjalan di {$listeningUrl} (cek BAILEYS_V7_API_URL / BAILEYS_V7_PORT di .env).";
        }

        if ($recentError) {
            $msg .= " Error log: {$recentError}";
        }

        return ['ok' => false, 'message' => $msg];
    }

    protected function getLastListeningUrl(): ?string
    {
        $outLog = storage_path('logs/pm2-baileys-out.log');
        if (! $this->safeIsFile($outLog)) {
            return null;
        }

        try {
            $content = @file_get_contents($outLog);
            if (! $content) {
                return null;
            }
            if (preg_match_all('/running on (https?:\/\/[^\s]+)/i', $content, $matches) && ! empty($matches[1])) {
                return trim((string) end($matches[1]));
            }
        } catch (Throwable) {
        }

        return null;
    }

    public function kill(?string $app = null): array
    {
        $target = $app ?: $this->appName;

        $result = $this->runPm2(['delete', $target]);
        $this->clearHealthCache();

        if ($result['ok']) {
            $this->waitForHealth(false, 3);

            return ['ok' => true, 'message' => "Proses {$target} berhasil dimatikan (killed)."];
        }

        if (str_contains(strtolower($result['output']), 'not found')) {
            return ['ok' => true, 'message' => "Proses {$target} sudah dalam keadaan mati."];
        }

        return ['ok' => false, 'message' => "Gagal mematikan {$target}: ".$result['output']];
    }

    public function getRecentPm2Error(int $lines = 4, bool $includePm2CliFallback = false): ?string
    {
        $logFile = storage_path('logs/pm2-baileys-error.log');
        if ($this->safeIsFile($logFile)) {
            try {
                $content = @file_get_contents($logFile);
                if ($content) {
                    $allLines = array_values(array_filter(array_map('trim', explode("\n", $content))));
                    if (! empty($allLines)) {
                        return implode("\n", array_slice($allLines, -$lines));
                    }
                }
            } catch (Throwable) {
            }
        }

        if ($includePm2CliFallback) {
            try {
                $res = $this->runPm2(['logs', $this->appName, '--err', '--lines', (string) $lines, '--nostream']);
                if ($res['ok'] && ! empty($res['output'])) {
                    return $res['output'];
                }
            } catch (Throwable) {
            }
        }

        return null;
    }

    protected function clearHealthCache(): void
    {
        Cache::forget('baileys_engine_health');
    }

    protected function waitForHealth(bool $expectOnline, int $maxSeconds): bool
    {
        $baileys = app(BaileysService::class);
        $deadline = microtime(true) + $maxSeconds;

        while (microtime(true) < $deadline) {
            usleep(400_000);
            $health = $baileys->health(fresh: true);
            if ($health['online'] === $expectOnline) {
                return true;
            }
        }

        return false;
    }

    protected function runPm2(array $args): array
    {
        $command = $this->buildCommand($args);
        if ($command === null) {
            $baseBaileys = base_path('baileys');

            return [
                'ok' => false,
                'output' => "Binary PM2 tidak ditemukan oleh PHP web server. Pastikan PM2 terinstal & dapat diakses (misal: npm install -g pm2 atau cd {$baseBaileys} && npm install pm2), lalu atur PM2_NODE_BIN & PM2_BIN di file .env (cek path via SSH: which node && which pm2).",
            ];
        }

        try {
            $isWindows = DIRECTORY_SEPARATOR === '\\';
            $nodeBin = $this->resolveNodeBin($isWindows);
            $env = $this->buildEnvironment($command[0], $nodeBin);
            $process = new Process($command, base_path(), $env, null, 25);
            $process->run();

            $output = trim($process->getOutput()."\n".$process->getErrorOutput());
            // Keep message concise if PM2 prints ASCII banner
            $lines = array_values(array_filter(array_map('trim', explode("\n", $output))));
            $summary = implode(' | ', array_slice($lines, -3));

            return [
                'ok' => $process->isSuccessful(),
                'output' => $summary ?: 'Exit code '.$process->getExitCode(),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'output' => $e->getMessage(),
            ];
        }
    }

    public function buildCommand(array $pm2Args): ?array
    {
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $nodeBin = $this->resolveNodeBin($isWindows);
        $pm2Bin = $this->resolvePm2Bin($isWindows, $nodeBin);

        if ($pm2Bin === null) {
            return null;
        }

        // Invoke Node directly only when pm2Bin is known to be a PM2 JS entrypoint
        if ($nodeBin !== null && $this->isJsScript($pm2Bin)) {
            return array_merge([$nodeBin, $pm2Bin], $pm2Args);
        }

        return array_merge([$pm2Bin], $pm2Args);
    }

    public function resolveNodeBin(bool $isWindows): ?string
    {
        if ($this->nodeBinResolved) {
            return $this->cachedNodeBin;
        }

        $this->nodeBinResolved = true;
        $configured = $this->cleanEnvBin('PM2_NODE_BIN');
        if ($configured !== null && $this->isExecutableAvailable($configured, $isWindows)) {
            return $this->cachedNodeBin = $configured;
        }

        $candidates = $isWindows
            ? [
                'C:\\Programs\\nvm4w\\nodejs\\node.exe',
                'C:\\Program Files\\nodejs\\node.exe',
                'C:\\Program Files (x86)\\nodejs\\node.exe',
            ]
            : [
                '/usr/local/bin/node',
                '/usr/bin/node',
                '/opt/plesk/node/24/bin/node',
                '/opt/plesk/node/22/bin/node',
                '/opt/plesk/node/20/bin/node',
                '/opt/plesk/node/18/bin/node',
            ];

        $found = $this->findExecutable($candidates, $isWindows ? 'node.exe' : 'node', $isWindows);

        return $this->cachedNodeBin = $found;
    }

    public function resolvePm2Bin(bool $isWindows, ?string $nodeBin): ?string
    {
        if ($this->pm2BinResolved) {
            return $this->cachedPm2Bin;
        }

        $this->pm2BinResolved = true;
        $configured = $this->cleanEnvBin('PM2_BIN');
        if ($configured !== null && $this->isExecutableAvailable($configured, $isWindows, allowJs: true)) {
            return $this->cachedPm2Bin = $configured;
        }

        $candidates = [
            base_path('baileys'.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'pm2'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'pm2'),
            base_path('node_modules'.DIRECTORY_SEPARATOR.'pm2'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'pm2'),
        ];

        if ($nodeBin && (str_contains($nodeBin, '/') || str_contains($nodeBin, '\\'))) {
            $nodeDir = dirname($nodeBin);
            $candidates[] = $nodeDir.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'pm2'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'pm2';
            $candidates[] = dirname($nodeDir).DIRECTORY_SEPARATOR.'lib'.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'pm2'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'pm2';
            if (! $isWindows) {
                $candidates[] = $nodeDir.'/pm2';
            }
        }

        if ($isWindows) {
            $appData = getenv('APPDATA') ?: '';
            if ($appData !== '') {
                $candidates[] = $appData.'\\npm\\node_modules\\pm2\\bin\\pm2';
            }
            $candidates[] = 'C:\\Programs\\nvm4w\\nodejs\\node_modules\\pm2\\bin\\pm2';
        } else {
            $candidates = array_merge($candidates, [
                '/usr/local/bin/pm2',
                '/usr/bin/pm2',
                '/usr/local/lib/node_modules/pm2/bin/pm2',
                '/usr/lib/node_modules/pm2/bin/pm2',
                '/opt/plesk/node/24/bin/pm2',
                '/opt/plesk/node/22/bin/pm2',
                '/opt/plesk/node/20/bin/pm2',
                '/opt/plesk/node/18/bin/pm2',
                '/opt/plesk/node/24/lib/node_modules/pm2/bin/pm2',
                '/opt/plesk/node/22/lib/node_modules/pm2/bin/pm2',
                '/opt/plesk/node/20/lib/node_modules/pm2/bin/pm2',
                '/opt/plesk/node/18/lib/node_modules/pm2/bin/pm2',
            ]);
        }

        $found = $this->findExecutable($candidates, 'pm2', $isWindows, allowJs: true);

        return $this->cachedPm2Bin = $found;
    }

    protected function cleanEnvBin(string $key): ?string
    {
        $val = trim((string) env($key, ''));
        if ($val === '' || str_starts_with($val, '/path/to/')) {
            return null;
        }

        return $val;
    }

    protected function findExecutable(array $candidates, string $commandName, bool $isWindows, bool $allowJs = false): ?string
    {
        foreach ($candidates as $path) {
            if ($this->safeIsFile($path)) {
                return $path;
            }
        }

        if (! function_exists('proc_open')) {
            return null;
        }

        if ($isWindows) {
            try {
                $p = new Process(['where', $commandName]);
                $p->setTimeout(2);
                $p->run();
                if ($p->isSuccessful()) {
                    $lines = array_values(array_filter(array_map('trim', explode("\n", $p->getOutput()))));
                    foreach ($lines as $line) {
                        if ($line !== '') {
                            return $line;
                        }
                    }
                }
            } catch (Throwable) {
            }

            return null;
        }

        // On Linux (including Plesk open_basedir), probe candidates & PATH via shell
        $checkFlag = $allowJs ? '-r' : '-x';
        $quotedCandidates = implode(' ', array_map('escapeshellarg', $candidates));
        $extraPaths = '/usr/local/bin:/usr/bin:/bin:/opt/plesk/node/24/bin:/opt/plesk/node/22/bin:/opt/plesk/node/20/bin:/opt/plesk/node/18/bin';
        $script = 'for p in '.$quotedCandidates.'; do [ -f "$p" ] && [ '.$checkFlag.' "$p" ] && printf "%s" "$p" && exit 0; done; '
            .'PATH="$PATH:'.$extraPaths.':$HOME/.npm-global/bin"; '
            .'for d in "$HOME"/.nvm/versions/node/*/bin; do [ -d "$d" ] && PATH="$PATH:$d"; done; '
            .'command -v '.escapeshellarg($commandName).' 2>/dev/null';

        try {
            $p = new Process(['/bin/sh', '-c', $script], base_path());
            $p->setTimeout(3);
            $p->run();
            if ($p->isSuccessful()) {
                $out = trim($p->getOutput());
                if ($out !== '') {
                    return $out;
                }
            }
        } catch (Throwable) {
        }

        return null;
    }

    protected function isExecutableAvailable(string $path, bool $isWindows, bool $allowJs = false): bool
    {
        if ($this->safeIsFile($path)) {
            return true;
        }

        if (! function_exists('proc_open')) {
            return $this->isValidOrUntestablePath($path);
        }

        if ($isWindows) {
            if (! str_contains($path, '/') && ! str_contains($path, '\\')) {
                return $this->findExecutable([], $path, true, $allowJs) !== null;
            }

            return $this->isValidOrUntestablePath($path);
        }

        $hasSep = str_contains($path, '/');
        $checkFlag = $allowJs ? '-r' : '-x';
        $script = $hasSep
            ? '[ -f '.escapeshellarg($path).' ] && [ '.$checkFlag.' '.escapeshellarg($path).' ]'
            : 'PATH="$PATH:/usr/local/bin:/usr/bin:/bin"; command -v '.escapeshellarg($path).' >/dev/null 2>&1';

        try {
            $p = new Process(['/bin/sh', '-c', $script], base_path());
            $p->setTimeout(2);
            $p->run();

            return $p->isSuccessful();
        } catch (Throwable) {
            return false;
        }
    }

    protected function buildEnvironment(string $binary, ?string $nodeBin = null): array
    {
        $env = getenv();
        if (! is_array($env)) {
            $env = [];
        }

        $extraDirs = [];
        foreach ([$binary, $nodeBin] as $bin) {
            if ($bin && (str_contains($bin, '/') || str_contains($bin, '\\'))) {
                $extraDirs[] = dirname($bin);
            }
        }

        if (! empty($extraDirs)) {
            $currentPath = $env['PATH'] ?? $env['Path'] ?? '';
            $env['PATH'] = implode(PATH_SEPARATOR, array_unique($extraDirs)).($currentPath !== '' ? PATH_SEPARATOR.$currentPath : '');
        }

        $pm2Home = trim((string) env('PM2_HOME', ''));
        if ($pm2Home !== '' && ! str_starts_with($pm2Home, '/path/to/')) {
            $env['PM2_HOME'] = $pm2Home;
        }

        if (DIRECTORY_SEPARATOR !== '\\' && empty($env['HOME'])) {
            $env['HOME'] = $env['PM2_HOME'] ?? storage_path('app');
        }

        return $env;
    }

    /**
     * Determine if a string path points to a JavaScript entrypoint (e.g. PM2 bin JS) rather than a binary / shell wrapper.
     */
    protected function isJsScript(string $path): bool
    {
        $lower = strtolower($path);
        if (str_ends_with($lower, '.cmd') || str_ends_with($lower, '.bat') || str_ends_with($lower, '.exe')) {
            return false;
        }

        return str_ends_with($lower, '.js')
            || str_contains($lower, 'node_modules'.DIRECTORY_SEPARATOR.'pm2'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'pm2')
            || str_contains($lower, 'node_modules/pm2/bin/pm2');
    }

    /**
     * Check if a path is valid, or if open_basedir prevents checking external paths, trust explicitly configured values.
     */
    protected function isValidOrUntestablePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        // If it is just a command name (e.g. "node", "pm2"), rely on system PATH
        if (! str_contains($path, '/') && ! str_contains($path, '\\')) {
            return true;
        }

        // If open_basedir restriction is active and the path is outside the allowed directories,
        // PHP cannot run filesystem checks on it, so we trust the explicitly configured value.
        if ($this->isOpenBasedirActive() && ! $this->isAllowedByOpenBasedir($path)) {
            return true;
        }

        return $this->safeIsFile($path);
    }

    /**
     * Determine if open_basedir is active in current PHP environment.
     */
    public function isOpenBasedirActive(): bool
    {
        return trim((string) ini_get('open_basedir')) !== '';
    }

    /**
     * Check whether a path falls within the PHP open_basedir allowed paths.
     */
    public function isAllowedByOpenBasedir(string $path): bool
    {
        $openBasedir = trim((string) ini_get('open_basedir'));
        if ($openBasedir === '') {
            return true;
        }

        $allowedDirs = array_filter(explode(PATH_SEPARATOR, $openBasedir));
        if (empty($allowedDirs)) {
            return true;
        }

        $normalizedPath = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path);

        foreach ($allowedDirs as $allowed) {
            $allowed = rtrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, trim($allowed)), DIRECTORY_SEPARATOR);
            if ($allowed === '') {
                continue;
            }

            if (DIRECTORY_SEPARATOR === '\\') {
                if (stripos($normalizedPath, $allowed) === 0) {
                    return true;
                }
            } else {
                if (str_starts_with($normalizedPath, $allowed)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Safely check if a file exists without triggering open_basedir restriction warnings.
     */
    public function safeIsFile(?string $path): bool
    {
        if (! $path || ! is_string($path)) {
            return false;
        }

        if (! $this->isAllowedByOpenBasedir($path)) {
            return false;
        }

        return @is_file($path);
    }
}
