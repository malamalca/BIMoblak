<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

/** The same project operations on a simulated Dropbox. */
class DropboxTest extends NextcloudTest
{
    protected string $provider = 'dropbox';
}
