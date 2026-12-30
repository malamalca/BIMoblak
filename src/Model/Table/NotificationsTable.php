<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class NotificationsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_notifications');
        $this->belongsTo('ActivityLogs', [
            'className' => 'ActivityLogs', 'foreignKey' => 'activity_id', 'propertyName' => 'activity',
        ]);
    }
}
