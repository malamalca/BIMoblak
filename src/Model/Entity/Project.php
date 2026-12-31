<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\I18n\Date;
use Cake\ORM\Entity;

class Project extends Entity
{
    protected array $_accessible = ['no' => true, 'title' => true, 'active' => true, 'retain_until' => true];

    /**
     * The project can be deleted from the day after its retention date.
     */
    public function retained(): bool
    {
        return (bool)$this->retain_until?->greaterThanOrEquals(Date::today());
    }
}
