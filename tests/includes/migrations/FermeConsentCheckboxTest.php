<?php

namespace YesWiki\Test\Ferme\Migration;

use YesWiki\Bazar\Service\FormManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The farm form's yes or no consent becomes a required box to tick, keeping its property name. */
class FermeConsentCheckboxTest extends YesWikiTestCase
{
    public function testTheConsentQuestionBecomesARequiredBoxToTickAndNothingElseMoves()
    {
        $formManager = self::getWiki()->services->get(FormManager::class);
        require_once 'tools/ferme/migrations/20261218170000_FermeConsentCheckbox.php';
        $template = [
            ['type' => 'text', 'name' => 'bf_titre', 'label' => 'Titre'],
            ['type' => 'radio', 'linked_object' => 'ListeOuiNon', 'name' => 'radioListeOuiNon', 'label' => 'Accord', 'required' => '1', 'handle' => 'h1'],
            ['type' => 'radio', 'linked_object' => 'ListeOuiNon', 'name' => 'bf_newsletter', 'label' => 'Lettre'],
        ];

        $converted = \FermeConsentCheckbox::convert($template, $formManager);

        $this->assertSame($template[0], $converted[0]);
        $this->assertSame($template[2], $converted[2], 'another yes or no question is left alone');
        $this->assertSame(
            ['checkbox', 'ListeAccord', 'radioListeOuiNon', 'Accord', '1', 'h1'],
            [$converted[1]['type'], $converted[1]['linked_object'], $converted[1]['name'], $converted[1]['label'], $converted[1]['required'], $converted[1]['handle']]
        );
        $this->assertSame($converted, \FermeConsentCheckbox::convert($converted, $formManager), 'a form already converted is left alone');
    }
}
