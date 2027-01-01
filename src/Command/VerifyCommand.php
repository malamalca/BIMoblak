<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\Integrity;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

class VerifyCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'cde verify';
    }

    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)->setDescription('Verify snapshots and release mirrors, read-only.')
            ->addArgument('project', ['help' => 'Optional project UUID.'])
            ->addOption('requested', ['boolean' => true, 'help' => 'Only projects queued in the portal or over MCP.']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $spaces = $this->fetchTable('Spaces')->find()->contain(['Projects'])
            ->where([
                'Projects.owner_id IN' => $this->fetchTable('Companies')->find()
                    ->select('id')->where(['active' => true]),
            ]);
        if ($args->getArgument('project')) {
            $spaces->where(['Spaces.project_id' => $args->getArgument('project')]);
        }
        $requested = (bool)$args->getOption('requested');
        if ($requested) {
            $spaces->where(['Spaces.verify_requested' => true]);
        }
        // Without a linked project the full check has verified nothing. An empty queue is normal.
        $status = $requested ? static::CODE_SUCCESS : static::CODE_ERROR;
        foreach ($spaces as $space) {
            // Show the last result during a check, but retire its move buttons before reading storage.
            // Clear the request first so a crash does not restart the check every minute.
            $running = ['started' => time(), 'candidates' => []] + ($space->integrity_report ?? []);
            $this->fetchTable('Spaces')->updateAll([
                'verify_requested' => false, 'integrity_report' => $running,
            ], ['project_id' => $space->project_id, 'location_key' => $space->location_key]);
            $report = (new Integrity())->run($space);
            $io->out(sprintf('%s: %d verified, %d issues', $space->project_id, $report['checked'], $report['count']));
            foreach ($report['issues'] as [$type, $path]) {
                $io->error($type . ' ' . $path);
            }
            $failed = ($failed ?? false) || $report['count'] > 0;
            $status = $failed ? static::CODE_ERROR : static::CODE_SUCCESS;
        }

        return $status;
    }
}
