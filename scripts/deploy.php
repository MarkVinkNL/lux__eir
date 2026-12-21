<?php

if (PHP_SAPI !== 'cli') {
  fwrite(STDERR, "Run from the command line: php eir/run.php\n");
  exit(1);
}

include_once __DIR__ . '/helpers.php';

include_once __DIR__ . '/cli.php';

$eir = dirname(realpath(dirname(__FILE__)));
eirAssertToolDirectory($eir);
$home = dirname($eir);
$DS = DIRECTORY_SEPARATOR;

$cli
  ->setEir($eir)
  ->setHome($home);

$cli->argument(['-h', '-help', '--help'], function () use ($cli) {
  $cli
    ->echo('Eir — Environment deploy tool')
    ->echo('')
    ->echo('  php eir/run.php          Initial install (no app/), local refresh, or server Deploy')
    ->echo('  php eir/run.php -u       Upgrade Eir (workspace pull only if a remote exists; does not touch app/)')
    ->echo('  php eir/run.php -f       Force Deploy even if last_commit matches remote')
    ->echo('  php eir/run.php -r       Rollback: swap backup/ ↔ app/')
    ->echo('  php eir/run.php -i       Import: dump remote MySQL into local DB_* (local only)')
    ->echo('  php eir/run.php -m       Import: copy remote images/ and files/ (local only)')
    ->echo('  php eir/run.php -s       Silent')
    ->exit(0);
});

$cli
  ->setupLog($home . $DS . 'deploy.log')
  ->setupConfig($home . $DS . '.config')
  ->cd($home)
  ->clear();

$config = $cli->config();
$siteFolder = $cli->config('EIR_SITE_FOLDER');
$site = $home . $DS . $siteFolder;
$new = $home . $DS . 'new_' . $siteFolder;
$backup = $home . $DS . 'backup';
$git = $cli->config('EIR_SYS_GIT');
$php = $cli->config('EIR_SYS_PHP');
$composer = $cli->config('EIR_SYS_COMPOSER');
$sysEnv = $cli->config('EIR_SYS_ENV');
$repository = $cli->config('EIR_GIT_REPOSITORY');
$branch = $cli->config('EIR_GIT_REMOTE_BRANCH');
$subdir = eirGitSubdir($cli);

$cli
  ->echo('---------------------------------------------------------------')
  ->echo('| EIR  : ' . $eir)
  ->echo('| home : ' . $home)
  ->echo('| site : ' . $site . ($subdir !== '' ? '  (from repo ' . $subdir . '/)' : ''))
  ->echo('| env  : ' . $sysEnv)
  ->echo('---------------------------------------------------------------' . PHP_EOL);

/**
 * Upgrade Eir. Workspace git is local-only: pull only if a remote exists.
 * Does not touch Application (app/), including a local app submodule.
 */
$cli->argument(['-u', '-upgrade'], function () use ($cli, $home, $eir, $git, $DS, $siteFolder) {
  $cli->cd($home);
  eirEnsureGithubSsh($cli);

  if (!execCheck($git . ' rev-parse --git-dir 2>&1')) {
    $cli->error('Environment root is not a git repository')->exit(1);
  }

  if (eirWorkspaceHasRemote($git)) {
    $cli->echo('Pulling workspace...');
    exec($git . ' pull', $pullOutput, $pullCode);
    if ($pullCode !== 0) {
      $cli->echo('Workspace pull skipped (no upstream, or pull failed). Continuing with Eir update.');
      if (!empty($pullOutput)) {
        $cli->echo(implode(PHP_EOL, $pullOutput));
      }
    }
  } else {
    $cli->echo('No workspace remote — updating Eir only.');
  }

  $eirGit = $eir . $DS . '.git';
  if (!is_dir($eirGit) && !is_file($eirGit)) {
    $cli->echo('Initializing Eir submodule...');
    execOrFail($git . ' submodule update --init -- eir', $cli);
  }

  $cli->cd($eir);
  $cli->echo('Updating Eir to origin/main...');
  execOrFail($git . ' fetch --all', $cli);
  execOrFail($git . ' reset --hard origin/main', $cli);

  $cli
    ->echo('Upgrade complete. Application (' . $siteFolder . '/) was not touched.')
    ->exit(0);
});

/**
 * Rollback: swap backup ↔ app. Does not change last_commit or reverse migrations.
 */
