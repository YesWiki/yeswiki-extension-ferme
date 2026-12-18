<?php

use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Core\YesWikiMigration;

/** The farm form's consent becomes one box to tick, which the core checks like any required field, instead of a yes or no question. */
class FermeConsentCheckbox extends YesWikiMigration
{
    public const LIST = 'ListeAccord';
    public const CONSENT = 'bf_accord';

    public function run()
    {
        $this->createList();
        $forms = $this->getService(FormManager::class);
        $form = $forms->getUntranslated($this->farmId());
        if (!is_array($form)) {
            return;
        }
        $converted = self::convert($form);
        if ($converted !== $form) {
            $forms->update($converted);
            $this->say('ferme: the consent of the farm form is a box to tick');
        }
    }

    /**
     * The form with its yes or no consent question turned into a required box to tick.
     *
     * @param array<string, mixed> $form
     *
     * @return array<string, mixed>
     */
    public static function convert(array $form): array
    {
        $template = is_array($form['template'] ?? null) ? $form['template'] : [];
        foreach ($template as $index => $field) {
            if (is_array($field) && ($field['name'] ?? '') === self::CONSENT && ($field['type'] ?? '') === 'radio') {
                $template[$index] = ['type' => 'checkbox', 'linked_object' => self::LIST, 'required' => '1'] + $field;
            }
        }
        $form['template'] = $template;

        return $form;
    }

    private function farmId(): string
    {
        $id = $this->params->has('bazar_farm_id') ? $this->params->get('bazar_farm_id') : '';
        $id = is_scalar($id) ? trim((string)$id) : '';

        return ctype_digit($id) ? $id : '1100';
    }

    private function createList(): void
    {
        $pages = $this->getService(PageManager::class);
        if ($pages->tagExists(self::LIST)) {
            return;
        }
        $list = json_decode((string)file_get_contents(__DIR__ . '/../setup/lists/' . self::LIST . '.json'), true);
        $list = is_array($list) ? $list : [];
        $pages->save(self::LIST, ['title' => (string)($list['title'] ?? self::LIST), 'nodes' => is_array($list['nodes'] ?? null) ? $list['nodes'] : []], '', true, null, PageType::LIST);
        $pages->cacheType(self::LIST, PageType::LIST);
        $this->say('ferme: list ' . self::LIST . ' created');
    }
}
