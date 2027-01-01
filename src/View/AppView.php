<?php
declare(strict_types=1);

namespace App\View;

use App\Model\Entity\User;
use Cake\View\View;

class AppView extends View
{
    /** Render a named icon link in an administration row. */
    public function rowAction(string $icon, string $label, array $url): string
    {
        return $this->Html->link(
            '<svg aria-hidden="true"><use href="#' . h($icon) . '"/></svg>',
            $url,
            ['escapeTitle' => false, 'class' => 'row-action', 'title' => $label, 'aria-label' => $label],
        );
    }

    /**
     * Return the request identity when the visitor is signed in.
     */
    public function getCurrentUser(): ?User
    {
        return $this->getRequest()->getAttribute('identity');
    }
}
