<?php

use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\ListManager;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\TripleStore;
use YesWiki\Core\YesWikiMigration;

/** The farm form's consent becomes one box to tick, which the core checks like any required field, instead of a yes or no question. */
class FermeConsentCheckbox extends YesWikiMigration
{
    public const LIST = 'ListeAccord';
    public const CONSENT = 'radioListeOuiNon';

    public function run()
    {
        $output = $this->createList();
        $formManager = $this->getService(FormManager::class);
        $tag = method_exists($formManager, 'getPageTagFromId') ? $formManager->getPageTagFromId((string)$this->params->get('bazar_farm_id')) : null;
        if ($tag === null) {
            return $output . "The farm form is not stored in a page: its consent is left as it is.\n";
        }
        $pageManager = $this->getService(PageManager::class);
        $page = $pageManager->getOne($tag, null, false, true);
        $body = json_decode((string)($page['body'] ?? ''), true);
        if (!is_array($body) || !is_array($body['template'] ?? null)) {
            return $output . "The farm form could not be read: its consent is left as it is.\n";
        }
        $template = self::convert($body['template'], $formManager);
        if ($template === $body['template']) {
            return $output . "✅ The consent of the farm form is already a box to tick.\n";
        }
        $body['template'] = $template;
        $pageManager->save($tag, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '', true);
        $formManager->forgetCaches();

        return $output . "✅ The consent of the farm form is a box to tick.\n";
    }

    /** The form's fields with the yes or no consent question turned into a required box to tick under the same property name. */
    public static function convert(array $template, FormManager $formManager): array
    {
        foreach ($template as $index => $field) {
            if (!is_array($field) || ($field['type'] ?? '') !== 'radio' || ($field['linked_object'] ?? '') !== 'ListeOuiNon' || !in_array($field['name'] ?? '', ['', self::CONSENT], true)) {
                continue;
            }
            $row = $formManager->objectToRow($field);
            $row[0] = 'checkbox';
            $row[1] = self::LIST;
            $row[6] = self::CONSENT;
            $row[8] = '1';
            $template[$index] = $formManager->rowToObject($row) + array_intersect_key($field, ['handle' => true]);
        }

        return $template;
    }

    private function createList(): string
    {
        $pageManager = $this->getService(PageManager::class);
        if ($pageManager->getOne(self::LIST, null, false, true)) {
            return '✅ The list ' . self::LIST . " already exists.\n";
        }
        $pageManager->save(self::LIST, (string)file_get_contents(__DIR__ . '/../setup/lists/' . self::LIST . '.json'), '', true);
        $tripleStore = $this->getService(TripleStore::class);
        $tripleStore->delete(self::LIST, TripleStore::TYPE_URI, null);
        $tripleStore->create(self::LIST, TripleStore::TYPE_URI, ListManager::TRIPLES_LIST_ID, '', '');

        return '✅ The list ' . self::LIST . " created.\n";
    }
}
