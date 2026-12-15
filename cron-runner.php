<?php
/**
 * Cron Runner for local Xampp projects.
 *
 * Starts scheduled PHP scripts by the PC clock. No Task Scheduler is needed.
 * The runner must stay open. See README.md in this folder for the config format.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this tool from the command line.\n");
    exit(1);
}

error_reporting(E_ALL);
ini_set('display_errors', '1');

const CRON_RUNNER_VERSION = '1.0';

function cronRunnerUsage()
{
    return "Cron Runner for local Xampp projects\n\n"
        . "Usage:\n"
        . "  php cron-runner.php [--config=PATH] [--once]\n\n"
        . "Options:\n"
        . "  --config=PATH  Config file to use. Default: jobs.json in this folder.\n"
        . "  --once         Run all enabled jobs one time now, wait for them, then exit.\n"
        . "  --help         Show this help.\n\n";
}

function cronRunnerIsAbsolute($sPath)
{
    return (bool)preg_match('#^([A-Za-z]:[\\\\/]|[\\\\/]{1,2})#', $sPath);
}

function cronRunnerResolvePath($sPath, $sBaseDir)
{
    if ($sPath === '' || cronRunnerIsAbsolute($sPath))
        return $sPath;
    return rtrim($sBaseDir, '/\\') . DIRECTORY_SEPARATOR . $sPath;
}

function cronRunnerLog($sMessage, $sLogFile, $bEcho = true)
{
    $sLine = '[' . date('Y-m-d H:i:s') . '] ' . $sMessage;
    $sDir = dirname($sLogFile);
    if (!is_dir($sDir))
        @mkdir($sDir, 0777, true);
    @file_put_contents($sLogFile, $sLine . PHP_EOL, FILE_APPEND | LOCK_EX);
    if ($bEcho)
        echo $sLine . PHP_EOL;
}

function cronRunnerNextRun($iNow, $iEveryMinutes)
{
    $iStep = max(1, $iEveryMinutes) * 60;
    return (int)((floor($iNow / $iStep) + 1) * $iStep);
}

function cronRunnerStartJob(&$aJob, $iNow, $sNullDevice, $sRunnerLog)
{
    $sLogDir = dirname($aJob['log_file']);
    if (!is_dir($sLogDir))
        @mkdir($sLogDir, 0777, true);

    $sStamp = '[' . date('Y-m-d H:i:s') . ']';
    @file_put_contents($aJob['log_file'], $sStamp . ' ----- start ' . $aJob['name'] . ' -----' . PHP_EOL, FILE_APPEND | LOCK_EX);

    $aDescriptors = array(
        0 => array('file', $sNullDevice, 'r'),
        1 => array('file', $aJob['log_file'], 'a'),
        2 => array('file', $aJob['log_file'], 'a'),
    );

    $aPipes = array();
    $rProc = @proc_open($aJob['command'], $aDescriptors, $aPipes, $aJob['cwd']);
    if (!is_resource($rProc)) {
        cronRunnerLog("error: could not start {$aJob['name']}", $sRunnerLog);
        @file_put_contents($aJob['log_file'], $sStamp . ' ----- could not start -----' . PHP_EOL, FILE_APPEND | LOCK_EX);
        return false;
    }

    $aJob['proc'] = $rProc;
    $aJob['started_at'] = $iNow;
    $aJob['timed_out'] = false;
    cronRunnerLog("start {$aJob['name']}", $sRunnerLog);
    return true;
}

function cronRunnerFinishJob(&$aJob, $sRunnerLog)
{
    $aStatus = proc_get_status($aJob['proc']);
    $iExit = $aStatus['exitcode'];
    @proc_close($aJob['proc']);
    $aJob['proc'] = null;

    $iElapsed = time() - $aJob['started_at'];
    $sNote = $aJob['timed_out'] ? ' (stopped after timeout)' : '';
    cronRunnerLog("finish {$aJob['name']} exit={$iExit} time={$iElapsed}s{$sNote}", $sRunnerLog);
    $sStamp = '[' . date('Y-m-d H:i:s') . ']';
    @file_put_contents($aJob['log_file'], $sStamp . " ----- end {$aJob['name']} exit={$iExit} time={$iElapsed}s{$sNote} -----" . PHP_EOL, FILE_APPEND | LOCK_EX);
}

/* ---------- read options ---------- */

