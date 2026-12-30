<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\FileCache;
use Cake\Cache\Cache;
use Cake\Cache\Engine\FileEngine;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\I18n\DateTime;
use DirectoryIterator;

/**
 * Remove expired access records and cached files. Project files, revisions and logs stay untouched.
 */
class CleanupCommand extends Command
{
    /**
     * Keep ended connections this long for the account page and for questions about access.
     */
    private const DAYS = 90;

    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'cleanup';
    }

    /**
     * @inheritDoc
     */
    public static function getDescription(): string
    {
        return 'Remove expired OAuth and MCP records and old cached files.';
    }

    /**
     * An unexpired used token stays: its second use reveals a stolen token and revokes the connection.
     * An expired token is refused before that check, so its record has no further use.
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $old = DateTime::now()->subDays(self::DAYS);
        $tokens = $this->fetchTable('OauthTokens');
        $grants = $this->fetchTable('McpGrants');
        $clients = $this->fetchTable('McpClients');
        $count = $tokens->deleteAll(['expires <' => DateTime::now()->subDays(1)]);
        $ended = ['OR' => ['expires <' => $old, 'revoked <' => $old]];
        $count += $tokens->deleteAll(['grant_id IN' => $grants->find()->select(['id'])->where($ended)]);
        $count += $grants->deleteAll($ended);
        $count += $this->fetchTable('McpTokens')->deleteAll(['expires <' => $old]);
        // Registration is public. Remove the clients that never received or no longer have a connection.
        $count += $clients->deleteAll([
            'created <' => $old,
            'OR' => ['last_used IS' => null, 'last_used <' => $old],
            'id NOT IN' => $grants->find()->select(['client_id'])->where(['client_id IS NOT' => null]),
        ]);
        $files = (new FileCache())->prune();
        foreach (['limits', 'cde_index', 'cde_thumbnails'] as $name) {
            $files += $this->expired($name);
        }
        $io->out(sprintf('Removed %d expired records and %d cached files.', $count, $files));

        return static::CODE_SUCCESS;
    }

    /**
     * The file cache never removes entries that nobody reads again. None of these caches keeps data over a day.
     */
    private function expired(string $name): int
    {
        $folder = Cache::getConfig($name)['path'] ?? null;
        if (!Cache::pool($name) instanceof FileEngine || !$folder || !is_dir($folder)) {
            return 0;
        }
        $removed = 0;
        foreach (new DirectoryIterator($folder) as $item) {
            if ($item->isFile() && $item->getMTime() < time() - 2 * 86400) {
                // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
                $removed += (int)@unlink($item->getPathname());
            }
        }

        return $removed;
    }
}
