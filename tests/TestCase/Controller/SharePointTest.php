<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Core\Configure;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The same project operations on a simulated Microsoft Graph. */
class SharePointTest extends NextcloudTest
{
    protected string $provider = 'sharepoint';

    /**
     * SharePoint adds its properties while it stores an Office file. The user must learn what to submit instead.
     */
    public function testChangedOfficeFileAsksForPdf(): void
    {
        Configure::write('Cde.extensions', ['pdf', 'docx']);
        $this->link();
        $message = __('SharePoint changes Word and Excel files, so they cannot become revisions. Submit a PDF instead.');
        // A longer copy and a changed copy of the same length.
        foreach (['data and properties', 'edit'] as $stored) {
            $this->changeUploads($stored);
            $this->tree[self::ROOT . '/ARC']['Dopis.docx'] = 4;
            $this->submit('Dopis.docx');
            $this->assertFlashMessage($message);
            $this->assertSame(0, $this->fetchTable('Revisions')->find()->count());
            $this->assertSame([], preg_grep('~/_STAGING/.~', array_keys($this->tree + $this->contents)));
        }
        // Another file type keeps the general message, and an unchanged Office file is accepted.
        $this->submit('Plan.pdf');
        $this->assertFlashMessage(__('The saved revision failed verification.'));
        $this->changeUploads(null);
        $this->submit('Dopis.docx');
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
    }

    private function submit(string $name): void
    {
        $this->enableRetainFlashMessages();
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/' . $name, 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
    }

    /**
     * Replace the content of every finished upload.
     */
    private function changeUploads(?string $stored): void
    {
        $respond = function (string $method, string $url, array $options) use ($stored): MockResponse {
            $response = $this->respondGraph($method, $url, $options);
            if ($stored !== null && $method === 'PUT') {
                $path = end($this->uploads)['path'];
                $this->contents[$path] = $stored;
                $this->tree[dirname($path)][basename($path)] = strlen($stored);
            }

            return $response;
        };
        Configure::write('Cde.http', new MockHttpClient($respond));
    }
}
