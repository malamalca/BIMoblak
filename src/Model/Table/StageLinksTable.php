<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class StageLinksTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_stage_links');
        $this->belongsTo('Revisions', ['className' => 'Revisions']);
    }
}
