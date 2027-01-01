<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\LinkedDocuments;
use App\Lib\Location;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use App\Service\OAuthService;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Schema\Collection;
use Cake\Datasource\ConnectionManager;
use Cake\Mailer\TransportFactory;
use Cake\Utility\Security;
use Throwable;

/**
 * Local installation checks. No outbound requests, deliveries or database writes.
 */
class SmokeCheckCommand extends Command
{
    private const JOBS = ['cde-scan', 'cde-notify', 'cde-verify-requested', 'cde-verify', 'cleanup'];

    private const TABLES = [
        'users', 'companies', 'company_storages', 'projects', 'projects_users', 'cde_spaces', 'cde_entries',
        'cde_documents', 'cde_revisions', 'cde_review_events', 'cde_activity_logs',
        'cde_notifications', 'cde_stage_links', 'cde_smb_assignments', 'cde_synology_accounts',
        'source_links', 'mcp_tokens', 'mcp_clients', 'mcp_grants', 'oauth_tokens',
    ];

    private const SOURCE_COLUMNS = [
        'cde_documents' => ['source_link', 'source_type'],
        'cde_revisions' => ['source_revision'],
        'source_links' => ['id', 'source_project', 'credential', 'category_id', 'with_prices'],
    ];

    /**
     * @var array<string, int>
     */
    private array $counts = [];

    /**
     * @inheritDoc
     */
    public static function getDescription(): string
    {
        return 'Preveri namestitev BIMoblaka ter lokalne servise in časovnike systemd brez sprememb podatkov.';
    }

    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->addOption('scope', [
                'choices' => ['all', 'app', 'systemd'], 'default' => 'all',
                'help' => 'Preglej vse, samo aplikacijo ali samo opravila systemd.',
            ])
            ->addOption('unit-prefix', ['default' => 'bimoblak', 'help' => 'Predpona enot systemd.']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $this->counts = ['OK' => 0, 'WARN' => 0, 'FAIL' => 0];
        if ($args->getOption('scope') !== 'systemd') {
            $this->application($io);
        }
        if ($args->getOption('scope') !== 'app') {
            $this->systemd($io, (string)$args->getOption('unit-prefix'));
        }
        $io->out(sprintf('%d OK, %d WARN, %d FAIL', ...array_values($this->counts)));

        return $this->counts['FAIL'] ? static::CODE_ERROR : static::CODE_SUCCESS;
    }

    /**
     * Run before starting scheduled jobs during deployment.
     */
    private function application(ConsoleIo $io): void
    {
        $this->configuration($io);
        try {
            /** @var \Cake\Database\Connection $db */
            $db = ConnectionManager::get('default');
            $db->execute('SELECT 1')->fetch();
            $this->result($io, true, 'Povezava z bazo');
            $this->database($io, $db);
        } catch (Throwable $e) {
            // Database messages can include credentials, hostnames or query values.
            $this->result($io, false, 'Baza ali branje sheme (' . $e::class . ')');
        }
    }