$sSelfDir = __DIR__;
$sConfigPath = '';
$bOnce = false;

for ($i = 1; $i < $argc; $i++) {
    $sArg = $argv[$i];
    if ($sArg === '--once') {
        $bOnce = true;
    } elseif ($sArg === '--help' || $sArg === '-h') {
        echo cronRunnerUsage();
        exit(0);
    } elseif (strpos($sArg, '--config=') === 0) {
        $sConfigPath = substr($sArg, 9);
    } elseif ($sArg === '--config' && isset($argv[$i + 1])) {
        $sConfigPath = $argv[++$i];
    } else {
        fwrite(STDERR, "Unknown option: $sArg\n\n" . cronRunnerUsage());
        exit(2);
    }
}

if ($sConfigPath === '')
    $sConfigPath = $sSelfDir . DIRECTORY_SEPARATOR . 'jobs.json';
elseif (!cronRunnerIsAbsolute($sConfigPath))
    $sConfigPath = getcwd() . DIRECTORY_SEPARATOR . $sConfigPath;

if (!is_file($sConfigPath)) {
    fwrite(STDERR, "Config file not found: $sConfigPath\n");
    exit(2);
}

$aConfig = json_decode(file_get_contents($sConfigPath), true);
if (!is_array($aConfig) || !isset($aConfig['jobs']) || !is_array($aConfig['jobs'])) {
    fwrite(STDERR, "Config file is not valid JSON or has no \"jobs\" list: $sConfigPath\n");
    exit(2);
}

$sBaseDir = dirname($sConfigPath);
$sRunnerLog = cronRunnerResolvePath((string)($aConfig['runner_log'] ?? ''), $sBaseDir);
if ($sRunnerLog === '')
    $sRunnerLog = $sBaseDir . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'cron-runner.log';

/* ---------- prepare jobs ---------- */

$aJobs = array();
foreach ($aConfig['jobs'] as $iIndex => $aRaw) {
    if (!is_array($aRaw)) {
        cronRunnerLog('config error: job #' . ($iIndex + 1) . ' is not an object, skipped', $sRunnerLog);
        continue;
    }

    $sName = trim((string)($aRaw['name'] ?? ''));
    if ($sName === '')
        $sName = 'job-' . ($iIndex + 1);

    $sPhp = cronRunnerResolvePath(trim((string)($aRaw['php'] ?? '')), $sBaseDir);
    $sScript = cronRunnerResolvePath(trim((string)($aRaw['script'] ?? '')), $sBaseDir);
    $sCwd = trim((string)($aRaw['cwd'] ?? ''));
    $sCwd = $sCwd !== '' ? cronRunnerResolvePath($sCwd, $sBaseDir) : ($sScript !== '' ? dirname($sScript) : '');

    $aPhpArgs = array_map('strval', (array)($aRaw['php_args'] ?? array()));
    $aScriptArgs = array_map('strval', (array)($aRaw['script_args'] ?? array()));

    $iEvery = max(1, (int)($aRaw['every_minutes'] ?? 1));
    $iTimeout = max(0, (int)($aRaw['timeout_seconds'] ?? 0));

    $sJobLog = cronRunnerResolvePath((string)($aRaw['log_file'] ?? ''), $sBaseDir);
    if ($sJobLog === '') {
        $sSafeName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $sName);
        $sJobLog = dirname($sRunnerLog) . DIRECTORY_SEPARATOR . $sSafeName . '.log';
    }

    $bValid = true;
    if ($sPhp === '' || !is_file($sPhp)) {
        cronRunnerLog("config error: '$sName' php file not found: $sPhp", $sRunnerLog);
        $bValid = false;
    }
    if ($sScript === '' || !is_file($sScript)) {
        cronRunnerLog("config error: '$sName' script not found: $sScript", $sRunnerLog);
        $bValid = false;
    }
    if ($sCwd === '' || !is_dir($sCwd)) {
        cronRunnerLog("config error: '$sName' working folder not found: $sCwd", $sRunnerLog);
        $bValid = false;
    }

    $bEnabled = ($aRaw['enabled'] ?? true) && $bValid;

    $aJobs[] = array(
        'name' => $sName,
        'enabled' => $bEnabled,
        'command' => array_merge(array($sPhp), $aPhpArgs, array($sScript), $aScriptArgs),
        'cwd' => $sCwd,
        'every' => $iEvery,
        'timeout' => $iTimeout,
        'log_file' => $sJobLog,
        'proc' => null,
        'started_at' => 0,
        'timed_out' => false,
        'next_run' => $bOnce ? 0 : cronRunnerNextRun(time(), $iEvery),
    );
}