$cli->argument(['-r', '-rollback', '--rollback'], function () use ($cli, $home, $site, $backup, $DS, $siteFolder) {
  $cli->cd($home);

  if (!is_dir($backup)) {
    $cli->error('No backup/ directory — nothing to roll back')->exit(1);
  }

  if (!is_dir($site)) {
    $cli->error('No ' . $siteFolder . '/ directory to swap with backup')->exit(1);
  }

  $rolling = $home . $DS . $siteFolder . '--rolling';
  if (is_dir($rolling)) {
    execOrFail('rm -rf ' . escapeshellarg($rolling), $cli);
  }

  $cli->echo('Rolling back: backup/ ↔ ' . $siteFolder . '/');
  execOrFail('mv ' . escapeshellarg($site) . ' ' . escapeshellarg($rolling), $cli);
  execOrFail('mv ' . escapeshellarg($backup) . ' ' . escapeshellarg($site), $cli);
  execOrFail('mv ' . escapeshellarg($rolling) . ' ' . escapeshellarg($backup), $cli);

  $cli->echo('Rollback complete. last_commit unchanged.')->exit(0);
});

/**
 * Import: dump remote MySQL and/or copy remote images/ + files/ (local only).
 * When app/ is missing, Initial install handles -i / -m instead (auto-Import).
 */
$wantDbImport = argCheck(['-i', '-import']);
$wantMediaImport = argCheck(['-m', '-media', '-import-media']);

if ($wantDbImport || $wantMediaImport) {
  if (argCheck(['-s', '-silent'])) {
    $cli->error('Import is interactive — cannot combine -i/-m with -s')->exit(1);
  }

  if ($sysEnv !== 'local') {
    $cli->error('Import is local-only (EIR_SYS_ENV must be local)')->exit(1);
  }

  // No app/ yet: fall through to Initial install, which auto-Imports when -i/-m is set.
  if (is_dir($site)) {
    $cli->cd($home);
    if ($wantDbImport) {
      $cli->echo('Import into ' . $siteFolder . '/ database');
      eirImportDatabase($cli, $home);
      eirMigrateAndClear($cli, $php, $site);
    }
    if ($wantMediaImport) {
      $cli->echo('Import media into images/ and files/');
      eirImportMedia($cli, $home);
    }
    $cli->echo('Import complete.')->exit(0);
  }
}

/**
 * Compile .env into $targetDir/.env from templates + config overlay + optional APP_KEY preserve.
 */
function eirCompileEnv(CLI $cli, array $config, string $targetDir, ?string $liveSiteDir = null): array
{
  $cli->echo('Generating ENV file for ' . $targetDir);

  // .env.example supplies the key schema; later files overwrite values.
  $envFormat = array_merge(
    parseEnvFile(findNamedFile($targetDir, '.env.example')),
    parseEnvFile(findNamedFile($targetDir, '.env.default')),
    parseEnvFile(findNamedFile($targetDir, '.env.template'))
  );

  $envFormat = array_filter($envFormat, function ($key) {
    return strpos($key, '#') !== 0;
  }, ARRAY_FILTER_USE_KEY);

  foreach ($config as $key => $value) {
    if (str_starts_with($key, 'EIR_')) {
      continue;
    }
    if (isset($envFormat[$key])) {
      $envFormat[$key] = $value;
    }
  }

  $preserveFrom = $liveSiteDir ?: $targetDir;
  $liveEnv = $preserveFrom . DIRECTORY_SEPARATOR . '.env';
  if (file_exists($liveEnv)) {
    $original = parseEnvFile($liveEnv);
    $preservedKey = eirNormalizeAppKey((string) ($original['APP_KEY'] ?? ''));
    if ($preservedKey !== '') {
      $envFormat['APP_KEY'] = $preservedKey;
    }
  }

  if (empty($envFormat)) {
    $cli->error('No env keys found (missing .env.example/.env.default/.env.template?)')->exit(1);
  }

  arrayToEnvFile($envFormat, $targetDir . DIRECTORY_SEPARATOR . '.env');
  return $envFormat;
}

function eirComposerInstall(CLI $cli, string $composer, string $sysEnv, string $cwd): void
{
  chdir($cwd);
  $params = ($sysEnv === 'production') ? ' --no-dev -o' : ' -o';
  $cli->echo('composer install' . $params);
  execOrFail($composer . ' install' . $params, $cli);
}

function eirMigrateAndClear(CLI $cli, string $php, string $cwd): void
{
  chdir($cwd);
  $cli->echo('artisan migrate --force');
  execOrFail($php . ' artisan migrate --force', $cli);
  $cli->echo('artisan cache:clear');
  execOrFail($php . ' artisan cache:clear', $cli);
}

