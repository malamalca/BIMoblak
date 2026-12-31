<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\LinkedDocuments;
use App\Lib\Location;
use App\Lib\Register;
use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Throwable;

class ScanCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'cde scan';
    }

    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Scan File Station export folders for linked projects.')
            ->addArgument('project', ['help' => 'Optional project UUID.']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $query = $this->fetchTable('Spaces')->find()->contain(['Projects'])
            ->where([
                'Projects.active' => true,
                'Projects.owner_id IN' => $this->fetchTable('Companies')->find()
                    ->select('id')->where(['active' => true]),
            ]);
        if ($args->getArgument('project')) {
            $query->where(['Spaces.project_id' => $args->getArgument('project')]);
        }
        $result = static::CODE_SUCCESS;
        foreach ($query as $space) {
            if (!$space->stages) {
                continue;
            }
            $providers = $this->fetchTable('Documents')->find()->select(['source_link', 'source_type'])
                ->where(['project_id' => $space->project_id, 'source_link IS NOT' => null])
                ->all()->combine('source_link', 'source_type')->toArray();
            // Webhooks deliver new issues. Only reconcile links without a recent successful sync.
            $links = $providers ? $this->fetchTable('SourceLinks')->find()->where([
                'id IN' => array_keys($providers), 'active' => true,
                'OR' => ['synced IS' => null, 'synced <=' => DateTime::now()->subMinutes(15)],
            ]) : [];
            foreach ($links as $link) {
                try {
                    (new LinkedDocuments($providers[$link->id]))->synchronize($link);
                } catch (Throwable) {
                    $io->error($providers[$link->id] . ' sync failed for ' . $link->id);
                    $result = static::CODE_ERROR;
                }
            }
            try {
                $location = new Location($space->project->owner_id);
                $full = (bool)$space->scan_requested;
                $count = StorageProvider::run(
                    $space->project->owner_id,
                    fn(StorageInterface $fs): int => (new Register($fs, $location))->scan($space, time(), $full),
                );
                $io->out($space->project_id . ': ' . $count . ' stable exports');
            } catch (Throwable $e) {
                $message = $e instanceof StorageException ? $e->getMessage() : 'Scan failed';
                if (!$e instanceof StorageException) {
                    Log::error(sprintf('CDE scan of project %s failed: %s', $space->project_id, $e));
                }
                $io->error($space->project_id . ': ' . $message);
                $result = static::CODE_ERROR;
            }
        }

        return $result;
    }
}