/* ---------- run ---------- */

$sNullDevice = (DIRECTORY_SEPARATOR === '\\') ? 'NUL' : '/dev/null';
$bStop = false;

if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler(function ($iEvent) use (&$bStop) {
        if ($iEvent === PHP_WINDOWS_EVENT_CTRL_C || $iEvent === PHP_WINDOWS_EVENT_CTRL_BREAK) {
            $bStop = true;
            return true;
        }
        return false;
    });
}

cronRunnerLog('cron-runner ' . CRON_RUNNER_VERSION . ' started, config: ' . $sConfigPath, $sRunnerLog);
foreach ($aJobs as $aJob) {
    if (!$aJob['enabled']) {
        cronRunnerLog("job '{$aJob['name']}': disabled", $sRunnerLog);
        continue;
    }
    $sNext = $bOnce ? 'now (once mode)' : date('Y-m-d H:i:s', $aJob['next_run']);
    cronRunnerLog("job '{$aJob['name']}': every {$aJob['every']} min, next run: $sNext", $sRunnerLog);
}
cronRunnerLog('press Ctrl+C to stop', $sRunnerLog);

while (!$bStop) {
    $iNow = time();

    foreach ($aJobs as $iKey => &$aJob) {
        if ($aJob['proc'] !== null) {
            $aStatus = proc_get_status($aJob['proc']);
            if ($aStatus['running']) {
                if (!$aJob['timed_out'] && $aJob['timeout'] > 0 && ($iNow - $aJob['started_at']) >= $aJob['timeout']) {
                    cronRunnerLog("timeout {$aJob['name']} after {$aJob['timeout']}s, stopping it", $sRunnerLog);
                    @proc_terminate($aJob['proc']);
                    $aJob['timed_out'] = true;
                }
                if ($aJob['next_run'] !== PHP_INT_MAX && $iNow >= $aJob['next_run']) {
                    cronRunnerLog("skip {$aJob['name']}: previous run is still active", $sRunnerLog);
                    $aJob['next_run'] = cronRunnerNextRun($iNow, $aJob['every']);
                }
                continue;
            }
            cronRunnerFinishJob($aJob, $sRunnerLog);
        }

        if (!$aJob['enabled'])
            continue;

        if ($aJob['next_run'] !== PHP_INT_MAX && $iNow >= $aJob['next_run']) {
            cronRunnerStartJob($aJob, $iNow, $sNullDevice, $sRunnerLog);
            $aJob['next_run'] = $bOnce ? PHP_INT_MAX : cronRunnerNextRun($iNow, $aJob['every']);
        }
    }
    unset($aJob);

    if ($bOnce) {
        $bAnyActive = false;
        foreach ($aJobs as $aJob) {
            if ($aJob['proc'] !== null) {
                $bAnyActive = true;
                break;
            }
        }
        if (!$bAnyActive)
            break;
    }

    usleep(200000);
}

foreach ($aJobs as &$aJob) {
    if ($aJob['proc'] !== null) {
        cronRunnerLog("stopping {$aJob['name']} because the runner is stopping", $sRunnerLog);
        @proc_terminate($aJob['proc']);
        @proc_close($aJob['proc']);
        $aJob['proc'] = null;
    }
}
unset($aJob);

cronRunnerLog('cron-runner stopped', $sRunnerLog);
exit(0);