function eirEnsureAppKey(CLI $cli, string $php, string $cwd, array $envFormat): void
{
  if (eirAppKeyIsPresent($envFormat['APP_KEY'] ?? null)) {
    return;
  }

  $envFile = $cwd . DIRECTORY_SEPARATOR . '.env';
  eirWriteUnquotedEmptyAppKey($envFile);

  chdir($cwd);
  $cli->echo('artisan key:generate');
  execOrFail($php . ' artisan key:generate', $cli);

  if (eirRepairGeneratedAppKey($envFile)) {
    $cli->echo('Repaired quoted APP_KEY leftover from key:generate');
  }
}

/**
 * Clone the Application into $target.
 * With EIR_GIT_SUBDIR set, only that folder of the repository ends up in $target (no .git);
 * the returned commit/tree hashes are what last_commit records.
 *
 * @return array{commit: string, tree: ?string}|null null when $target is a plain clone (read hashes from it)
 */
function eirCloneApp(CLI $cli, string $git, string $repository, string $branch, string $target, string $sysEnv): ?array
{
  eirEnsureGithubSsh($cli);

  $subdir = eirGitSubdir($cli);
  if ($subdir !== '') {
    return eirCloneAppSubdir($cli, $git, $repository, $branch, $subdir, $target);
  }

  // Local: full fetch refspec so other branches are available for development.
  // Server: single-branch keeps Deploy clones small.
  $singleBranch = ($sysEnv === 'local') ? '' : ' --single-branch';
  $cli->echo('Cloning ' . $repository . ' (' . $branch . ')' . ($singleBranch === '' ? ' [all remotes]' : ' [single-branch]') . ' → ' . $target);
  execOrFail(
    $git . ' clone -b ' . escapeshellarg($branch) . $singleBranch . ' ' . escapeshellarg($repository) . ' ' . escapeshellarg($target),
    $cli
  );

  chdir($target);
  execOrFail($git . ' submodule update --init --recursive', $cli);

  return null;
}

/**
 * Monorepo: sparse, shallow clone of $subdir into "$target--repo", then move $subdir to $target.
 *
 * @return array{commit: string, tree: string}
 */
function eirCloneAppSubdir(CLI $cli, string $git, string $repository, string $branch, string $subdir, string $target): array
{
  $DS = DIRECTORY_SEPARATOR;
  $repo = $target . '--repo';
  $q = escapeshellarg($repo);

  if (file_exists($target)) {
    $cli->error('Clone target already exists: ' . $target)->exit(1);
  }

  try {
    eirRemoveDirectory($repo);
  } catch (RuntimeException $e) {
    $cli->error($e->getMessage())->exit(1);
  }

  $cli->echo('Cloning ' . $repository . ' (' . $branch . ') [sparse: ' . $subdir . '/] → ' . $target);
  if (eirGitSupportsSparseClone($git)) {
    execOrFail(
      $git . ' clone -q --depth 1 --filter=blob:none --sparse --single-branch -b ' . escapeshellarg($branch)
        . ' ' . escapeshellarg($repository) . ' ' . $q . ' 2>&1',
      $cli
    );
    execOrFail($git . ' -C ' . $q . ' sparse-checkout set ' . escapeshellarg($subdir) . ' 2>&1', $cli);
  } else {
    // git < 2.25: no clone --sparse / sparse-checkout command. Same result via core.sparseCheckout;
    // downloads all files of the one commit, but only checks out $subdir.
    execOrFail(
      $git . ' clone -q --depth 1 --no-checkout --single-branch -b ' . escapeshellarg($branch)
        . ' ' . escapeshellarg($repository) . ' ' . $q . ' 2>&1',
      $cli
    );
    execOrFail($git . ' -C ' . $q . ' config core.sparseCheckout true 2>&1', $cli);

    $infoDir = $repo . $DS . '.git' . $DS . 'info';
    if (!is_dir($infoDir) && !mkdir($infoDir, 0777, true) && !is_dir($infoDir)) {
      $cli->error('Could not create ' . $infoDir)->exit(1);
    }
    if (file_put_contents($infoDir . $DS . 'sparse-checkout', "/.gitmodules\n/" . $subdir . "/\n") === false) {
      $cli->error('Could not write sparse-checkout in ' . $infoDir)->exit(1);
    }

    execOrFail($git . ' -C ' . $q . ' checkout -q ' . escapeshellarg($branch) . ' 2>&1', $cli);
  }

  // Submodules inside the Application folder only (e.g. not eir/ at the repo root).
  if (is_file($repo . $DS . '.gitmodules')) {
    execOrFail($git . ' -C ' . $q . ' submodule update --init --recursive --depth 1 -- ' . escapeshellarg($subdir) . ' 2>&1', $cli);
  }

  $commit = execValue($git . ' -C ' . $q . ' rev-parse HEAD');
  $tree = execValue($git . ' -C ' . $q . ' rev-parse ' . escapeshellarg('HEAD:' . $subdir));
  if (!is_string($commit) || !is_string($tree)) {
    $cli->error('Could not read commit/tree hash of ' . $subdir . '/ in ' . $repo)->exit(1);
  }

  $source = $repo . $DS . str_replace('/', $DS, $subdir);
  if (!is_file($source . $DS . 'artisan')) {
    $cli->error('EIR_GIT_SUBDIR=' . $subdir . ' does not contain a Laravel Application (no artisan)')->exit(1);
  }

  if (!rename($source, $target)) {
    $cli->error('Could not move ' . $source . ' → ' . $target)->exit(1);
  }

  try {
    eirRemoveDirectory($repo);
  } catch (RuntimeException $e) {
    $cli->echo('Could not remove ' . $repo . ' (removed on the next Deploy): ' . $e->getMessage());
  }

  return ['commit' => $commit, 'tree' => $tree];
}

