# XAMPP Cron Runner

Runs a real cron job through the PHP server just like online host.

A small cron scheduler for local XAMPP projects on Windows.
It runs PHP scripts by the PC clock. It does **not** use Windows Task Scheduler,
and it does **not** need a batch file schedule.

Use it while you work on CMS sites in `htdocs` that expect a cron job,
for example Dolphin's `periodic/cron.php`.

May also be used with Xampp to provide an online service from a home based server,
such as running a local hometown or regional social media site.

## How it works

The runner is one PHP CLI script. Keep its console window open while you work.
It checks the PC clock every second and starts each due job with `php.exe`.

- Runs a job on minute boundaries, every N minutes.
- Does not start a second run of the same job while the first run is still active.
  It logs a `skip` line instead.
- Stops a job that runs longer than `timeout_seconds`.
- Writes start, finish, skip, timeout and error lines to a runner log.
- Captures the screen output of each job in its own log file.

## Requirements

- Windows with XAMPP. PHP CLI is at `C:\xampp\php\php.exe`.
- PHP 7.4 or newer.

## Install

1. Copy this folder to any place you like. It does not have to be inside `htdocs`.
2. Copy `jobs.example.json` to `jobs.json` and edit the paths.
3. Double-click `start-cron-runner.cmd`. Keep the black window open.

Press `Ctrl+C` or close the window to stop. Jobs that are still running are stopped too.

To start it at sign-in (optional): right-click `start-cron-runner.cmd`,
choose "Create shortcut", press `Win+R`, type `shell:startup`, and put the shortcut there.

## Configure jobs

One top-level list named `jobs` in `jobs.json`. One object per job.

| Field | Meaning | Default |
| --- | --- | --- |
| `name` | Short name used in logs | `job-1`, `job-2`, ... |
| `enabled` | `true` to run it, `false` to keep it off | `true` |
| `php` | Full path to `php.exe` | required |
| `php_args` | List of PHP options, for example `["-q"]` | `[]` |
| `script` | Full path to the PHP file to run | required |
| `script_args` | List of arguments for the script | `[]` |
| `cwd` | Working folder for the run | folder of `script` |
| `every_minutes` | Run every N minutes, aligned to the clock | `1` |
| `timeout_seconds` | Stop the job after N seconds. `0` means no limit | `0` |
| `log_file` | File for the job's screen output | `logs/<name>.log` |

Relative paths start from the folder that holds the config file.
Use `/` in paths, for example `C:/xampp/htdocs/mysite/tasks/run.php`.

The top-level field `runner_log` sets the runner log file.
Default: `logs/cron-runner.log`.

### Example: CMS with its own cron file

Some CMS files check their own schedule table, like Dolphin's `periodic/cron.php`.
Point `script` to that file and run it every minute. The file decides which of its own jobs are due.

```json
{
  "name": "dolphin-cron",
  "enabled": true,
  "php": "C:/xampp/php/php.exe",
  "php_args": ["-q"],
  "script": "C:/xampp/htdocs/dolph8/periodic/cron.php",
  "cwd": "C:/xampp/htdocs/dolph8/periodic",
  "every_minutes": 1,
  "timeout_seconds": 900
}
```

### Example: a plain script every 5 minutes

```json
{
  "name": "mysite-cleanup",
  "enabled": true,
  "php": "C:/xampp/php/php.exe",
  "script": "C:/xampp/htdocs/mysite/tasks/cleanup.php",
  "cwd": "C:/xampp/htdocs/mysite/tasks",
  "every_minutes": 5,
  "timeout_seconds": 300
}
```

Add as many objects as you need. After you edit `jobs.json`, stop and start the runner.
The runner log shows the next run time of each job.

## Test the config

```
C:\xampp\php\php.exe cron-runner.php --once
```

`--once` runs every enabled job one time now, waits for it to end, then exits.

Other options:

```
--config=PATH   Use a different job file. Default: jobs.json next to the runner.
--help          Show the help text.
```

## Logs

- `logs/cron-runner.log` - runner events: start, finish, skip, timeout, config errors.
- `logs/<job-name>.log` - the screen output of the job, with start and end markers.

The `logs` folder and `jobs.json` are ignored by git.

## Limits

- The runner runs only while its window is open and the PC is awake.
- A job missed while the PC was off or asleep does not run at startup.
  It runs at its next regular time.
- It is not a Windows service. It is made for local development with XAMPP.

## License

MIT. See `LICENSE`.
