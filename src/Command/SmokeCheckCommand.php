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
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Schema\Collection;
use Cake\Datasource\ConnectionManager;
use Cake\Mailer\TransportFactory;
use Cake\Utility\Security;
use Cake\Validation\Validation;
use Throwable;

/**
 * Local installation checks. No outbound requests, deliveries or database writes.
 */
class SmokeCheckCommand extends Command
{
    private const TABLES = [
        'users', 'companies', 'projects', 'projects_users', 'cde_spaces', 'cde_entries',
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
        return 'Preveri namestitev BIMoblaka brez sprememb podatkov in povezovanja z zunanjimi storitvami.';
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $this->counts = ['OK' => 0, 'WARN' => 0, 'FAIL' => 0];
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

        $io->out(sprintf('%d OK, %d WARN, %d FAIL', ...array_values($this->counts)));

        return $this->counts['FAIL'] ? static::CODE_ERROR : static::CODE_SUCCESS;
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
        $this->synology($io, $db);
    }

    /**
     * Match active projects to company roots using the same validation as the folder picker.
     */
    private function synology(ConsoleIo $io, Connection $db): void
    {
        $owners = $db->execute(
            'SELECT DISTINCT p.owner_id FROM projects p INNER JOIN cde_spaces s ON s.project_id = p.id ' .
            'INNER JOIN companies c ON c.id = p.owner_id WHERE p.active = 1 AND c.active = 1',
        )->fetchAll('assoc');
        $ids = array_column($owners, 'owner_id');
        $roots = (array)Configure::read('Cde.roots');
        try {
            StorageProvider::create();
            $this->result($io, true, 'Shramba projektov (nastavitve)');
        } catch (StorageException) {
            $hint = 'Preverite Cde.provider, url, account in password, za SharePoint tudi tenant.';
            $this->result($io, false, 'Shramba projektov', $hint, !$ids);
        }
        $companies = $db->execute('SELECT id FROM companies WHERE active = 1')->fetchAll('assoc');
        $active = array_column($companies, 'id');
        if (!$active && !$roots) {
            $this->result($io, false, 'Cde.roots', 'Ni nastavljenih map podjetij.', true);
        }
        foreach (array_unique([...$active, ...array_keys($roots)]) as $id) {
            if (!is_string($id) || !Validation::uuid($id)) {
                $this->result($io, false, 'Cde.roots', 'Preverite UUID podjetja.', true);
                continue;
            }
            if (!in_array($id, $active, true)) {
                $this->result($io, false, 'Cde.roots.' . $id, 'Ni aktivnega podjetja s tem UUID.', true);
                continue;
            }
            try {
                new Location($id);
                $this->result($io, true, 'Cde.roots.' . $id);
            } catch (StorageException) {
                $hint = 'Manjkajoča, neveljavna ali prekrivajoča se mapa.';
                $this->result($io, false, 'Cde.roots.' . $id, $hint, !in_array($id, $ids, true));
            }
        }
    }
}