/**
 * Write last_commit from a subdir clone's hashes, or from the plain clone at $sitePath.
 */
function eirRecordDeployedCommit(CLI $cli, string $home, string $sitePath, string $git, ?array $cloned): void
{
  if ($cloned !== null) {
    eirWriteLastCommit($cli, $home, $cloned['commit'], $cloned['tree']);
    return;
  }

  writeLastCommit($sitePath, $home, $git, $cli);
}

/**
 * Initial install when app/ is missing.
 * Clone is the same; locally the clone is then registered as a workspace submodule.
 * Local may Import an external database and/or remote media instead of starting empty.
 */
function eirInitialInstall(
  CLI $cli,
  array $config,
  string $home,
  string $site,
  string $siteFolder,
  string $git,
  string $php,
  string $composer,
  string $sysEnv,
  string $repository,
  string $branch
): void {
  $cli->echo('Initial install: ' . $site . ' is missing');

  if (is_dir($site)) {
    $cli->error('Site folder unexpectedly exists')->exit(1);
  }

  $cloned = eirCloneApp($cli, $git, $repository, $branch, $site, $sysEnv);

  // A subdir clone has no .git of its own, so it cannot become a submodule.
  if ($sysEnv === 'local' && $cloned === null) {
    eirEnsureLocalAppSubmodule($cli, $git, $home, $siteFolder, $repository, $branch);
  }

  $envFormat = eirCompileEnv($cli, $config, $site);
  eirComposerInstall($cli, $composer, $sysEnv, $site);
  eirEnsureAppKey($cli, $php, $site, $envFormat);

  $doImport = false;
  $doMediaImport = false;
  if ($sysEnv === 'local') {
    if (argCheck(['-i', '-import']) || argCheck(['-m', '-media', '-import-media'])) {
      if (argCheck(['-s', '-silent'])) {
        $cli->error('Import is interactive — cannot combine -i/-m with -s')->exit(1);
      }
    }
    if (argCheck(['-i', '-import'])) {
      $doImport = true;
    } elseif (!argCheck(['-s', '-silent'])) {
      $doImport = $cli->promptBool(
        'Import an external database instead of an empty migrate? Type yes: ',
        'yes'
      );
    }
    if (argCheck(['-m', '-media', '-import-media'])) {
      $doMediaImport = true;
    } elseif (!argCheck(['-s', '-silent'])) {
      $doMediaImport = $cli->promptBool(
        'Import remote images/ and files/? Type yes: ',
        'yes'
      );
    }
  }

  if ($doImport) {
    eirImportDatabase($cli, $home);
  }

  if ($doMediaImport) {
    eirImportMedia($cli, $home);
  }

  eirMigrateAndClear($cli, $php, $site);
  eirRecordDeployedCommit($cli, $home, $site, $git, $cloned);

  $cli->echo('Initial install complete.')->exit(0);
}

/**
 * Local refresh when app/ exists.
 */
