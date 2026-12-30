<?php
declare(strict_types=1);

namespace App\View;

use App\Model\Entity\User;
use Cake\View\View;

class AppView extends View
{
    /**
     * Return the request identity when the visitor is signed in.
     */
    public function getCurrentUser(): ?User
    {
        return $this->getRequest()->getAttribute('identity');
    }
}