    /**
     * Read only the state fields for the five scheduled jobs. Never start a job or print its environment.
     *
     * @param list<string> $units Unit names.
     */
    protected function readSystemd(array $units): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux' || !is_dir('/run/systemd/system')) {
            return null;
        }
        if (
            !function_exists('proc_open') || !is_executable('/usr/bin/systemctl') || !is_executable('/usr/bin/timeout')
        ) {
            return '';
        }
        $command = [
            '/usr/bin/timeout', '8s', '/usr/bin/systemctl', 'show', '--no-pager', '--all',
            '--property=Id,LoadState,ActiveState,SubState,UnitFileState,Unit,Type,Result',
            '--property=ExecMainStartTimestampMonotonic',
            '--', ...$units,
        ];
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']];
        // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return '';
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        // A missing unit can give a non-zero exit code alongside useful results for the other units.
        $exit = proc_close($process);

        return $exit === 124 ? '' : (string)$output;
    }

    /**
     * An installation can deliberately leave a job disabled until storage or mail is configured.
     */
    private function systemd(ConsoleIo $io, string $prefix): void
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D', $prefix)) {
            $this->result($io, false, 'systemd', 'Neveljavna predpona enot.');

            return;
        }
        $units = [];
        foreach (self::JOBS as $job) {
            $units[] = "$prefix-$job.timer";
            $units[] = "$prefix-$job.service";
        }
        $output = $this->readSystemd($units);
        if ($output === null) {
            $this->result($io, false, 'systemd', 'Sistem ne uporablja systemd. Opravila niso preverjena.', true);

            return;
        }
        $states = [];
        foreach (explode("\n\n", trim($output)) as $block) {
            $fields = [];
            foreach (explode("\n", $block) as $line) {
                if (str_contains($line, '=')) {
                    [$key, $value] = explode('=', $line, 2);
                    $fields[$key] = $value;
                }
            }
            if (isset($fields['Id'])) {
                $states[$fields['Id']] = $fields;
            }
        }
        if (!$states) {
            $this->result($io, false, 'systemd', 'Branje ni uspelo. Preverite systemctl, timeout in proc_open.');

            return;
        }
        foreach (self::JOBS as $job) {
            $timer = "$prefix-$job.timer";
            $service = "$prefix-$job.service";
            $clock = $states[$timer] ?? [];
            $enabled = in_array($clock['UnitFileState'] ?? '', ['enabled', 'enabled-runtime'], true);
            $active = ($clock['ActiveState'] ?? '') === 'active';
            $required = $active || $enabled || ($clock['ActiveState'] ?? '') === 'failed';
            if (($clock['LoadState'] ?? '') !== 'loaded') {
                $this->result($io, false, $timer, 'Časovnik ni naložen.', !$required);
            } elseif (!$active || !in_array($clock['SubState'] ?? '', ['waiting', 'running'], true)) {
                $this->result($io, false, $timer, 'Časovnik ne teče.', !$required);
            } elseif (($clock['Unit'] ?? '') !== $service) {
                $this->result($io, false, $timer, 'Preverite povezavo s ' . $service);
            } else {
                $this->result($io, $enabled, $timer, 'Časovnik teče, a ni omogočen.', true);
            }
            $this->service($io, $service, $states[$service] ?? [], $required);
        }
    }

    /**
     * A successful oneshot normally returns to inactive/dead between timer events.
     */
    private function service(ConsoleIo $io, string $name, array $state, bool $required): void
    {
        $active = $state['ActiveState'] ?? '';
        if (($state['LoadState'] ?? '') !== 'loaded' || ($state['Type'] ?? '') !== 'oneshot') {
            $this->result($io, false, $name, 'Preverite namestitev servisa in Type=oneshot.', !$required);
        } elseif ($active === 'failed' || ($state['Result'] ?? '') !== 'success') {
            $this->result($io, false, $name, 'Preverite journalctl -u ' . $name, !$required);
        } elseif (in_array($active, ['activating', 'active'], true)) {
            $this->result($io, true, $name . ' (v teku)');
        } elseif ($active !== 'inactive') {
            $this->result($io, false, $name, 'Nepričakovano stanje servisa.', !$required);
        } elseif ((int)($state['ExecMainStartTimestampMonotonic'] ?? 0) === 0) {
            $this->result($io, false, $name, 'Ni podatka o zadnjem zagonu.', true);
        } else {
            $this->result($io, true, $name . ' (zadnji zagon uspešen)');
        }
    }

    /**
     * Emit only fixed labels, migration identifiers and schema names.
     */
    private function result(ConsoleIo $io, bool $ok, string $label, string $hint = '', bool $optional = false): void
    {
        $level = $ok ? 'OK' : ($optional ? 'WARN' : 'FAIL');
        $this->counts[$level]++;
        $tag = ['OK' => 'success', 'WARN' => 'warning', 'FAIL' => 'error'][$level];
        $io->out(sprintf('<%s>%-4s</%s> %s%s', $tag, $level, $tag, $label, $ok ? '' : ' ' . $hint));
    }

    /**
     * Check the CLI runtime and local configuration, never print the settings.
     */
    private function configuration(ConsoleIo $io): void
    {
        $this->result($io, PHP_VERSION_ID >= 80401 && PHP_INT_SIZE === 8, 'PHP CLI 8.4.1+ (64-bit)');
        $extensions = ['gd', 'intl', 'mbstring', 'openssl', 'pdo_mysql', 'zip', 'fileinfo', 'sodium'];
        $missing = array_filter($extensions, fn($name) => !extension_loaded($name));
        $this->result($io, !$missing, 'Razširitve PHP', implode(', ', $missing));
        $this->result($io, !Configure::read('debug'), 'Debug', 'V produkciji ga izklopite.', true);
        $url = (string)Configure::read('App.fullBaseUrl');
        $this->result(
            $io,
            filter_var($url, FILTER_VALIDATE_URL) && str_starts_with($url, 'https://') &&
                !str_ends_with($url, '/') && !str_contains($url, '.example.com'),
            'App.fullBaseUrl',
            'Nastavite javni naslov HTTPS brez končne poševnice.',
            (bool)Configure::read('debug'),
        );
        $this->result($io, strlen(Security::getSalt()) >= 32, 'Security.salt', 'Preverite obstoječo sol.');
        foreach (['tmp' => TMP, 'logs' => LOGS, 'tmp/cache' => CACHE] as $name => $path) {
            $this->result($io, is_dir($path) && is_writable($path), $name, 'Preverite pravice pisanja.');
        }
        foreach (['error.log', 'cli-error.log'] as $name) {
            if (is_file(LOGS . $name)) {
                $this->result($io, is_writable(LOGS . $name), 'logs/' . $name, 'Ni pravice pisanja.');
            }
        }
        $this->result($io, !is_writable(CONFIG), 'config', 'Uporabnik PHP lahko piše v config.', true);
        foreach (['app_local.php', 'oauth_local.php'] as $file) {
            if (is_file(CONFIG . $file)) {
                $this->result($io, is_readable(CONFIG . $file), 'config/' . $file, 'Ni pravice branja.');
            }
        }
        if (Configure::read('Mcp.enabled')) {
            $this->result($io, OAuthService::isConfigured(), 'MCP OAuth', 'Preverite config/oauth_local.php.', true);
        }
        $from = (string)Configure::read('App.fromEmail.from');
        $this->result(
            $io,
            filter_var($from, FILTER_VALIDATE_EMAIL) && !str_ends_with($from, '.invalid') &&
                !str_ends_with($from, '@example.com') && TransportFactory::getConfig('default') !== null,
            'Poštna konfiguracija',
            'Preverite App.fromEmail in EmailTransport.default.',
            true,
        );
        if (Configure::read('Site.enabled')) {
            $this->result(
                $io,
                (bool)filter_var(Configure::read('Site.email'), FILTER_VALIDATE_EMAIL),
                'Site.email',
                'Vpišite naslov za naročila ali izklopite javne strani (Site.enabled).',
                true,
            );
        }
        foreach ([LinkedDocuments::COMPOSITES, LinkedDocuments::QUANTS] as $provider) {
            $ok = (new LinkedDocuments($provider))->url() !== '';
            $hint = 'Preverite ' . strtoupper($provider) . '_URL, če uporabljate povezavo.';
            $this->result($io, $ok, $provider, $hint, true);
        }
        foreach (['pdftoppm', 'pdftotext'] as $tool) {
            $exe = (string)Configure::read('Poppler.' . $tool, $tool);
            $paths = explode(PATH_SEPARATOR, (string)getenv('PATH'));
            $found = is_executable($exe) || array_any($paths, fn($dir) => is_executable($dir . DS . $exe));
            $ok = $found && function_exists('proc_open');
            $this->result($io, $ok, $tool, 'Preverite poppler-utils in proc_open.', true);
        }
    }

    /**
     * Bypass the production metadata cache so a stale cache cannot hide schema drift.
     */
    private function database(ConsoleIo $io, Connection $db): void
    {
        $schema = new Collection($db);
        $tables = $schema->listTablesWithoutViews();
        $missing = array_diff(self::TABLES, $tables);
        $this->result($io, !$missing, 'Tabele', 'Manjkajo ' . implode(', ', $missing));
        foreach (self::SOURCE_COLUMNS as $table => $required) {
            if (in_array($table, $tables, true)) {
                $columns = array_diff($required, $schema->describe($table)->columns());
                $this->result($io, !$columns, $table, 'Manjkajo stolpci ' . implode(', ', $columns));
            }
        }

        // Reading the ledger directly avoids creating it or switching connections on a fresh install.
        $legacy = Configure::read('Migrations.legacyTables') ?? in_array('phinxlog', $tables, true);
        $history = $legacy ? 'phinxlog' : 'cake_migrations';
        $files = glob(CONFIG . 'Migrations' . DS . '[0-9]*_*.php');
        if (!$files || !in_array($history, $tables, true)) {
            $this->result($io, false, 'Migracije', 'Preverite config/Migrations in tabelo ' . $history);
        } else {
            $sql = $legacy
                ? 'SELECT version FROM phinxlog'
                : 'SELECT version FROM cake_migrations WHERE plugin IS NULL';
            $applied = array_flip(array_column($db->execute($sql)->fetchAll('assoc'), 'version'));
            $pending = [];
            foreach ($files as $file) {
                $version = explode('_', basename($file), 2)[0];
                if (!isset($applied[$version])) {
                    $pending[] = $version;
                }
            }
            $hint = 'Zaženite migrations migrate --no-lock za ' . implode(', ', $pending);
            $this->result($io, !$pending, 'Migracije', $hint);
        }
        if ($missing) {
            return;
        }
        $admin = $db->execute("SELECT 1 FROM users WHERE role = 'system' AND active = 1 LIMIT 1")->fetch();
        $this->result($io, (bool)$admin, 'Sistemski skrbnik', 'Ni aktivnega sistemskega skrbnika.', true);
        $this->storage($io, $db);
    }

    /**
     * Check the saved settings of each company without connecting. A company with linked projects needs them.
     */
    private function storage(ConsoleIo $io, Connection $db): void
    {
        $owners = $db->execute(
            'SELECT DISTINCT p.owner_id FROM projects p INNER JOIN cde_spaces s ON s.project_id = p.id ' .
            'INNER JOIN companies c ON c.id = p.owner_id WHERE p.active = 1 AND c.active = 1',
        )->fetchAll('assoc');
        $ids = array_column($owners, 'owner_id');
        if (Configure::read('Cde.password') !== null || Configure::read('Cde.roots') !== null) {
            $hint = 'Shramba je zdaj v nastavitvah podjetij. Odstranite url, account, password, tenant in roots.';
            $this->result($io, false, 'Stare nastavitve Cde v app_local.php', $hint, true);
        }
        $companies = $db->execute('SELECT id FROM companies WHERE active = 1')->fetchAll('assoc');
        if (!$companies) {
            $this->result($io, false, 'Shramba podjetij', 'Ni aktivnih podjetij.', true);
        }
        foreach (array_column($companies, 'id') as $id) {
            try {
                StorageProvider::create((new Location($id))->settings);
                $this->result($io, true, 'Shramba podjetja ' . $id);
            } catch (StorageException) {
                $hint = 'V portalu preverite Podjetja > Shramba. Manjka povezava ali pa se mapa prekriva z drugo.';
                $this->result($io, false, 'Shramba podjetja ' . $id, $hint, !in_array($id, $ids, true));
            }
        }
    }
}