function eirLocalExisting(
  CLI $cli,
  array $config,
  string $home,
  string $site,
  string $siteFolder,
  string $git,
  string $composer,
  string $sysEnv,
  string $php,
  string $repository,
  string $branch
): void {
  $cli->echo('Local refresh');
  if (eirGitSubdir($cli) === '') {
    eirEnsureLocalAppSubmodule($cli, $git, $home, $siteFolder, $repository, $branch);
  } else {
    // Monorepo: the Application folder is tracked by the workspace (or a subdir clone) — no submodule.
    $cli->echo('EIR_GIT_SUBDIR set — skipping submodule registration for ' . $siteFolder . '/');
  }
  $envFormat = eirCompileEnv($cli, $config, $site, $site);

  if (!is_dir($site . DIRECTORY_SEPARATOR . 'vendor')) {
    eirComposerInstall($cli, $composer, $sysEnv, $site);
  }

  eirEnsureAppKey($cli, $php, $site, $envFormat);
  eirEnsurePublicMediaLinks($cli, $home, $site);

  $cli->echo('Local refresh complete.')->exit(0);
}

/**
 * Server Deploy when app/ exists.
 */
function eirServerDeploy(
  CLI $cli,
  array $config,
  string $home,
  string $site,
  string $new,
  string $backup,
  string $siteFolder,
  string $git,
  string $php,
  string $composer,
  string $sysEnv,
  string $repository,
  string $branch
): void {
  $DS = DIRECTORY_SEPARATOR;
  $subdir = eirGitSubdir($cli);
  $cli->cd($site);

  // Commit gate. Monorepo (EIR_GIT_SUBDIR): compare the tree hash of that folder, so commits
  // outside it do not trigger a Deploy. Otherwise: compare the branch tip commit.
  do {
    if (argCheck(['-f', '-force'])) {
      break;
    }
    if (!is_dir($site)) {
      break;
    }
    if (!file_exists($home . $DS . 'last_commit')) {
      break;
    }

    $deployed = eirReadLastCommit($home);

    if ($subdir !== '') {
      $remoteHash = eirRemoteSubdirTreeHash($git, $repository, $branch, $subdir, $new . '--probe');
      $deployedHash = $deployed['tree'];
      $unchanged = 'No changes in ' . $subdir . '/ — stop Deploy';
    } else {
      if (!execCheck($git . ' rev-parse --git-dir 2>&1')) {
        break;
      }
      $remoteHash = remoteCommitHash($git, $repository, $branch);
      $deployedHash = $deployed['commit'];
      $unchanged = 'No new commit — stop Deploy';
    }

    if ($remoteHash && $remoteHash === $deployedHash) {
      $cli
        ->echo($unchanged)
        ->echo($remoteHash)
        ->echo('Use -f or -force to redeploy')
        ->exit(0);
    }
  } while (0);

  $cli->cd($home);

  $backupOld = $home . $DS . 'backup--old';
  if (is_dir($backup)) {
    if (is_dir($backupOld)) {
      execOrFail('rm -rf ' . escapeshellarg($backupOld), $cli);
    }
    execOrFail('mv ' . escapeshellarg($backup) . ' ' . escapeshellarg($backupOld), $cli);
  }

  if (is_dir($new)) {
    execOrFail('rm -rf ' . escapeshellarg($new), $cli);
  }

  $cloned = eirCloneApp($cli, $git, $repository, $branch, $new, $sysEnv);
  $envFormat = eirCompileEnv($cli, $config, $new, $site);
  eirComposerInstall($cli, $composer, $sysEnv, $new);
  eirEnsureAppKey($cli, $php, $new, $envFormat);

  // Migrate/cache on new_app — failure aborts without swap
  eirMigrateAndClear($cli, $php, $new);

  eirRecordDeployedCommit($cli, $home, $new, $git, $cloned);

  $cli->cd($home);
  $cli->echo('Swapping ' . $siteFolder . ' ↔ backup');

  if (is_dir($site)) {
    execOrFail('mv ' . escapeshellarg($site) . ' ' . escapeshellarg($backup), $cli);
  }

  execOrFail('mv ' . escapeshellarg($new) . ' ' . escapeshellarg($site), $cli);

  if (is_dir($backupOld)) {
    execOrFail('rm -rf ' . escapeshellarg($backupOld), $cli);
  }

  $cli->echo('Deploy complete.')->exit(0);
}

// --- Main -------------------------------------------------------------------

if (!is_dir($site)) {
  eirInitialInstall($cli, $config, $home, $site, $siteFolder, $git, $php, $composer, $sysEnv, $repository, $branch);
}

if ($sysEnv === 'local') {
  eirLocalExisting($cli, $config, $home, $site, $siteFolder, $git, $composer, $sysEnv, $php, $repository, $branch);
}

eirServerDeploy($cli, $config, $home, $site, $new, $backup, $siteFolder, $git, $php, $composer, $sysEnv, $repository, $branch);
