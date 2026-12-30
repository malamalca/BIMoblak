<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use Cake\Http\Middleware\CsrfProtectionMiddleware;
use Dom\HTMLDocument;

trait RenderedFormTrait
{
    /** Submit the fields actually signed by FormHelper, including locked hidden values. */
    private function submitRenderedForm(string $selector, array $values): void
    {
        $doc = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $form = $doc->querySelector($selector);
        $this->assertNotNull($form);
        $hidden = [];
        foreach ($form->querySelectorAll('input[type="hidden"][name]') as $input) {
            $hidden[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        parse_str(http_build_query($hidden), $fields);
        $this->assertArrayHasKey('_Token', $fields);
        $this->cookie('bimoblak_csrf', (new CsrfProtectionMiddleware())->unsaltToken($fields['_csrfToken']));
        $this->_securityToken = false;
        $this->post($form->getAttribute('action'), $values + $fields);
    }
}
