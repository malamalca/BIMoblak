<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
echo $this->element('submit_revision', $submission + compact('id', 'stage'));
